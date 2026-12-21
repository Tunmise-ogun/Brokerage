<?php
/**
 * SKELSTEM release signing tool for Brokerage OS updates.
 *
 * Run it on the SKELSTEM release PC, never on a client site:
 *
 *   php release-signing.php init
 *       Creates the release key, protected by a passphrase, in
 *       %USERPROFILE%\.skelstem\release-signing.json and prints the PUBLIC key
 *       that goes into the plugin. Run once.
 *
 *   php release-signing.php sign skelstem-brokerage-os-0.27.0.zip [--changelog=notes.txt]
 *       Checks the ZIP, signs a feed for it, and writes the folder to upload:
 *       update-feed/brokerage-os/feed.json and the ZIP.
 *
 *   php release-signing.php verify [update-feed]
 *       Re-checks a feed folder before you upload it.
 *
 * Options: --key=PATH  --out=DIR  --base-url=URL  --wp=PATH (WordPress root, for sodium_compat)
 *          --version=X.Y.Z (only if PHP's zip extension is missing)
 * For unattended use the passphrase can come from SKELSTEM_SIGNING_PASSPHRASE.
 */

const PRODUCT = 'brokerage-os';
const SLUG = 'skelstem-brokerage-os';
const KEY_ID = 'skelstem-release-1';
const DEFAULT_BASE = 'https://skelstem-updates.pages.dev/brokerage-os/';
const PBKDF2_ROUNDS = 600000;

if ( PHP_SAPI !== 'cli' ) exit( "Run from the command line.\n" );

function fail( $msg ) { fwrite( STDERR, "\nERROR: $msg\n" ); exit( 1 ); }
function say( $msg = '' ) { echo $msg . "\n"; }

$args = [];
$pos = [];
foreach ( array_slice( $argv, 1 ) as $a ) {
    if ( preg_match( '/^--([a-z-]+)=(.*)$/', $a, $m ) ) $args[ $m[1] ] = $m[2];
    else $pos[] = $a;
}
$cmd = $pos[0] ?? '';

load_sodium( $args['wp'] ?? '' );
foreach ( [ 'openssl_encrypt', 'hash_pbkdf2', 'random_bytes' ] as $f ) if ( ! function_exists( $f ) ) fail( "PHP function $f is missing (enable the openssl extension)." );

$home = getenv( 'USERPROFILE' ) ?: getenv( 'HOME' ) ?: '.';
$key_file = $args['key'] ?? $home . DIRECTORY_SEPARATOR . '.skelstem' . DIRECTORY_SEPARATOR . 'release-signing.json';

switch ( $cmd ) {
    case 'init': cmd_init( $key_file ); break;
    case 'sign': cmd_sign( $key_file, $pos[1] ?? '', $args ); break;
    case 'verify': cmd_verify( $pos[1] ?? ( $args['out'] ?? 'update-feed' ), $key_file ); break;
    case 'public-key': $k = read_key_file( $key_file ); say( $k['public_key'] ); break;
    default:
        say( 'Usage: php release-signing.php init | sign <zip> [--changelog=notes.txt] | verify [folder] | public-key' );
        exit( 1 );
}

function load_sodium( $wp ) {
    if ( function_exists( 'sodium_crypto_sign_detached' ) ) return;
    $candidates = array_filter( [ $wp, getcwd(), __DIR__, dirname( __DIR__ ), dirname( __DIR__, 2 ), dirname( __DIR__, 3 ), dirname( __DIR__, 4 ) ] );
    foreach ( $candidates as $root ) {
        $f = rtrim( $root, '/\\' ) . '/wp-includes/sodium_compat/autoload.php';
        if ( is_file( $f ) ) { require_once $f; if ( function_exists( 'sodium_crypto_sign_detached' ) ) return; }
    }
    fail( "Ed25519 is not available. Run this from your Local site's shell (Open site shell), or pass --wp=PATH_TO_WORDPRESS." );
}

function ask_secret( $prompt ) {
    $env = getenv( 'SKELSTEM_SIGNING_PASSPHRASE' );
    if ( is_string( $env ) && '' !== $env ) return $env;
    if ( '\\' === DIRECTORY_SEPARATOR ) {
        // Windows: let PowerShell read it without echoing.
        $ps = '$s = Read-Host -AsSecureString -Prompt ' . escapeshellarg( $prompt ) . '; [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s))';
        $out = shell_exec( 'powershell -NoProfile -Command "' . str_replace( '"', '\\"', $ps ) . '"' );
        if ( is_string( $out ) ) return rtrim( $out, "\r\n" );
        fail( 'Could not read the passphrase. Set SKELSTEM_SIGNING_PASSPHRASE for this window instead.' );
    }
    echo $prompt . ': ';
    $tty = @shell_exec( 'stty -g 2>/dev/null' );
    if ( $tty ) shell_exec( 'stty -echo 2>/dev/null' );
    $line = fgets( STDIN );
    if ( $tty ) shell_exec( 'stty ' . escapeshellarg( trim( $tty ) ) );
    echo "\n";
    return rtrim( (string) $line, "\r\n" );
}

function derive( $pass, $salt ) {
    return hash_pbkdf2( 'sha256', $pass, $salt, PBKDF2_ROUNDS, 32, true );
}

function cmd_init( $key_file ) {
    if ( file_exists( $key_file ) ) fail( "A release key already exists at $key_file. Keep using it; making a new one locks existing sites out of updates." );
    say( 'Choose a passphrase for the SKELSTEM release key (at least 12 characters).' );
    say( 'Anyone with this key file AND the passphrase can publish updates to every client site.' );
    $p1 = ask_secret( 'Passphrase' );
    if ( strlen( $p1 ) < 12 ) fail( 'Use at least 12 characters.' );
    $p2 = ask_secret( 'Repeat passphrase' );
    if ( ! hash_equals( $p1, $p2 ) ) fail( 'The passphrases did not match. Nothing was saved.' );

    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey( $pair );
    $public = sodium_crypto_sign_publickey( $pair );
    $salt = random_bytes( 16 );
    $iv = random_bytes( 12 );
    $tag = '';
    $ct = openssl_encrypt( $secret, 'aes-256-gcm', derive( $p1, $salt ), OPENSSL_RAW_DATA, $iv, $tag, KEY_ID );
    if ( false === $ct ) fail( 'Encryption failed.' );

    $dir = dirname( $key_file );
    if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) ) fail( "Could not create $dir" );
    $data = [
        'format' => 1, 'key_id' => KEY_ID, 'created' => gmdate( 'c' ),
        'public_key' => base64_encode( $public ),
        'kdf' => 'pbkdf2-sha256', 'rounds' => PBKDF2_ROUNDS, 'salt' => base64_encode( $salt ),
        'cipher' => 'aes-256-gcm', 'iv' => base64_encode( $iv ), 'tag' => base64_encode( $tag ), 'secret' => base64_encode( $ct ),
    ];
    file_put_contents( $key_file, json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    @chmod( $key_file, 0600 );
    say();
    say( "Release key saved to: $key_file" );
    say( 'Back this file up somewhere offline (e.g. a USB stick in a safe). If it is lost, sites can only be moved to a new key by a manual install.' );
    say();
    say( 'PUBLIC key (safe to share, goes into the plugin):' );
    say( KEY_ID . ' ' . base64_encode( $public ) );
}

function read_key_file( $key_file ) {
    if ( ! is_file( $key_file ) ) fail( "No release key at $key_file. Run: php release-signing.php init" );
    $k = json_decode( (string) file_get_contents( $key_file ), true );
    if ( ! is_array( $k ) || 1 !== ( $k['format'] ?? 0 ) ) fail( 'The release key file is not readable.' );
    return $k;
}

function unlock( $key_file ) {
    $k = read_key_file( $key_file );
    $pass = ask_secret( 'Release key passphrase' );
    $secret = openssl_decrypt( base64_decode( $k['secret'] ), 'aes-256-gcm', derive( $pass, base64_decode( $k['salt'] ) ), OPENSSL_RAW_DATA, base64_decode( $k['iv'] ), base64_decode( $k['tag'] ), $k['key_id'] );
    if ( false === $secret || 64 !== strlen( $secret ) ) fail( 'Wrong passphrase.' );
    if ( ! hash_equals( base64_decode( $k['public_key'] ), sodium_crypto_sign_publickey_from_secretkey( $secret ) ) ) fail( 'The key file is damaged.' );
    return [ $k['key_id'], $secret, $k['public_key'] ];
}

/** Read the plugin header from inside the ZIP and make sure the ZIP installs into the right folder. */
function inspect_zip( $zip, $args ) {
    if ( class_exists( 'ZipArchive' ) ) {
        $z = new ZipArchive();
        if ( true !== $z->open( $zip ) ) fail( "$zip is not a readable ZIP." );
        $main = $z->getFromName( SLUG . '/' . SLUG . '.php' );
        for ( $i = 0; $i < $z->numFiles; $i++ ) {
            $n = $z->getNameIndex( $i );
            if ( 0 !== strpos( $n, SLUG . '/' ) || false !== strpos( $n, '..' ) ) fail( "Unexpected path in ZIP: $n (everything must be inside " . SLUG . '/)' );
        }
        $z->close();
        if ( false === $main ) fail( 'The ZIP has no ' . SLUG . '/' . SLUG . '.php — wrong file?' );
        if ( ! preg_match( '/^\s*\*\s*Version:\s*([0-9.]+)\s*$/m', $main, $m ) ) fail( 'Version header not found in the plugin file.' );
        $version = $m[1];
        if ( false === strpos( $main, 'Update URI:        https://updates.skelstem.com/brokerage-os/' ) ) fail( 'This build has no SKELSTEM Update URI header, so sites would not receive later updates.' );
        if ( isset( $args['version'] ) && $args['version'] !== $version ) fail( "--version={$args['version']} does not match the ZIP ($version)." );
        if ( false !== strpos( $main, '__SKELSTEM_RELEASE_PUBLIC_KEY__' ) ) fail( 'This build still has the placeholder release key.' );
        return $version;
    }
    if ( empty( $args['version'] ) ) fail( 'PHP zip extension is missing; pass --version=X.Y.Z (and double-check the ZIP yourself).' );
    return $args['version'];
}

function cmd_sign( $key_file, $zip, $args ) {
    if ( ! $zip || ! is_file( $zip ) ) fail( 'Give the path of the release ZIP, e.g. php release-signing.php sign skelstem-brokerage-os-0.27.0.zip' );
    $version = inspect_zip( $zip, $args );
    if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) fail( "Version '$version' must look like 1.2.3" );
    $base = rtrim( $args['base-url'] ?? DEFAULT_BASE, '/' ) . '/';
    if ( 0 !== strpos( $base, 'https://' ) ) fail( '--base-url must start with https://' );
    $changelog = [];
    if ( ! empty( $args['changelog'] ) ) {
        if ( ! is_file( $args['changelog'] ) ) fail( "Changelog file not found: {$args['changelog']}" );
        foreach ( file( $args['changelog'], FILE_IGNORE_NEW_LINES ) as $line ) {
            $line = trim( preg_replace( '/^[-*•]\s*/u', '', $line ) );
            if ( '' !== $line ) $changelog[] = $line;
        }
    }

    $out = rtrim( $args['out'] ?? 'update-feed', '/\\' );
    $dir = $out . DIRECTORY_SEPARATOR . PRODUCT;
    if ( ! is_dir( $dir ) && ! mkdir( $dir, 0755, true ) ) fail( "Could not create $dir" );
    $name = SLUG . '-' . $version . '-' . bin2hex( random_bytes( 4 ) ) . '.zip';
    if ( ! copy( $zip, $dir . DIRECTORY_SEPARATOR . $name ) ) fail( 'Could not copy the ZIP into the feed folder.' );

    $manifest = [
        'product' => PRODUCT, 'slug' => SLUG, 'version' => $version,
        'package' => $base . $name, 'sha256' => hash_file( 'sha256', $zip ), 'size' => filesize( $zip ),
        'requires' => '6.2', 'requires_php' => '7.4', 'tested' => $args['tested'] ?? '7.2',
        'released' => gmdate( 'Y-m-d' ), 'changelog' => $changelog,
    ];
    list( $key_id, $secret ) = unlock( $key_file );
    $payload = base64_encode( json_encode( $manifest, JSON_UNESCAPED_SLASHES ) );
    $feed = [ 'format' => 1, 'key_id' => $key_id, 'payload' => $payload, 'signature' => base64_encode( sodium_crypto_sign_detached( $payload, $secret ) ) ];
    if ( function_exists( 'sodium_memzero' ) ) { try { sodium_memzero( $secret ); } catch ( Throwable $e ) {} }
    file_put_contents( $dir . DIRECTORY_SEPARATOR . 'feed.json', json_encode( $feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    // Cloudflare Pages: sites must always see the newest feed.
    file_put_contents( $out . DIRECTORY_SEPARATOR . '_headers', "/" . PRODUCT . "/feed.json\n  Cache-Control: no-cache\n" );
    if ( ! is_file( $out . DIRECTORY_SEPARATOR . 'index.html' ) ) file_put_contents( $out . DIRECTORY_SEPARATOR . 'index.html', "<!doctype html><title>SKELSTEM updates</title><p>SKELSTEM update service.</p>\n" );

    say( "Signed Brokerage OS $version" );
    say( "  ZIP:  $dir" . DIRECTORY_SEPARATOR . $name );
    say( '  Feed: ' . $dir . DIRECTORY_SEPARATOR . 'feed.json' );
    cmd_verify( $out, $key_file );
    say();
    say( "Next: upload the whole '$out' folder to the skelstem-updates Cloudflare Pages project." );
    say( 'Keep older ZIPs in the folder for a day so sites mid-update can still finish.' );
}

function cmd_verify( $out, $key_file ) {
    $feed_file = rtrim( $out, '/\\' ) . DIRECTORY_SEPARATOR . PRODUCT . DIRECTORY_SEPARATOR . 'feed.json';
    if ( ! is_file( $feed_file ) ) fail( "No feed at $feed_file" );
    $k = read_key_file( $key_file );
    $feed = json_decode( (string) file_get_contents( $feed_file ), true );
    if ( ! is_array( $feed ) || $feed['key_id'] !== $k['key_id'] ) fail( 'Feed is unreadable or signed with a different key.' );
    if ( ! sodium_crypto_sign_verify_detached( base64_decode( $feed['signature'] ), $feed['payload'], base64_decode( $k['public_key'] ) ) ) fail( 'Signature check FAILED. Do not upload.' );
    $m = json_decode( base64_decode( $feed['payload'] ), true );
    $zip = dirname( $feed_file ) . DIRECTORY_SEPARATOR . basename( (string) parse_url( $m['package'], PHP_URL_PATH ) );
    if ( ! is_file( $zip ) ) fail( 'The ZIP named in the feed is not in the folder: ' . basename( $zip ) );
    if ( ! hash_equals( $m['sha256'], hash_file( 'sha256', $zip ) ) || filesize( $zip ) !== $m['size'] ) fail( 'ZIP does not match the signed feed. Do not upload.' );
    say( "Verified: feed for {$m['version']} is correctly signed and the ZIP matches." );
}

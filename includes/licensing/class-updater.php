<?php
namespace SKELSTEM\Licensing;

/**
 * Signed one-click updates for Brokerage OS.
 *
 * WordPress asks this class about updates because the plugin header carries
 * "Update URI: https://updates.skelstem.com/brokerage-os/", so the plugin is
 * never matched against a wordpress.org plugin of the same slug.
 *
 * Trust comes from signatures rather than the hosting: the release feed is
 * signed with SKELSTEM's Ed25519 release key (kept offline by SKELSTEM), and
 * the ZIP is only installed when its SHA-256 matches the signed feed. Someone
 * who takes over the update host still cannot push code to client sites.
 */
class Updater {
    /** Must equal the hostname in the plugin header's Update URI. */
    const HOST = 'updates.skelstem.com';
    const ID = 'https://updates.skelstem.com/brokerage-os/';
    const FEED = 'https://skelstem-updates.pages.dev/brokerage-os/feed.json';
    const PRODUCT = 'brokerage-os';
    const SLUG = 'skelstem-brokerage-os';
    const CACHE = 'skelstem_update_feed';
    const TTL_OK = 21600;
    const TTL_FAIL = 3600;

    /** Release public keys by key id. Old ids stay listed until every site has moved past them. */
    const KEYS = [
        'skelstem-release-1' => 'dtvpF9d8k/GoRCc24Eaa95z/2B1kCAYUZlZe7lBSa7Q=',
    ];

    public function register() {
        add_filter( 'update_plugins_' . self::HOST, [ $this, 'offer' ], 10, 4 );
        // Core only asks the filter above after its wordpress.org request succeeds, so also
        // add our release whenever the update list is read.
        add_filter( 'site_transient_update_plugins', [ $this, 'inject' ] );
        add_filter( 'plugins_api', [ $this, 'details' ], 20, 3 );
        add_filter( 'upgrader_pre_download', [ $this, 'download' ], 10, 4 );
        add_action( 'upgrader_process_complete', [ self::class, 'flush' ], 10, 0 );
        add_action( 'in_plugin_update_message-' . self::basename(), [ $this, 'row_message' ], 10, 2 );
        // Core runs wp_update_plugins() on this hook at priority 10; clear our cache first,
        // or "Check again" would wipe the result WordPress has just fetched.
        add_action( 'load-update-core.php', [ self::class, 'maybe_force' ], 1 );
    }

    public static function basename() {
        return plugin_basename( SKELSTEM_PLUGIN_FILE );
    }

    private static function feed_url() {
        $url = defined( 'SKELSTEM_UPDATE_FEED_URL' ) ? (string) SKELSTEM_UPDATE_FEED_URL : self::FEED;
        return 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? $url : '';
    }

    private static function keys() {
        $keys = self::KEYS;
        // Lets SKELSTEM test a release key on a staging site before shipping it.
        if ( defined( 'SKELSTEM_UPDATE_PUBLIC_KEY' ) && defined( 'SKELSTEM_UPDATE_KEY_ID' ) ) {
            $keys[ (string) SKELSTEM_UPDATE_KEY_ID ] = (string) SKELSTEM_UPDATE_PUBLIC_KEY;
        }
        return $keys;
    }

    /** Updates need an active licence, and the updates benefit when the licence lists benefits. */
    public static function entitled() {
        if ( ! License_Client::licensed_for_operations() ) return false;
        $state = get_option( License_Client::OPTION, [] );
        $ent = is_array( $state ) && isset( $state['entitlements'] ) && is_array( $state['entitlements'] ) ? $state['entitlements'] : null;
        return null === $ent || ! array_key_exists( 'updates', $ent ) || ! empty( $ent['updates'] );
    }

    /** "Check again" on Dashboard → Updates bypasses the cached feed. */
    public static function maybe_force() {
        if ( isset( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) self::flush();
    }

    public static function flush() {
        delete_site_transient( self::CACHE );
    }

    /** @return array|\WP_Error Verified release manifest. */
    public static function manifest() {
        $cached = get_site_transient( self::CACHE );
        if ( is_array( $cached ) && isset( $cached['checked'] ) ) {
            return isset( $cached['manifest'] ) ? $cached['manifest'] : new \WP_Error( $cached['error'] ?? 'update_unavailable', 'Update check failed recently; it will be retried automatically.' );
        }
        $result = self::fetch();
        $record = [ 'checked' => time() ];
        if ( is_wp_error( $result ) ) {
            $record['error'] = $result->get_error_code();
            $record['message'] = substr( (string) $result->get_error_message(), 0, 200 );
            set_site_transient( self::CACHE, $record, self::TTL_FAIL );
        } else {
            $record['manifest'] = $result;
            set_site_transient( self::CACHE, $record, self::TTL_OK );
        }
        return $result;
    }

    public static function last_check() {
        $cached = get_site_transient( self::CACHE );
        return is_array( $cached ) ? $cached : [];
    }

    private static function fetch() {
        $url = self::feed_url();
        if ( ! $url ) return new \WP_Error( 'update_feed_invalid', 'The update feed address must use HTTPS.' );
        $response = wp_remote_get( $url, [ 'timeout' => 10, 'redirection' => 2, 'headers' => [ 'Accept' => 'application/json' ], 'user-agent' => 'SKELSTEM-Brokerage-OS/' . SKELSTEM_VERSION ] );
        if ( is_wp_error( $response ) ) return new \WP_Error( 'update_offline', $response->get_error_message() );
        if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) return new \WP_Error( 'update_feed_status', 'The update feed returned HTTP ' . (int) wp_remote_retrieve_response_code( $response ) . '.' );
        return self::verify_feed( wp_remote_retrieve_body( $response ), self::keys() );
    }

    /**
     * Check the feed signature and the manifest's shape.
     * Public and key-injectable so the release tooling and tests use the same rules.
     *
     * @return array|\WP_Error
     */
    public static function verify_feed( $body, array $keys ) {
        $feed = json_decode( (string) $body, true );
        if ( ! is_array( $feed ) || 1 !== ( $feed['format'] ?? null ) || ! is_string( $feed['payload'] ?? null ) || ! is_string( $feed['signature'] ?? null ) || ! is_string( $feed['key_id'] ?? null ) ) {
            return new \WP_Error( 'update_feed_malformed', 'The update feed is not in the expected format.' );
        }
        $key_b64 = $keys[ $feed['key_id'] ] ?? '';
        $key = base64_decode( $key_b64, true );
        $sig = base64_decode( $feed['signature'], true );
        if ( ! is_string( $key ) || 32 !== strlen( $key ) ) return new \WP_Error( 'update_key_unknown', 'The update feed is signed with a key this site does not trust.' );
        if ( ! is_string( $sig ) || 64 !== strlen( $sig ) ) return new \WP_Error( 'update_signature_invalid', 'The update feed signature is invalid.' );
        if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) && defined( 'ABSPATH' ) && defined( 'WPINC' ) && file_exists( ABSPATH . WPINC . '/sodium_compat/autoload.php' ) ) {
            require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
        }
        if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) return new \WP_Error( 'update_crypto_unavailable', 'This server cannot verify signed updates.' );
        try {
            $ok = sodium_crypto_sign_verify_detached( $sig, $feed['payload'], $key );
        } catch ( \Throwable $e ) {
            $ok = false;
        }
        if ( ! $ok ) return new \WP_Error( 'update_signature_invalid', 'The update feed signature does not match. The update was not offered.' );

        $m = json_decode( (string) base64_decode( $feed['payload'], true ), true );
        if ( ! is_array( $m ) ) return new \WP_Error( 'update_feed_malformed', 'The signed update manifest could not be read.' );
        $valid = self::PRODUCT === ( $m['product'] ?? '' )
            && self::SLUG === ( $m['slug'] ?? '' )
            && is_string( $m['version'] ?? null ) && preg_match( '/^\d+\.\d+\.\d+$/', $m['version'] )
            && is_string( $m['package'] ?? null ) && 0 === strpos( $m['package'], 'https://' )
            && is_string( $m['sha256'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/', $m['sha256'] )
            && is_int( $m['size'] ?? null ) && $m['size'] > 0;
        if ( ! $valid ) return new \WP_Error( 'update_feed_malformed', 'The signed update manifest is incomplete.' );
        $m['changelog'] = array_values( array_filter( array_map( 'strval', is_array( $m['changelog'] ?? null ) ? $m['changelog'] : [] ) ) );
        foreach ( [ 'requires', 'requires_php', 'tested', 'released' ] as $k ) $m[ $k ] = isset( $m[ $k ] ) ? (string) $m[ $k ] : '';
        return $m;
    }

    /** Filter for update_plugins_{host}: tell WordPress about a newer signed release. */
    public function offer( $update, $plugin_data, $plugin_file, $locales ) {
        if ( self::basename() !== $plugin_file ) return $update;
        $m = self::manifest();
        if ( is_wp_error( $m ) ) return $update;
        return [
            'id'           => self::ID,
            'slug'         => self::SLUG,
            'version'      => $m['version'],
            'url'          => 'https://skelstem.com/brokerage-os',
            // Without an entitled licence the update is listed but cannot be installed.
            'package'      => self::entitled() ? $m['package'] : '',
            'requires'     => $m['requires'],
            'requires_php' => $m['requires_php'],
            'tested'       => $m['tested'],
            'icons'        => [],
            'banners'      => [],
            'translations' => [],
        ];
    }

    /**
     * Put our release into the stored update list when it is read, so a failed or
     * blocked wordpress.org check never hides a SKELSTEM update. Only in the admin
     * and cron, and only from the cached feed (at most one fetch an hour on failure).
     */
    public function inject( $transient ) {
        if ( ! is_object( $transient ) ) return $transient;
        if ( ! is_admin() && ! wp_doing_cron() ) return $transient;
        $file = self::basename();
        if ( isset( $transient->response[ $file ] ) ) return $transient;
        $offer = $this->offer( false, [], $file, [] );
        if ( ! is_array( $offer ) ) return $transient;
        $item = (object) $offer;
        $item->plugin = $file;
        $item->new_version = $offer['version'];
        if ( version_compare( $offer['version'], SKELSTEM_VERSION, '>' ) ) {
            if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) $transient->response = [];
            $transient->response[ $file ] = $item;
            if ( isset( $transient->no_update[ $file ] ) ) unset( $transient->no_update[ $file ] );
        } elseif ( ! isset( $transient->no_update[ $file ] ) ) {
            if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) $transient->no_update = [];
            $transient->no_update[ $file ] = $item;
        }
        return $transient;
    }

    public function row_message( $plugin_data, $response ) {
        if ( ! self::entitled() ) {
            echo ' <strong>' . esc_html__( 'Updates need an active Brokerage OS licence with updates included.', 'skelstem' ) . '</strong> <a href="' . esc_url( admin_url( 'admin.php?page=bos-licensing' ) ) . '">' . esc_html__( 'Open licensing', 'skelstem' ) . '</a>';
            return;
        }
        $m = self::manifest();
        if ( ! is_wp_error( $m ) && $m['changelog'] ) echo ' ' . esc_html( $m['changelog'][0] );
    }

    /** "View details" popup on the Plugins screen. */
    public function details( $result, $action, $args ) {
        if ( 'plugin_information' !== $action || ! is_object( $args ) || self::SLUG !== ( $args->slug ?? '' ) ) return $result;
        $m = self::manifest();
        if ( is_wp_error( $m ) ) return $result;
        $items = $m['changelog'] ? '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $m['changelog'] ) ) . '</li></ul>' : '<p>' . esc_html__( 'Maintenance release.', 'skelstem' ) . '</p>';
        return (object) [
            'name'          => 'SKELSTEM Brokerage OS',
            'slug'          => self::SLUG,
            'version'       => $m['version'],
            'author'        => 'SKELSTEM Technology',
            'homepage'      => 'https://skelstem.com/brokerage-os',
            'requires'      => $m['requires'],
            'requires_php'  => $m['requires_php'],
            'tested'        => $m['tested'],
            'last_updated'  => $m['released'],
            'download_link' => self::entitled() ? $m['package'] : '',
            'sections'      => [
                'changelog'   => '<h4>' . esc_html( $m['version'] ) . ( $m['released'] ? ' — ' . esc_html( $m['released'] ) : '' ) . '</h4>' . $items,
                'description' => '<p>' . esc_html__( 'Lead operations, property inventory, inspections, offers and deal tracking for real estate brokerages.', 'skelstem' ) . '</p>',
            ],
        ];
    }

    /** Download our package ourselves and refuse it unless it is byte-for-byte the signed release. */
    public function download( $reply, $package, $upgrader, $hook_extra = [] ) {
        if ( false !== $reply ) return $reply;
        $m = self::manifest();
        if ( is_wp_error( $m ) || ! is_string( $package ) || $package !== $m['package'] ) return $reply;
        if ( ! self::entitled() ) return new \WP_Error( 'skelstem_update_unlicensed', __( 'This update needs an active Brokerage OS licence with updates included.', 'skelstem' ) );
        if ( ! function_exists( 'download_url' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
        if ( isset( $upgrader->skin ) && method_exists( $upgrader->skin, 'feedback' ) ) $upgrader->skin->feedback( 'downloading_package', esc_html( $package ) );
        $tmp = download_url( $package, 300 );
        if ( is_wp_error( $tmp ) ) return $tmp;
        $ok = filesize( $tmp ) === $m['size'] && hash_equals( $m['sha256'], (string) hash_file( 'sha256', $tmp ) );
        if ( ! $ok ) {
            wp_delete_file( $tmp );
            self::flush();
            return new \WP_Error( 'skelstem_update_integrity', __( 'The downloaded update does not match the signed SKELSTEM release, so it was not installed. Nothing on this site was changed.', 'skelstem' ) );
        }
        return $tmp;
    }

    /** One line for the licensing page. */
    public static function status_html() {
        $check = self::last_check();
        $latest = isset( $check['manifest']['version'] ) ? $check['manifest']['version'] : '';
        $parts = [ 'Installed version: <strong>' . esc_html( SKELSTEM_VERSION ) . '</strong>' ];
        if ( $latest ) {
            $parts[] = version_compare( $latest, SKELSTEM_VERSION, '>' )
                ? 'Update available: <strong>' . esc_html( $latest ) . '</strong> — <a href="' . esc_url( self_admin_url( 'update-core.php' ) ) . '">install from Dashboard → Updates</a>'
                : 'You have the latest release';
        } elseif ( ! empty( $check['error'] ) ) {
            $parts[] = 'Last update check failed (' . esc_html( $check['error'] ) . ( ! empty( $check['message'] ) ? ': ' . esc_html( $check['message'] ) : '' ) . '); WordPress retries automatically';
        }
        if ( ! empty( $check['checked'] ) ) $parts[] = 'Checked ' . esc_html( wp_date( 'Y-m-d H:i', (int) $check['checked'] ) );
        if ( ! self::entitled() ) $parts[] = 'Updates need an active licence with updates included';
        return '<h2>Updates</h2><p>' . implode( ' · ', $parts ) . '</p>';
    }
}

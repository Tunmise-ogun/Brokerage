<?php
namespace SKELSTEM\Core;

/**
 * Site Health checks for things that would expose an agency's enquiry data.
 * Shown under Tools → Site Health; nothing changes on its own.
 */
class Site_Health {
    public function register() {
        add_filter( 'site_status_tests', [ $this, 'tests' ] );
    }

    public function tests( $tests ) {
        $tests['direct']['skelstem_public_error_log'] = [
            'label' => __( 'Brokerage OS: error log privacy', 'skelstem' ),
            'test'  => [ $this, 'public_error_log' ],
        ];
        return $tests;
    }

    /** Where WordPress writes its error log, or '' when logging is off. */
    public static function error_log_path() {
        if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) return '';
        $log = WP_DEBUG_LOG;
        if ( true === $log || in_array( strtolower( (string) $log ), [ '1', 'true' ], true ) ) return WP_CONTENT_DIR . '/debug.log';
        return (string) $log;
    }

    /** True when the log sits inside the website folder, so a browser can request it. */
    public static function is_inside_site( $path ) {
        if ( '' === $path ) return false;
        $dir  = wp_normalize_path( (string) ( realpath( dirname( $path ) ) ?: dirname( $path ) ) );
        $root = wp_normalize_path( (string) ( realpath( ABSPATH ) ?: ABSPATH ) );
        return 0 === stripos( trailingslashit( $dir ), trailingslashit( $root ) );
    }

    public function public_error_log() {
        $path = self::error_log_path();
        $result = [
            'label'       => __( 'The error log is kept private', 'skelstem' ),
            'status'      => 'good',
            'badge'       => [ 'label' => __( 'Security', 'skelstem' ), 'color' => 'blue' ],
            'description' => '<p>' . esc_html__( 'WordPress is not writing its error log anywhere visitors can download it.', 'skelstem' ) . '</p>',
            'actions'     => '',
            'test'        => 'skelstem_public_error_log',
        ];
        if ( ! self::is_inside_site( $path ) ) return $result;

        $exists = file_exists( $path );
        $result['status'] = $exists ? 'critical' : 'recommended';
        $result['badge']['color'] = 'red';
        $result['label'] = $exists
            ? __( 'Anyone can download this site\'s error log', 'skelstem' )
            : __( 'This site\'s error log would be public', 'skelstem' );
        $result['description'] = '<p>' . esc_html__( 'WP_DEBUG_LOG writes errors to a file inside the website folder, where anyone who guesses the address can open it. Error logs can contain email addresses, form details and server paths.', 'skelstem' ) . '</p>'
            . '<p>' . esc_html__( 'In wp-config.php, set WP_DEBUG_LOG to false on a live site, or to a file path outside the website folder. Then delete the existing log.', 'skelstem' ) . '</p>';
        return $result;
    }
}

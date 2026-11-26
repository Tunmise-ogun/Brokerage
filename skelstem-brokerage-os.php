<?php
/**
 * Plugin Name: SKELSTEM Brokerage OS
 * Description: Lead operations, property inventory, inspections, offers, and deal tracking for real estate brokerages.
 * Version: 0.23.0
 * Requires PHP: 7.4
 * Author: SKELSTEM
 * Text Domain: skelstem
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'SKELSTEM_VERSION', '0.23.0' );
define( 'SKELSTEM_PLUGIN_FILE', __FILE__ );
define( 'SKELSTEM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SKELSTEM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SKELSTEM_REST_NS', 'bos/v1' );
define( 'SKELSTEM_COMPANY_ID', 1 );

require_once SKELSTEM_PLUGIN_DIR . 'includes/core/class-autoloader.php';
\SKELSTEM\Core\Autoloader::register();

require_once SKELSTEM_PLUGIN_DIR . 'includes/core/class-activator.php';
require_once SKELSTEM_PLUGIN_DIR . 'includes/core/class-deactivator.php';

register_activation_hook( __FILE__, [ '\SKELSTEM\Core\Activator', 'activate' ] );
register_deactivation_hook( __FILE__, [ '\SKELSTEM\Core\Deactivator', 'deactivate' ] );

add_action( 'plugins_loaded', function () {
    \SKELSTEM\Core\Plugin::instance()->boot();
} );

add_action('init', function () {
    if ( is_admin() && current_user_can('manage_options') ) {
        $role = get_role('administrator');
        if ( $role ) {
            foreach ( \SKELSTEM\Core\Capabilities::all() as $cap ) {
                $role->add_cap( $cap );
            }
        }
    }
}, 1);

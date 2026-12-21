<?php
/**
 * Plugin Name:       SKELSTEM Brokerage OS
 * Plugin URI:        https://skelstem.com/brokerage-os
 * Description:       Lead operations, property inventory, inspections, offers, and deal tracking for real estate brokerages.
 * Version:           0.27.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            SKELSTEM Technology
 * License:           Proprietary - use requires an active SKELSTEM licence agreement.
 * Text Domain:       skelstem
 * Domain Path:       /languages
 * Update URI:        https://updates.skelstem.com/brokerage-os/
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'SKELSTEM_VERSION', '0.27.0' );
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

// Administrators receive every Brokerage OS capability through the
// Capabilities::grant_admin_caps() user_has_cap filter, so no per-request
// role write is needed here.

<?php
/**
 * SKELSTEM Brokerage OS uninstall.
 *
 * Data-preserving by design: deleting this plugin must not erase brokerage
 * records. Keep this file intentionally non-destructive. Permanent data
 * cleanup requires a separately approved process after retention review.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// Intentionally do not delete posts, metadata, options, capabilities, or audit
// records here. Deactivation and plugin removal leave business data intact.

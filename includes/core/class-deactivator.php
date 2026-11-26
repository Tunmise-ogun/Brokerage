<?php
namespace SKELSTEM\Core;

class Deactivator {
    public static function deactivate() {
       wp_clear_scheduled_hook( 'skelstem_digest_tick' );
       wp_clear_scheduled_hook( 'bos_inspection_reminder' );
       wp_clear_scheduled_hook( 'bos_retry_offer_deletion_notifications' );
       wp_clear_scheduled_hook( 'skelstem_license_heartbeat' );
        flush_rewrite_rules();
    }
}

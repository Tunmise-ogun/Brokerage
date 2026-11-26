<?php
namespace SKELSTEM\Core;

class Audit {
    public static function log( $object_id, $action, $data = [] ) {
        $entry = [
            'object_id' => (int) $object_id,
            'action'    => sanitize_key( $action ),
            'user_id'   => get_current_user_id(),
            'data'      => $data,
            'created_at'=> current_time( 'mysql' ),
        ];
        $log = get_post_meta( $object_id, '_skelstem_audit_log', true );
        if ( ! is_array( $log ) ) $log = [];
        $log[] = $entry;
        // Keep last 100 entries.
        if ( count( $log ) > 100 ) $log = array_slice( $log, -100 );
        update_post_meta( $object_id, '_skelstem_audit_log', $log );
    }
}
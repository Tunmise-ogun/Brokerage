<?php
namespace SKELSTEM\Core;

class Permission {
    public static function can( $action, $object = null ) {
        return self::can_for_user( get_current_user_id(), $action, $object );
    }

    public static function can_for_user( $user_id, $action, $object = null ) {
        $user_id = (int) $user_id;
        if ( ! $user_id ) return false;

        if ( user_can( $user_id, 'manage_options' ) ) return true;

        if ( ! user_can( $user_id, $action ) ) return false;

        if ( $object === null ) return true;

        $object_type = is_object( $object ) ? ( $object->post_type ?? '' ) : '';
        if ( $object_type === 'skelstem_lead' ) {
            return self::check_lead_access( $user_id, $object );
        }

        return true;
    }

    private static function check_lead_access( $user_id, $lead ) {
        $scope = Scope::for_user( $user_id );
        if ( $scope['all_teams'] ) return true;
        $owner = (int) get_post_meta( $lead->ID, 'skelstem_lead_owner', true );
        if ( $owner === $user_id ) return true;
        return $scope['include_unassigned'] && $owner === 0;
    }
}

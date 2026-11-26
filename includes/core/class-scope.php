<?php
namespace SKELSTEM\Core;

class Scope {
    public static function for_user( $user_id ) {
        static $cache = [];
        if ( isset( $cache[ $user_id ] ) ) return $cache[ $user_id ];

        if ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'bos_assign_leads' ) ) {
            return $cache[ $user_id ] = [
                'team_ids'          => [],
                'include_unassigned'=> true,
                'all_teams'         => true,
            ];
        }

        return $cache[ $user_id ] = [
            'team_ids'          => [],
            'include_unassigned'=> false,
            'all_teams'         => false,
        ];
    }
}

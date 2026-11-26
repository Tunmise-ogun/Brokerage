<?php
namespace SKELSTEM\Notifications;

/** Per-user delivery choices for Brokerage OS operational notifications. */
class User_Preferences {
    const META_KEY = 'bos_notification_preferences';

    public static function defaults() {
        return [
            'in_app_alerts'               => true,
            'inspection_update_emails'   => true,
            'inspection_reminder_emails' => true,
            'lead_assignment_emails'     => true,
        ];
    }

    public static function for_user( $user_id ) {
        $preferences = self::defaults();
        $saved = get_user_meta( absint( $user_id ), self::META_KEY, true );
        if ( ! is_array( $saved ) ) return $preferences;

        foreach ( $preferences as $key => $default ) {
            if ( array_key_exists( $key, $saved ) ) $preferences[ $key ] = (bool) $saved[ $key ];
        }
        return $preferences;
    }

    public static function enabled( $user_id, $key ) {
        $preferences = self::for_user( $user_id );
        return array_key_exists( $key, $preferences ) && $preferences[ $key ];
    }

    public static function save( $user_id, $input ) {
        if ( ! is_array( $input ) ) $input = [];
        $preferences = [];
        foreach ( self::defaults() as $key => $default ) {
            $preferences[ $key ] = ! empty( $input[ $key ] );
        }
        update_user_meta( absint( $user_id ), self::META_KEY, $preferences );
    }
}

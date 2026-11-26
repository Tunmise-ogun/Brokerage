<?php
namespace SKELSTEM\Notifications;

use SKELSTEM\Leads\Leads_Meta;
use SKELSTEM\Leads\Lead_View_Page;
use SKELSTEM\Leads\Inspections;

class Notifications {
    const CPT = 'bos_notification';
    const LEGACY_CPT = 'skelstem_notification';

    public function register() {
        register_post_type( self::CPT, [
            'public'       => false,
            'show_ui'      => false,
            'show_in_rest' => false,
            'supports'     => [ 'title' ],
            'rewrite'      => false,
        ] );
        self::migrate_legacy_records();

        // Listen to lead engine events (decoupled).
        add_action( 'skelstem_lead_created',        [ $this, 'on_created' ], 10, 1 );
        add_action( 'skelstem_lead_assigned',       [ $this, 'on_assigned' ], 10, 3 );
        add_action( 'skelstem_lead_status_changed', [ $this, 'on_status' ], 10, 3 );
    }

    /** Move notification posts from the former invalid 21-character type name. */
    private static function migrate_legacy_records() {
        if ( get_option( 'bos_notification_post_type_v1' ) ) return;

        $ids = get_posts( [
            'post_type' => self::LEGACY_CPT,
            'post_status' => 'any',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'suppress_filters' => true,
        ] );
        $failed = false;
        foreach ( $ids as $id ) {
            $updated = wp_update_post( [ 'ID' => (int) $id, 'post_type' => self::CPT ], true );
            if ( is_wp_error( $updated ) || ! $updated ) $failed = true;
        }
        if ( ! $failed ) update_option( 'bos_notification_post_type_v1', 1, false );
    }

    /* ---------------- Recipients ---------------- */

    public static function managers() {
        $users = get_users( [ 'role__in' => [ 'administrator', 'skelstem_manager' ], 'fields' => 'ID' ] );
        return array_map( 'intval', $users );
    }

    /* ---------------- In-app store ---------------- */

    public static function push( $user_ids, $type, $message, $ref_id = 0, $ref_type = 'lead', $force = false, $dedupe_key = '' ) {
        $user_ids = array_unique( array_filter( array_map( 'intval', (array) $user_ids ) ) );
        $delivered = 0;
        foreach ( $user_ids as $uid ) {
            if ( ! $force && ! User_Preferences::enabled( $uid, 'in_app_alerts' ) ) continue;
            $user_dedupe_key = $dedupe_key ? sanitize_key( $dedupe_key . '_' . $uid ) : '';
            if ( $user_dedupe_key ) {
                $existing = get_posts( [ 'post_type' => self::CPT, 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => [ [ 'key' => 'skelstem_notif_user', 'value' => $uid ], [ 'key' => 'skelstem_notif_dedupe', 'value' => $user_dedupe_key ] ] ] );
                if ( $existing ) {
                    $existing_id = (int) $existing[0]; update_post_meta( $existing_id, 'skelstem_notif_type', sanitize_key( $type ) ); update_post_meta( $existing_id, 'skelstem_notif_ref_id', (int) $ref_id ); update_post_meta( $existing_id, 'skelstem_notif_ref_type', sanitize_key( $ref_type ) );
                    if ( get_post_meta( $existing_id, 'skelstem_notif_type', true ) === sanitize_key( $type ) && (int) get_post_meta( $existing_id, 'skelstem_notif_ref_id', true ) === (int) $ref_id && get_post_meta( $existing_id, 'skelstem_notif_ref_type', true ) === sanitize_key( $ref_type ) ) $delivered++;
                    continue;
                }
            }
            global $wpdb;
            $transaction_started = $user_dedupe_key && $wpdb->query( 'START TRANSACTION' ) !== false;
            if ( $user_dedupe_key && ! $transaction_started ) continue;
            $id = wp_insert_post( [
                'post_type'   => self::CPT,
                'post_status' => 'publish',
                'post_title'  => wp_strip_all_tags( $message ),
            ], true );
            if ( is_wp_error( $id ) || ! $id ) { if ( $transaction_started ) $wpdb->query( 'ROLLBACK' ); continue; }
            $meta_ok = update_post_meta( $id, 'skelstem_notif_user', $uid ) !== false;
            $meta_ok = update_post_meta( $id, 'skelstem_notif_type', sanitize_key( $type ) ) !== false && $meta_ok;
            $meta_ok = update_post_meta( $id, 'skelstem_notif_ref_id', (int) $ref_id ) !== false && $meta_ok;
            $meta_ok = update_post_meta( $id, 'skelstem_notif_ref_type', sanitize_key( $ref_type ) ) !== false && $meta_ok;
            if ( $user_dedupe_key ) $meta_ok = update_post_meta( $id, 'skelstem_notif_dedupe', $user_dedupe_key ) !== false && $meta_ok;
            $meta_ok = $meta_ok && (int) get_post_meta( $id, 'skelstem_notif_user', true ) === $uid && get_post_meta( $id, 'skelstem_notif_type', true ) === sanitize_key( $type ) && (int) get_post_meta( $id, 'skelstem_notif_ref_id', true ) === (int) $ref_id && get_post_meta( $id, 'skelstem_notif_ref_type', true ) === sanitize_key( $ref_type ) && ( ! $user_dedupe_key || get_post_meta( $id, 'skelstem_notif_dedupe', true ) === $user_dedupe_key );
            if ( ! $meta_ok ) { wp_delete_post( $id, true ); if ( $transaction_started ) $wpdb->query( 'ROLLBACK' ); continue; }
            if ( $transaction_started && $wpdb->query( 'COMMIT' ) === false ) { $wpdb->query( 'ROLLBACK' ); continue; }
            $delivered++;
        }
        return $delivered;
    }

    public static function unread_count( $user_id ) {
        static $cache = [];
        if ( isset( $cache[ $user_id ] ) ) return $cache[ $user_id ];
        $q = new \WP_Query( [
            'post_type'      => self::CPT,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => [
                'relation' => 'AND',
                [ 'key' => 'skelstem_notif_user', 'value' => (int) $user_id ],
                [ 'key' => 'skelstem_notif_read_at', 'compare' => 'NOT EXISTS' ],
            ],
        ] );
        $count = 0;
        foreach ( (array) $q->posts as $notification_id ) {
            if ( get_post_meta( $notification_id, 'skelstem_notif_type', true ) === 'offer.deleted' ) {
                $lead_id = (int) get_post_meta( $notification_id, 'skelstem_notif_ref_id', true ); $lead = get_post( $lead_id );
                if ( ! $lead || ! \SKELSTEM\Core\Permission::can_for_user( $user_id, 'bos_view_deals', $lead ) || ! \SKELSTEM\Core\Permission::can_for_user( $user_id, 'bos_view_leads', $lead ) ) continue;
            }
            $count++;
        }
        return $cache[ $user_id ] = $count;
    }

    public static function for_user( $user_id, $limit = 40 ) {
        $q = new \WP_Query( [
            'post_type'      => self::CPT,
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'meta_query'     => [ [ 'key' => 'skelstem_notif_user', 'value' => (int) $user_id ] ],
        ] );
        $out = [];
        foreach ( $q->posts as $p ) {
            $type = get_post_meta( $p->ID, 'skelstem_notif_type', true );
            $ref_id = (int) get_post_meta( $p->ID, 'skelstem_notif_ref_id', true );
            $ref_type = get_post_meta( $p->ID, 'skelstem_notif_ref_type', true );
            if ( $type === 'offer.deleted' ) {
                $lead = $ref_type === 'lead' ? get_post( $ref_id ) : null;
                if ( ! $lead || ! \SKELSTEM\Core\Permission::can_for_user( $user_id, 'bos_view_deals', $lead ) || ! \SKELSTEM\Core\Permission::can_for_user( $user_id, 'bos_view_leads', $lead ) ) continue;
            }
            $out[] = [
                'id'         => $p->ID,
                'message'    => $p->post_title,
                'type'       => $type,
                'ref_id'     => $ref_id,
                'ref_type'   => $ref_type,
                'read_at'    => get_post_meta( $p->ID, 'skelstem_notif_read_at', true ),
                'created_at' => $p->post_date,
            ];
        }
        return $out;
    }

    public static function mark_read( $id, $user_id ) {
        if ( (int) get_post_meta( $id, 'skelstem_notif_user', true ) !== (int) $user_id ) return false;
        if ( ! get_post_meta( $id, 'skelstem_notif_read_at', true ) ) {
            update_post_meta( $id, 'skelstem_notif_read_at', current_time( 'mysql' ) );
        }
        return true;
    }

    public static function mark_all_read( $user_id ) {
        foreach ( self::for_user( $user_id, 500 ) as $n ) {
            if ( ! $n['read_at'] ) update_post_meta( $n['id'], 'skelstem_notif_read_at', current_time( 'mysql' ) );
        }
    }

    public static function link_for( $ref_type, $ref_id, $type = '', $user_id = 0 ) {
        $user_id = $user_id ?: get_current_user_id();
        if ( in_array( $ref_type, [ 'transaction', 'offer', 'deal' ], true ) && $ref_id ) {
            $transaction = get_post( (int) $ref_id );
            $lead_id = 0;
            if ( $transaction && in_array( $transaction->post_type, [ \SKELSTEM\Deals\Deal_Desk::POST_TYPE, \SKELSTEM\Deals\Deal_Desk::LEGACY_POST_TYPE ], true ) ) {
                $lead_id = (int) get_post_meta( $transaction->ID, $transaction->post_type === \SKELSTEM\Deals\Deal_Desk::LEGACY_POST_TYPE ? 'bos_tx_lead_id' : 'bos_offer_lead_id', true );
                $ref_type = 'offer'; // Older transaction notifications point to offers after the ID-preserving migration.
            } elseif ( $transaction && $transaction->post_type === \SKELSTEM\Deals\Deal_Desk::DEAL_POST_TYPE ) {
                $lead_id = (int) get_post_meta( $transaction->ID, 'bos_deal_lead_id', true );
                $ref_type = 'deal';
            }
            $lead = $lead_id ? get_post( $lead_id ) : null;
            if ( $lead && \SKELSTEM\Core\Permission::can_for_user( $user_id, 'bos_view_deals', $lead ) && \SKELSTEM\Core\Permission::can_for_user( $user_id, 'bos_view_leads', $lead ) ) {
                return \SKELSTEM\Deals\Deal_Desk::page_url( [ $ref_type . '_id' => (int) $ref_id ] );
            }
            return admin_url( 'admin.php?page=bos-offers-deals' );
        }
        if ( $ref_type === 'inspection' && $ref_id && Inspections::visible_to_user( $ref_id, $user_id ) ) {
            return Inspections::admin_url( $ref_id );
        }
        // Older inspection alerts pointed at the lead page, which inspectors cannot open.
        // Resolve them to an appointment assigned to this recipient without exposing lead access.
        if ( $ref_type === 'lead' && $ref_id && strpos( (string) $type, 'inspection' ) === 0 ) {
            $inspection_id = Inspections::latest_visible_for_lead( $ref_id, $user_id );
            if ( $inspection_id ) return Inspections::admin_url( $inspection_id );
            return admin_url( 'admin.php?page=bos-inspections' );
        }
        if ( $ref_type === 'lead' && $ref_id ) return Lead_View_Page::url( $ref_id );
        return admin_url( 'admin.php?page=skelstem-dashboard' );
    }

    /* ---------------- Event handlers ---------------- */

    public function on_created( $lead_id ) {
        $owner = (int) get_post_meta( $lead_id, 'skelstem_lead_owner', true );
        $name  = get_the_title( $lead_id );
        if ( $owner ) {
            $this->on_assigned( $lead_id, $owner, 0 );
            return;
        }
        // Unassigned: managers get an in-app alert (and it appears in the digest).
        self::push( self::managers(), 'lead.unassigned', 'New unassigned lead: ' . $name, $lead_id );
    }

    public function on_assigned( $lead_id, $new_owner, $old_owner ) {
        $actor = get_current_user_id();
        $name  = get_the_title( $lead_id );
        $m     = Leads_Meta::get_all( $lead_id );

        // New owner: email + in-app (skip if they assigned it to themselves).
        if ( $new_owner && $new_owner !== $actor ) {
            $u = get_userdata( $new_owner );
            if ( $u && $u->user_email && User_Preferences::enabled( $new_owner, 'lead_assignment_emails' ) ) {
                Emails::send(
                    $u->user_email,
                    ( $old_owner ? 'Lead reassigned to you: ' : 'New lead assigned to you: ' ) . $name,
                    Emails::lead_card( $lead_id, 'Hi ' . $u->display_name . ', this lead is now yours. Please make first contact as soon as possible.' )
                );
            }
            self::push( $new_owner, 'lead.assigned', ( $old_owner ? 'Lead reassigned to you: ' : 'New lead assigned to you: ' ) . $name, $lead_id );
        }

        // Previous owner: told the lead moved away.
        if ( $old_owner && $old_owner !== $new_owner && $old_owner !== $actor ) {
            $pu = get_userdata( $old_owner );
            $nu = get_userdata( $new_owner );
            if ( $pu && $pu->user_email && User_Preferences::enabled( $old_owner, 'lead_assignment_emails' ) ) {
                Emails::send(
                    $pu->user_email,
                    'Lead reassigned: ' . $name,
                    '<p>Hi ' . esc_html( $pu->display_name ) . ', the lead <strong>' . esc_html( $name ) . '</strong> has been reassigned to <strong>' . esc_html( $nu ? $nu->display_name : 'another user' ) . '</strong>.</p>'
                );
            }
            self::push( $old_owner, 'lead.reassigned_away', 'Lead reassigned away from you: ' . $name, $lead_id );
        }

        // Managers: in-app on reassignment (not on first assignment — that's noise).
        if ( $old_owner ) {
            $nu = get_userdata( $new_owner );
            self::push( array_diff( self::managers(), [ $actor ] ), 'lead.reassigned', 'Lead reassigned: ' . $name . ' → ' . ( $nu ? $nu->display_name : '#' . $new_owner ), $lead_id );
        }
    }

    public function on_status( $lead_id, $from, $to ) {
        if ( ! in_array( $to, [ 'won', 'lost' ], true ) ) return;
        $actor = get_current_user_id();
        $name  = get_the_title( $lead_id );
        self::push( array_diff( self::managers(), [ $actor ] ), 'lead.' . $to, 'Lead marked ' . strtoupper( $to ) . ': ' . $name, $lead_id );
    }
}

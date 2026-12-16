<?php
namespace SKELSTEM\Notifications;

use SKELSTEM\Leads\Lead_View_Page;
use SKELSTEM\Leads\Leads_Service;
use SKELSTEM\Leads\Inspections;

class Digest {
    const HOOK = 'skelstem_digest_tick';

    public function register() {
        add_action( self::HOOK, [ self::class, 'tick' ] );
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time() + 60, 'hourly', self::HOOK );
        }
        add_action( 'admin_post_skelstem_digest_test', [ self::class, 'handle_test' ] );
    }

    public static function settings() {
        $o = get_option( 'skelstem_settings', [] );
        return [
            'enabled'   => isset( $o['digest_enabled'] ) ? (bool) $o['digest_enabled'] : true,
            'send_time' => $o['digest_send_time'] ?? '07:00',
            'roles'     => ! empty( $o['digest_roles'] ) && is_array( $o['digest_roles'] ) ? $o['digest_roles'] : [ 'administrator', 'skelstem_manager' ],
        ];
    }

    public static function user_is_eligible( $user_id ) {
        $u = get_userdata( $user_id );
        return $u && user_can( $u, 'bos_view_leads' ) && array_intersect( (array) $u->roles, self::settings()['roles'] );
    }

    /** Eligible users minus opt-outs, de-duplicated (multi-role users appear once). */
    public static function recipients() {
        $ids = get_users( [ 'role__in' => self::settings()['roles'], 'fields' => 'ID' ] );
        $ids = array_unique( array_map( 'intval', $ids ) );
        return array_values( array_filter( $ids, function ( $id ) {
            return self::user_is_eligible( $id ) && ! get_user_meta( $id, 'skelstem_digest_opt_out', true );
        } ) );
    }

    /** Hourly cron tick: send once per user per local day, once the send time has passed. */
    public static function tick() {
        $s = self::settings();
        if ( ! $s['enabled'] ) return;
        if ( wp_date( 'H:i' ) < $s['send_time'] ) return;

        $today = wp_date( 'Y-m-d' );
        foreach ( self::recipients() as $uid ) {
            if ( get_user_meta( $uid, 'skelstem_digest_last_sent', true ) === $today ) continue;
            // Build each digest with the recipient's lead and inspection scope.
            if ( self::send_to( $uid ) ) {
                update_user_meta( $uid, 'skelstem_digest_last_sent', $today );
            }
        }
    }

    public static function send_to( $user_id, $data = null ) {
        $u = get_userdata( $user_id );
        if ( ! $u || ! $u->user_email ) return false;
        $data = $data ?: self::data( $user_id );
        return Emails::send( $u->user_email, 'Daily operations digest — ' . wp_date( 'D j M' ), self::html( $data, $u ) );
    }

    public static function handle_test() {
        check_admin_referer( 'skelstem_digest_test' );
        if ( ! current_user_can( 'bos_manage_settings' ) ) wp_die( 'Not allowed.' );
        $ok = self::send_to( get_current_user_id() );
        wp_safe_redirect( add_query_arg( [ 'page' => 'skelstem-settings', 'digest_test' => $ok ? 1 : 0 ], admin_url( 'admin.php' ) ) );
        exit;
    }

    /* ---------------- Data ---------------- */

    private static function q( $args, $user_id = 0 ) {
        if ( $user_id && ! user_can( $user_id, 'bos_assign_leads' ) && ! user_can( $user_id, 'manage_options' ) ) {
            $owner_scope = [ 'key' => 'skelstem_lead_owner', 'value' => (string) (int) $user_id, 'compare' => '=' ];
            $args['meta_query'] = empty( $args['meta_query'] )
                ? [ $owner_scope ]
                : [ 'relation' => 'AND', $owner_scope, $args['meta_query'] ];
        }
        return new \WP_Query( array_merge( [
            'post_type'      => 'skelstem_lead',
            'post_status'    => 'publish',
            'posts_per_page' => 10,
            'orderby'        => 'date',
            'order'          => 'ASC',
        ], $args ) );
    }

    public static function data( $user_id = 0 ) {
        $user_id = absint( $user_id ?: get_current_user_id() );
        $open = [ 'key' => 'skelstem_lead_status', 'value' => [ 'won', 'lost' ], 'compare' => 'NOT IN' ];
        $now  = current_time( 'mysql' );
        $sla  = (int) ( get_option( 'skelstem_settings' )['sla_first_response'] ?? 60 );

        $new = self::q( [ 'order' => 'DESC', 'date_query' => [ [ 'after' => '24 hours ago' ] ] ], $user_id );

        $unassigned = self::q( [ 'meta_query' => [
            'relation' => 'AND', $open,
            [ 'relation' => 'OR',
                [ 'key' => 'skelstem_lead_owner', 'compare' => 'NOT EXISTS' ],
                [ 'key' => 'skelstem_lead_owner', 'value' => '0' ],
                [ 'key' => 'skelstem_lead_owner', 'value' => '' ],
            ],
        ] ], $user_id );

        $uncontacted = self::q( [ 'meta_query' => [
            'relation' => 'AND', $open,
            [ 'key' => 'skelstem_lead_first_contact_at', 'compare' => 'NOT EXISTS' ],
        ] ], $user_id );

        $overdue = self::q( [ 'meta_key' => 'skelstem_lead_next_follow_up', 'orderby' => 'meta_value', 'meta_query' => [
            'relation' => 'AND', $open,
            [ 'key' => 'skelstem_lead_next_follow_up', 'value' => $now, 'compare' => '<', 'type' => 'DATETIME' ],
        ] ], $user_id );

        return [
            'sla'         => $sla,
            'inspections' => Inspections::upcoming( 20, $user_id, $user_id && user_can( $user_id, 'bos_view_all_inspections' ) ),
            'new'         => [ 'count' => (int) $new->found_posts,         'items' => $new->posts ],
            'unassigned'  => [ 'count' => (int) $unassigned->found_posts,  'items' => $unassigned->posts ],
            'uncontacted' => [ 'count' => (int) $uncontacted->found_posts, 'items' => $uncontacted->posts ],
            'overdue'     => [ 'count' => (int) $overdue->found_posts,     'items' => $overdue->posts ],
        ];
    }

    /* ---------------- Render ---------------- */

    private static function rows( $posts, $mode, $sla ) {
        if ( ! $posts ) return '<p style="color:#646970;margin:4px 0 0">Nothing here.</p>';
        $now  = current_time( 'timestamp' );
        $html = '<table cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:13px;margin-top:6px">';
        foreach ( $posts as $p ) {
            $owner = (int) get_post_meta( $p->ID, 'skelstem_lead_owner', true );
            $own   = $owner ? ( get_userdata( $owner )->display_name ?? '' ) : '<span style="color:#b32d2e">Unassigned</span>';
            $created = get_post_meta( $p->ID, 'skelstem_lead_created_at', true ) ?: $p->post_date;
            if ( $mode === 'overdue' ) {
                $due = strtotime( get_post_meta( $p->ID, 'skelstem_lead_next_follow_up', true ) );
                $when = '<span style="color:#b32d2e">' . human_time_diff( $due, $now ) . ' overdue</span>';
            } else {
                $mins = (int) floor( ( $now - strtotime( $created ) ) / 60 );
                $when = human_time_diff( strtotime( $created ), $now ) . ' ago';
                if ( $mode === 'uncontacted' && $mins > $sla ) $when = '<span style="color:#b32d2e">' . $when . ' — SLA breached</span>';
            }
            $html .= '<tr>'
                . '<td style="padding:6px 0;border-bottom:1px solid #f0f0f1"><a href="' . esc_url( Lead_View_Page::url( $p->ID ) ) . '" style="color:#2271b1;font-weight:600">' . esc_html( $p->post_title ) . '</a></td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #f0f0f1;color:#50575e">' . esc_html( \SKELSTEM\Leads\Leads_Service::source_label( get_post_meta( $p->ID, 'skelstem_lead_source', true ) ) ) . '</td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #f0f0f1">' . $own . '</td>'
                . '<td style="padding:6px 0;border-bottom:1px solid #f0f0f1;text-align:right;white-space:nowrap">' . $when . '</td>'
                . '</tr>';
        }
        return $html . '</table>';
    }

    public static function html( $d, $user ) {
        $kpi = function ( $label, $n, $alert = false ) {
            return '<td style="padding:0 6px"><div style="background:#f6f7f7;border-radius:8px;padding:12px;text-align:center"><div style="font-size:11px;text-transform:uppercase;color:#646970">' . $label . '</div><div style="font-size:26px;font-weight:700;color:' . ( $alert && $n ? '#d63638' : '#1d2327' ) . '">' . (int) $n . '</div></div></td>';
        };
        $sec = function ( $title, $count, $body ) {
            return '<h3 style="margin:22px 0 4px;font-size:15px">' . $title . ' <span style="color:#646970;font-weight:400">(' . (int) $count . ')</span></h3>' . $body;
        };

        $h  = '<p>Good morning ' . esc_html( $user->display_name ) . ', here is what needs attention today.</p>';
        $h .= '<table cellpadding="0" cellspacing="0" style="width:100%;margin:10px -6px"><tr>'
            . $kpi( 'New (24h)', $d['new']['count'] )
            . $kpi( 'Unassigned', $d['unassigned']['count'], true )
            . $kpi( 'Uncontacted', $d['uncontacted']['count'], true )
            . $kpi( 'Overdue', $d['overdue']['count'], true )
            . '</tr></table>';
        $h .= $sec( 'Unassigned leads', $d['unassigned']['count'], self::rows( $d['unassigned']['items'], 'unassigned', $d['sla'] ) );
        $h .= $sec( 'Uncontacted leads', $d['uncontacted']['count'], self::rows( $d['uncontacted']['items'], 'uncontacted', $d['sla'] ) );
        $h .= $sec( 'Overdue follow-ups', $d['overdue']['count'], self::rows( $d['overdue']['items'], 'overdue', $d['sla'] ) );
        $h .= $sec( 'New leads (last 24h)', $d['new']['count'], self::rows( $d['new']['items'], 'new', $d['sla'] ) );
        $h .= '<h3>Upcoming inspections</h3><p><strong>' . esc_html( Inspections::DISCLOSURE ) . '</strong></p>';
        if ( empty( $d['inspections'] ) ) $h .= '<p>None scheduled.</p>';
        foreach ( $d['inspections'] as $inspection ) {
            $lead = get_post( (int) $inspection->lead_id );
            if ( ! $lead ) continue;
            $h .= '<p><a href="' . esc_url( Lead_View_Page::url( $lead->ID ) ) . '">' . esc_html( $lead->post_title ) . '</a> — ' . esc_html( Inspections::display_time( $inspection ) ) . ' (' . esc_html( Inspections::statuses()[ $inspection->status ] ?? '' ) . ')</p>';
        }
        $h .= Emails::button( admin_url( 'admin.php?page=skelstem-dashboard' ), 'Open dashboard' );
        $h .= '<p style="color:#646970;font-size:12px;margin-top:18px">You receive this because of your role. You can opt out under <a href="' . esc_url( admin_url( 'profile.php' ) ) . '">your profile</a> → Brokerage OS notifications.</p>';
        return $h;
    }
}

<?php
namespace SKELSTEM\Leads;

use SKELSTEM\Core\Permission;
use SKELSTEM\Notifications\Emails;
use SKELSTEM\Notifications\Notifications;
use SKELSTEM\Notifications\User_Preferences;

/** Inspection appointments are independent of the lead sales pipeline. */
class Inspections {
    const CPT = 'skelstem_inspection';
    const EVENT_CPT = 'skelstem_ins_event';
    const DISCLOSURE = 'Appointment status and property access are tracked separately.';

    public function register() {
        register_post_type( self::CPT, [
            'public' => false, 'show_ui' => false, 'show_in_rest' => false,
            'supports' => [ 'title' ], 'rewrite' => false,
        ] );
        register_post_type( self::EVENT_CPT, [
            'public' => false, 'show_ui' => false, 'show_in_rest' => false,
            'supports' => [ 'title' ], 'rewrite' => false,
        ] );
        self::migrate_legacy_records();
    }

    public function register_actions() {
        add_action( 'admin_post_skelstem_inspection_action', [ $this, 'handle' ] );
        add_action( 'admin_post_skelstem_inspection_follow_up_done', [ $this, 'handle_follow_up_done' ] );
        add_action( 'admin_post_skelstem_inspection_delete', [ $this, 'handle_delete' ] );
        add_action( 'admin_post_skelstem_inspection_restore', [ $this, 'handle_restore' ] );
        add_action( 'admin_post_bos_inspection_prospect_response', [ $this, 'handle_prospect_response' ] );
        add_action( 'admin_post_nopriv_bos_inspection_prospect_response', [ $this, 'handle_prospect_response' ] );
        add_action( 'bos_inspection_reminder', [ $this, 'send_reminder' ], 10, 2 );
        add_action( 'skelstem_inspection_changed', [ $this, 'notify' ], 10, 4 );
        add_action( 'update_option_skelstem_settings', [ self::class, 'settings_updated' ], 10, 2 );
    }

    public static function statuses() {
        return [ 'requested' => 'Requested', 'scheduled' => 'Scheduled', 'confirmed' => 'Confirmed by prospect and staff',
            'completed' => 'Completed', 'no_show' => 'No-show', 'cancelled' => 'Cancelled' ];
    }

    public static function access_statuses() {
        return [ 'pending' => 'Pending confirmation', 'confirmed' => 'Access confirmed', 'unavailable' => 'Unavailable' ];
    }

    public static function outcomes() {
        return [ 'interested' => 'Interested', 'considering' => 'Needs time to decide', 'alternative' => 'Wants an alternative property',
            'unsuitable' => 'Property unsuitable', 'other' => 'Other' ];
    }

    public static function next_actions() {
        return [ 'follow_up' => 'Follow up with prospect', 'negotiate' => 'Begin or continue negotiation',
            'another_viewing' => 'Arrange another viewing', 'recommend_property' => 'Recommend another property',
            'close_lead' => 'Close the lead', 'none' => 'No further action' ];
    }

    /** Property adapters may provide their post types with the bos_inspection_property_post_types filter. */
    public static function property_types( $lead_id = 0 ) {
        $types = apply_filters( 'bos_inspection_property_post_types', [] );
        if ( ! is_array( $types ) || ! $types ) {
            $types = [];
            foreach ( get_post_types( [ 'public' => true ], 'names' ) as $type ) {
                if ( preg_match( '/property|estate|listing|realty/i', $type ) ) $types[] = $type;
            }
        }
        $types = array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );
        $linked = $lead_id ? absint( get_post_meta( $lead_id, 'skelstem_lead_property_id', true ) ) : 0;
        $linked_post = $linked ? get_post( $linked ) : null;
        if ( $linked_post && $linked_post->post_status === 'publish' && ! in_array( $linked_post->post_type, [ 'skelstem_lead', self::CPT, self::EVENT_CPT ], true ) ) {
            $types[] = $linked_post->post_type;
        }
        return array_values( array_unique( $types ) );
    }

    public static function properties( $lead_id = 0, $inspectable_only = true ) {
        $types = self::property_types( $lead_id );
        if ( ! $types ) return [];
        $posts = get_posts( [ 'post_type' => $types, 'post_status' => 'publish', 'posts_per_page' => 500,
            'orderby' => 'title', 'order' => 'ASC', 'suppress_filters' => false ] );
        if ( ! $inspectable_only ) return $posts;
        return array_values( array_filter( $posts, static function ( $property ) use ( $lead_id ) {
            return apply_filters( 'bos_inspection_property_inspectable', true, $property, $lead_id );
        } ) );
    }

    private static function property_is_valid( $property_id, $lead_id ) {
        $property = get_post( $property_id );
        if ( ! $property || $property->post_status !== 'publish' || $property->post_type === 'skelstem_lead'
            || ! in_array( $property->post_type, self::property_types( $lead_id ), true ) ) return false;
        return (bool) apply_filters( 'bos_inspection_property_inspectable', true, $property, $lead_id );
    }

    private static function data( $id ) {
        $post = get_post( $id );
        if ( ! $post || $post->post_type !== self::CPT ) return null;
        $at = get_post_meta( $id, 'skelstem_ins_start_utc', true );
        if ( ! $at ) {
            // One-time compatibility for records created by the original plugin.
            $legacy = get_post_meta( $id, 'skelstem_ins_at', true );
            if ( $legacy ) {
                $local = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $legacy, wp_timezone() );
                if ( $local ) $at = $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
            }
        }
        $status = get_post_meta( $id, 'skelstem_ins_status', true );
        if ( $status === 'rescheduled' ) $status = 'scheduled';
        return (object) [
            'ID' => (int) $id, 'lead_id' => (int) get_post_meta( $id, 'skelstem_ins_lead_id', true ),
            'property_id' => (int) get_post_meta( $id, 'skelstem_ins_property_id', true ),
            'agent_id' => (int) get_post_meta( $id, 'skelstem_ins_agent_id', true ),
            'staff_id' => (int) get_post_meta( $id, 'skelstem_ins_staff_id', true ),
            'start_utc' => $at, 'end_utc' => get_post_meta( $id, 'skelstem_ins_end_utc', true ),
            'timezone' => get_post_meta( $id, 'skelstem_ins_timezone', true ) ?: wp_timezone_string(),
            'duration' => (int) get_post_meta( $id, 'skelstem_ins_duration', true ) ?: 60,
            'status' => $status ?: 'requested', 'access_status' => get_post_meta( $id, 'skelstem_ins_access_status', true ) ?: 'pending',
            'outcome' => get_post_meta( $id, 'skelstem_ins_outcome', true ),
            'feedback' => get_post_meta( $id, 'skelstem_ins_feedback', true ),
            'next_action' => get_post_meta( $id, 'skelstem_ins_next_action', true ),
            'next_follow_up' => get_post_meta( $id, 'skelstem_ins_next_follow_up', true ),
            'follow_up_done' => (bool) get_post_meta( $id, 'skelstem_ins_follow_up_done', true ),
            'notes' => get_post_meta( $id, 'skelstem_ins_notes', true ),
            'cancellation_reason' => get_post_meta( $id, 'skelstem_ins_cancellation_reason', true ),
        ];
    }

    public static function for_lead( $lead_id ) {
        $posts = get_posts( [ 'post_type' => self::CPT, 'post_status' => 'publish', 'posts_per_page' => 100,
            'orderby' => 'date', 'order' => 'DESC', 'meta_query' => [ 'relation' => 'AND',
                [ 'key' => 'skelstem_ins_lead_id', 'value' => (int) $lead_id ],
                [ 'key' => 'skelstem_ins_deleted_at', 'compare' => 'NOT EXISTS' ],
            ] ] );
        return array_values( array_filter( array_map( static function ( $p ) { return self::data( $p->ID ); }, $posts ) ) );
    }

    public static function admin_url( $id = 0 ) {
        $url = admin_url( 'admin.php?page=bos-inspections' );
        return $id ? add_query_arg( 'inspection_id', absint( $id ), $url ) . '#bos-inspection-' . absint( $id ) : $url;
    }

    public static function visible_to_user( $id, $user_id, $include_deleted = false ) {
        $row = self::data( $id );
        $user_id = absint( $user_id );
        if ( ! $row || ! $user_id || ! user_can( $user_id, 'bos_view_inspections' ) ) return false;
        if ( ! $include_deleted && get_post_meta( $id, 'skelstem_ins_deleted_at', true ) ) return false;
        if ( user_can( $user_id, 'bos_view_all_inspections' ) ) return true;
        return $row->agent_id === $user_id || $row->staff_id === $user_id;
    }

    public static function latest_visible_for_lead( $lead_id, $user_id ) {
        if ( ! user_can( absint( $user_id ), 'bos_view_inspections' ) ) return 0;
        $posts = get_posts( [
            'post_type' => self::CPT,
            'post_status' => 'publish',
            'posts_per_page' => 100,
            'orderby' => 'date',
            'order' => 'DESC',
            'fields' => 'ids',
            'meta_query' => [
                'relation' => 'AND',
                [ 'key' => 'skelstem_ins_lead_id', 'value' => absint( $lead_id ) ],
                [ 'key' => 'skelstem_ins_deleted_at', 'compare' => 'NOT EXISTS' ],
            ],
        ] );
        foreach ( $posts as $id ) {
            if ( self::visible_to_user( $id, $user_id ) ) return (int) $id;
        }
        return 0;
    }

    public static function upcoming( $limit = 10, $user_id = 0, $all = true ) {
        $meta = [ 'relation' => 'AND',
            [ 'key' => 'skelstem_ins_status', 'value' => [ 'requested', 'scheduled', 'confirmed', 'rescheduled' ], 'compare' => 'IN' ],
            [ 'key' => 'skelstem_ins_start_utc', 'value' => gmdate( 'Y-m-d H:i:s' ), 'compare' => '>=', 'type' => 'DATETIME' ],
            [ 'key' => 'skelstem_ins_deleted_at', 'compare' => 'NOT EXISTS' ],
        ];
        if ( $user_id && ! $all ) $meta[] = [ 'relation' => 'OR',
            [ 'key' => 'skelstem_ins_agent_id', 'value' => (int) $user_id ],
            [ 'key' => 'skelstem_ins_staff_id', 'value' => (int) $user_id ],
        ];
        $posts = get_posts( [ 'post_type' => self::CPT, 'post_status' => 'publish', 'posts_per_page' => max( 1, (int) $limit ),
            'meta_key' => 'skelstem_ins_start_utc', 'orderby' => 'meta_value', 'order' => 'ASC', 'meta_query' => $meta ] );
        $now = gmdate( 'Y-m-d H:i:s' );
        return array_values( array_filter( array_map( static function ( $p ) use ( $now ) {
            $row = self::data( $p->ID );
            return $row && $row->start_utc && $row->start_utc >= $now ? $row : null;
        }, $posts ) ) );
    }

    public static function visible_to_current_user( $id ) {
        return self::visible_to_user( $id, get_current_user_id() );
    }

    public static function list_for_current_user( $args = [] ) {
        $all = current_user_can( 'bos_view_all_inspections' );
        $q = [ 'post_type' => self::CPT, 'post_status' => 'publish', 'posts_per_page' => 500,
            'orderby' => 'date', 'order' => 'DESC' ];
        if ( ! $all ) $q['meta_query'] = [ 'relation' => 'OR',
            [ 'key' => 'skelstem_ins_agent_id', 'value' => get_current_user_id() ],
            [ 'key' => 'skelstem_ins_staff_id', 'value' => get_current_user_id() ],
        ];
        $rows = array_map( static function ( $p ) { return self::data( $p->ID ); }, get_posts( $q ) );
        $rows = array_filter( $rows );
        $show_deleted = ! empty( $args['deleted'] );
        $rows = array_filter( $rows, static function ( $row ) use ( $show_deleted ) {
            $is_deleted = (bool) get_post_meta( $row->ID, 'skelstem_ins_deleted_at', true );
            return $show_deleted === $is_deleted;
        } );
        $status = sanitize_key( $args['status'] ?? '' );
        $from = sanitize_text_field( $args['from'] ?? '' );
        $to = sanitize_text_field( $args['to'] ?? '' );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) $from = '';
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) $to = '';
        $property = absint( $args['property'] ?? 0 );
        $agent = absint( $args['agent'] ?? 0 );
        $search = sanitize_text_field( $args['search'] ?? '' );
        if ( isset( $args['attention'] ) && $args['attention'] ) {
            $rows = array_filter( $rows, static function ( $r ) {
                $followup_due = $r->next_follow_up && $r->next_follow_up <= current_time( 'mysql' );
                $upcoming = $r->start_utc && $r->start_utc >= gmdate( 'Y-m-d H:i:s' ) && in_array( $r->status, [ 'requested', 'scheduled', 'confirmed' ], true );
                return ( $upcoming && $r->access_status !== 'confirmed' )
                    || ( $r->status === 'no_show' && ! $r->follow_up_done && ( ! $r->next_follow_up || $followup_due ) )
                    || ( $r->status === 'completed' && ! $r->follow_up_done && ! in_array( $r->next_action, [ '', 'none', 'close_lead' ], true ) && $followup_due );
            } );
        }
        if ( $status ) $rows = array_filter( $rows, static function ( $r ) use ( $status ) { return $r->status === $status; } );
        if ( $property ) $rows = array_filter( $rows, static function ( $r ) use ( $property ) { return $r->property_id === $property; } );
        if ( $agent && $all ) $rows = array_filter( $rows, static function ( $r ) use ( $agent ) { return $r->agent_id === $agent; } );
        if ( $from ) $rows = array_filter( $rows, static function ( $r ) use ( $from ) {
            if ( ! $r->start_utc ) return false;
            $day = ( new \DateTimeImmutable( $r->start_utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
            return $day >= $from;
        } );
        if ( $to ) $rows = array_filter( $rows, static function ( $r ) use ( $to ) {
            if ( ! $r->start_utc ) return false;
            $day = ( new \DateTimeImmutable( $r->start_utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
            return $day <= $to;
        } );
        if ( $search !== '' ) {
            $needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
            $numeric_id = preg_replace( '/^#?\s*(?:inspection\s*)?#?/', '', $needle );
            $rows = array_filter( $rows, static function ( $row ) use ( $needle, $numeric_id ) {
                $property = get_post( $row->property_id );
                $lead = get_post( $row->lead_id );
                $haystacks = [ (string) $row->ID, $property ? $property->post_title : '' ];
                if ( $lead && Permission::can( 'bos_view_leads', $lead ) ) $haystacks[] = $lead->post_title;
                foreach ( $haystacks as $value ) {
                    $value = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $value ) : strtolower( (string) $value );
                    if ( strpos( $value, $needle ) !== false || ( $numeric_id !== '' && ctype_digit( $numeric_id ) && (string) $row->ID === $numeric_id ) ) return true;
                }
                return false;
            } );
        }
        usort( $rows, static function ( $a, $b ) { return strcmp( $a->start_utc, $b->start_utc ); } );
        return array_values( $rows );
    }

    public function handle() {
        $id = absint( $_POST['inspection_id'] ?? 0 );
        $lead_id = absint( $_POST['lead_id'] ?? 0 );
        check_admin_referer( 'bos_inspection_' . ( $id ?: $lead_id ) );
        $lead = get_post( $lead_id );
        if ( ! $lead || $lead->post_type !== 'skelstem_lead' || ! current_user_can( 'bos_manage_inspections' ) ) {
            wp_die( esc_html__( 'Not allowed to manage this inspection.', 'skelstem' ), '', [ 'response' => 403 ] );
        }
        $existing = $id ? self::data( $id ) : null;
        if ( $id && ( ! $existing || $existing->lead_id !== $lead_id || ! self::visible_to_current_user( $id ) ) ) {
            wp_die( esc_html__( 'Inspection not found or not assigned to you.', 'skelstem' ), '', [ 'response' => 404 ] );
        }
        $lead_editor = Permission::can( 'bos_edit_leads', $lead );
        $assigned_only = $id && ! $lead_editor && ( $existing->agent_id === get_current_user_id() || $existing->staff_id === get_current_user_id() );
        if ( ! $lead_editor && ! $assigned_only ) wp_die( esc_html__( 'You cannot manage this lead or inspection.', 'skelstem' ), '', [ 'response' => 403 ] );

        $old_status = $existing ? $existing->status : '';
        $old_start = $existing ? $existing->start_utc : '';
        $status = sanitize_key( wp_unslash( $_POST['status'] ?? ( $id ? $old_status : 'scheduled' ) ) );
        $access = sanitize_key( wp_unslash( $_POST['access_status'] ?? ( $existing->access_status ?? 'pending' ) ) );
        $outcome = sanitize_key( wp_unslash( $_POST['outcome'] ?? ( $existing->outcome ?? '' ) ) );
        $next_action = sanitize_key( wp_unslash( $_POST['next_action'] ?? ( $existing->next_action ?? '' ) ) );
        $feedback = sanitize_textarea_field( wp_unslash( $_POST['feedback'] ?? ( $existing->feedback ?? '' ) ) );
        $notes = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? ( $existing->notes ?? '' ) ) );
        $reason = sanitize_textarea_field( wp_unslash( $_POST['cancellation_reason'] ?? ( $existing->cancellation_reason ?? '' ) ) );
        $lost_reason = sanitize_key( wp_unslash( $_POST['lost_reason'] ?? '' ) );
        $follow_up_done = isset( $_POST['follow_up_done'] ) && $_POST['follow_up_done'] === '1';
        $follow_up_input = sanitize_text_field( wp_unslash( $_POST['next_follow_up'] ?? '' ) );
        if ( ! $follow_up_input && $existing ) $follow_up_input = $existing->next_follow_up;
        $follow_up_dt = null;
        if ( $follow_up_input ) {
            $follow_up_dt = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', str_replace( ' ', 'T', $follow_up_input ), wp_timezone() );
            if ( ! $follow_up_dt ) $follow_up_dt = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $follow_up_input, wp_timezone() );
        }
        $follow_up = $follow_up_dt ? $follow_up_dt->format( 'Y-m-d H:i:s' ) : '';
        $posted_property_id = absint( $_POST['property_id'] ?? 0 );
        $property_id = $assigned_only ? $existing->property_id : ( $posted_property_id ?: ( $existing->property_id ?? (int) get_post_meta( $lead_id, 'skelstem_lead_property_id', true ) ) );
        $agent_id = $assigned_only ? $existing->agent_id : absint( $_POST['agent_id'] ?? get_post_meta( $lead_id, 'skelstem_lead_owner', true ) );
        $staff_id = $assigned_only ? $existing->staff_id : absint( $_POST['staff_id'] ?? 0 );
        if ( ! $agent_id ) $agent_id = get_current_user_id();
        $at_input = $assigned_only ? '' : sanitize_text_field( wp_unslash( $_POST['at'] ?? '' ) );
        $duration = $assigned_only ? ( $existing->duration ?? 60 ) : absint( $_POST['duration'] ?? 60 );
        $start = null;
        if ( $at_input ) $start = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $at_input, wp_timezone() );
        elseif ( $existing && $existing->start_utc ) $start = ( new \DateTimeImmutable( $existing->start_utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() );
        $end = $start ? $start->modify( '+' . $duration . ' minutes' ) : null;
        $start_utc = $start ? $start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : '';
        $end_utc = $end ? $end->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : '';
        $time_changed = $existing && $old_start && $old_start !== $start_utc;
        $property_changed = $existing && (int) $existing->property_id !== (int) $property_id;
        if ( $time_changed && $status === 'confirmed' ) $status = 'scheduled';
        if ( $time_changed ) $access = 'pending';
        $now = new \DateTimeImmutable( 'now', wp_timezone() );
        $errors = [];
        if ( ! isset( self::statuses()[ $status ] ) ) $errors[] = 'Choose a valid inspection status.';
        if ( $outcome && ! isset( self::outcomes()[ $outcome ] ) ) $errors[] = 'Choose a valid inspection outcome.';
        if ( $next_action && ! isset( self::next_actions()[ $next_action ] ) ) $errors[] = 'Choose a valid next action.';
        if ( ! $existing && ! in_array( $status, [ 'requested', 'scheduled' ], true ) ) $errors[] = 'A new inspection must start as Requested or Scheduled.';
        if ( ! isset( self::access_statuses()[ $access ] ) ) $errors[] = 'Choose a valid property access status.';
        if ( $start && $start->format( 'Y-m-d\TH:i' ) !== $at_input && ! $assigned_only ) $errors[] = 'Enter a valid date and time.';
        if ( ! $start || ! $end || ! in_array( $duration, [ 30, 60, 90 ], true ) ) $errors[] = 'Choose a date and a 30, 60, or 90 minute duration.';
        if ( $start && $start->getTimestamp() <= $now->getTimestamp() && ! $existing ) $errors[] = 'New appointments must be in the future.';
        if ( $start && $existing && $start->getTimestamp() <= $now->getTimestamp() && $start_utc !== $old_start ) $errors[] = 'Reschedule to a future time.';
        if ( $status === 'no_show' && $start && $start->getTimestamp() > $now->getTimestamp() ) $errors[] = 'A no-show can only be recorded after the appointment time.';
        if ( $status === 'completed' && $start && $start->getTimestamp() > $now->getTimestamp() ) $errors[] = 'An inspection cannot be completed before its scheduled start.';
        $active_appointment = in_array( $status, [ 'requested', 'scheduled', 'confirmed' ], true );
        if ( ! $assigned_only && $active_appointment && ! self::property_is_valid( $property_id, $lead_id ) ) $errors[] = 'Choose a published property from the connected property catalogue.';
        if ( $existing && ! current_user_can( 'bos_view_all_inspections' ) && ! $active_appointment && $property_id !== $existing->property_id ) $errors[] = 'Closed inspections must keep their original property link.';
        if ( $agent_id && ( ! get_userdata( $agent_id ) || ! user_can( $agent_id, 'bos_manage_inspections' ) ) ) $errors[] = 'Choose an authorised sales agent.';
        if ( $staff_id && ( ! get_userdata( $staff_id ) || ! user_can( $staff_id, 'bos_manage_inspections' ) ) ) $errors[] = 'Choose authorised inspection staff.';
        if ( $status === 'completed' && ( ! isset( self::outcomes()[ $outcome ] ) || ! isset( self::next_actions()[ $next_action ] ) ) ) $errors[] = 'Record the inspection outcome and next action before completing it.';
        if ( $status === 'no_show' && $next_action !== 'follow_up' ) $errors[] = 'A no-show requires a follow-up action.';
        if ( in_array( $next_action, [ 'follow_up', 'another_viewing', 'recommend_property' ], true ) && ! $follow_up ) $errors[] = 'Set a follow-up date for the selected next action.';
        if ( $follow_up && ! $next_action ) $errors[] = 'Choose a next action for the follow-up date.';
        $close_lead_now = $next_action === 'close_lead' && ( ! $existing || $existing->next_action !== 'close_lead' );
        if ( $close_lead_now && ( ! $lead_editor || ! current_user_can( 'bos_move_lead_lost' ) ) ) $errors[] = 'Only authorised lead managers can close a lead as lost.';
        if ( $close_lead_now && ! isset( Leads_Service::lost_reasons()[ $lost_reason ] ) ) $errors[] = 'Choose a valid lead loss reason.';
        if ( $close_lead_now && in_array( get_post_meta( $lead_id, 'skelstem_lead_status', true ), [ 'won', 'lost' ], true ) ) $errors[] = 'Reopen the lead before changing its closed status.';
        if ( $next_action === 'close_lead' && $status !== 'completed' ) $errors[] = 'Close the lead only after recording a completed inspection.';
        if ( $follow_up_input && ! $follow_up_dt ) $errors[] = 'Enter a valid follow-up date and time.';
        if ( $follow_up_dt && $follow_up_dt->getTimestamp() <= $now->getTimestamp() && ( ! $existing || $follow_up !== $existing->next_follow_up ) ) $errors[] = 'Follow-up must be in the future.';
        if ( $status === 'cancelled' && ! $reason && ( ! $existing || $old_status !== 'cancelled' ) ) $errors[] = 'A cancellation reason is required.';
        if ( $existing && in_array( $old_status, [ 'completed', 'cancelled', 'no_show' ], true ) && ! current_user_can( 'bos_view_all_inspections' ) ) {
            $same_details = $assigned_only && $status === $existing->status && $access === $existing->access_status
                && $outcome === $existing->outcome && $feedback === $existing->feedback && $next_action === $existing->next_action
                && $notes === $existing->notes && $reason === $existing->cancellation_reason;
            $follow_up_only = $same_details && ( ( $follow_up_done && $follow_up === $existing->next_follow_up )
                || ( ! $follow_up_done && $follow_up && $follow_up !== $existing->next_follow_up ) );
            if ( ! $follow_up_only ) $errors[] = 'Closed inspection details can only be corrected by a manager; assigned staff may update or complete follow-up.';
        }
        if ( $existing && ! self::transition_allowed( $old_status, $status ) && ! current_user_can( 'bos_view_all_inspections' ) ) $errors[] = 'That status change is not allowed.';
        if ( $errors ) $this->redirect( $lead_id, 'error:' . implode( ' ', $errors ), $assigned_only );
        if ( in_array( $next_action, [ 'none', 'close_lead' ], true ) ) $follow_up = '';

        global $wpdb;
        if ( ! self::transactional_storage_available() ) $this->redirect( $lead_id, 'error:Booking conflict protection requires InnoDB for the WordPress users, posts, and postmeta tables.', $assigned_only );
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) $this->redirect( $lead_id, 'error:Could not start a safe booking transaction. Please retry.', $assigned_only );
        if ( $id ) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id ) );
        // Lock the shared staff and property rows so concurrent bookings serialize before conflict checks.
        $user_locks = array_values( array_unique( array_filter( [ $agent_id, $staff_id ] ) ) );
        sort( $user_locks, SORT_NUMERIC );
        foreach ( $user_locks as $uid ) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d FOR UPDATE", $uid ) );
        if ( $property_id ) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $property_id ) );
        $conflict = in_array( $status, [ 'requested', 'scheduled', 'confirmed' ], true )
            ? self::find_conflict( $id, $property_id, $agent_id, $staff_id, $start_utc, $end_utc ) : 0;
        if ( $conflict ) {
            $wpdb->query( 'ROLLBACK' );
            $this->redirect( $lead_id, 'error:This time overlaps inspection #' . $conflict . ' for the same staff member or property.', $assigned_only );
        }

        if ( ! $id ) {
            $id = wp_insert_post( [ 'post_type' => self::CPT, 'post_status' => 'publish', 'post_title' => 'Inspection for lead ' . $lead_id, 'post_author' => get_current_user_id() ], true );
            if ( is_wp_error( $id ) ) { $wpdb->query( 'ROLLBACK' ); $this->redirect( $lead_id, 'error:Could not create inspection.' ); }
            update_post_meta( $id, 'skelstem_ins_lead_id', $lead_id );
            update_post_meta( $id, 'skelstem_ins_created_by', get_current_user_id() );
        }
        $old_snapshot = $existing ? [ 'status' => $old_status, 'start_utc' => $old_start, 'duration' => $existing->duration, 'property_id' => $existing->property_id, 'agent_id' => $existing->agent_id, 'staff_id' => $existing->staff_id,
            'access_status' => $existing->access_status, 'outcome' => $existing->outcome, 'feedback' => $existing->feedback, 'notes' => $existing->notes,
            'next_action' => $existing->next_action, 'next_follow_up' => $existing->next_follow_up, 'cancellation_reason' => $existing->cancellation_reason, 'follow_up_done' => $existing->follow_up_done ] : [];
        $new_snapshot = [ 'id' => (int) $id, 'status' => $status, 'start_utc' => $start_utc, 'duration' => $duration, 'property_id' => $property_id, 'agent_id' => $agent_id, 'staff_id' => $staff_id,
            'access_status' => $access, 'outcome' => $outcome, 'feedback' => $feedback, 'notes' => $notes,
            'next_action' => $next_action, 'next_follow_up' => $follow_up, 'cancellation_reason' => $reason, 'follow_up_done' => $follow_up_done ];
        update_post_meta( $id, 'skelstem_ins_property_id', $property_id );
        update_post_meta( $id, 'skelstem_ins_agent_id', $agent_id );
        update_post_meta( $id, 'skelstem_ins_staff_id', $staff_id );
        update_post_meta( $id, 'skelstem_ins_start_utc', $start_utc );
        update_post_meta( $id, 'skelstem_ins_end_utc', $end_utc );
        update_post_meta( $id, 'skelstem_ins_at', $start->format( 'Y-m-d H:i:s' ) ); // compatibility for earlier dashboard links
        update_post_meta( $id, 'skelstem_ins_duration', $duration );
        update_post_meta( $id, 'skelstem_ins_timezone', wp_timezone_string() );
        update_post_meta( $id, 'skelstem_ins_status', $status );
        update_post_meta( $id, 'skelstem_ins_access_status', $access );
        update_post_meta( $id, 'skelstem_ins_outcome', $outcome );
        update_post_meta( $id, 'skelstem_ins_feedback', $feedback );
        update_post_meta( $id, 'skelstem_ins_next_action', $next_action );
        update_post_meta( $id, 'skelstem_ins_next_follow_up', $follow_up );
        update_post_meta( $id, 'skelstem_ins_follow_up_done', $follow_up_done ? 1 : 0 );
        update_post_meta( $id, 'skelstem_ins_notes', $notes );
        update_post_meta( $id, 'skelstem_ins_cancellation_reason', $reason );
        if ( $existing && ( $time_changed || $property_changed || $status !== $old_status ) ) self::revoke_prospect_action( $id );
        if ( $existing && ( $time_changed || $property_changed || $status !== 'scheduled' ) ) delete_post_meta( $id, 'skelstem_ins_prospect_reschedule_request' );
        if ( ! self::log_event( $id, $lead_id, $existing ? 'updated' : 'created', $old_snapshot, $new_snapshot ) ) {
            $wpdb->query( 'ROLLBACK' );
            $this->redirect( $lead_id, 'error:Could not record inspection history; no changes were saved.', $assigned_only );
        }
        if ( false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            $this->redirect( $lead_id, 'error:Could not commit the inspection booking. Please retry.', $assigned_only );
        }

        // Advance only early pipeline stages; never move a lead backwards or close it from an inspection.
        $lead_stage = get_post_meta( $lead_id, 'skelstem_lead_status', true );
        if ( ! $assigned_only && in_array( $lead_stage, [ 'new', 'contacted', 'qualified' ], true ) && in_array( $status, [ 'scheduled', 'confirmed' ], true ) ) {
            Leads_Service::change_status( $lead_id, 'inspection_scheduled' );
        }
        if ( ! $assigned_only && $status === 'completed' && $next_action === 'negotiate' && ! in_array( $lead_stage, [ 'won', 'lost' ], true ) ) {
            Leads_Service::change_status( $lead_id, 'negotiation' );
        }
        if ( $close_lead_now ) {
            Leads_Service::change_status( $lead_id, 'lost', $lost_reason );
            if ( get_post_meta( $lead_id, 'skelstem_lead_next_follow_up', true ) ) Leads_Service::complete_follow_up( $lead_id );
        }
        if ( $next_action === 'none' && $existing && get_post_meta( $lead_id, 'skelstem_lead_next_follow_up', true ) === $existing->next_follow_up ) Leads_Service::complete_follow_up( $lead_id );
        if ( $follow_up && $next_action !== 'close_lead' ) Leads_Meta::update( $lead_id, [ 'skelstem_lead_next_follow_up' => $follow_up, 'skelstem_lead_next_action' => self::next_actions()[ $next_action ] ?? '' ] );
        if ( $follow_up_done && $existing ) {
            $lead_due = get_post_meta( $lead_id, 'skelstem_lead_next_follow_up', true );
            if ( $lead_due === $existing->next_follow_up ) Leads_Meta::update( $lead_id, [ 'skelstem_lead_next_follow_up' => '', 'skelstem_lead_next_action' => '' ] );
        }
        $significant = ! $existing || $old_snapshot['status'] !== $status || $old_snapshot['start_utc'] !== $start_utc
            || $old_snapshot['property_id'] !== $property_id || $old_snapshot['agent_id'] !== $agent_id || $old_snapshot['staff_id'] !== $staff_id
            || $old_snapshot['access_status'] !== $access || $old_snapshot['outcome'] !== $outcome || $old_snapshot['next_action'] !== $next_action
            || $old_snapshot['follow_up_done'] !== $follow_up_done || $old_snapshot['cancellation_reason'] !== $reason;
        if ( $significant ) Activities::log( $lead_id, 'system', self::event_summary( $old_snapshot, $new_snapshot, $status ) );
        if ( ! $existing || $old_start !== $start_utc ) {
            foreach ( [ 48, 24, 12, 2, 1 ] as $hours ) {
                delete_post_meta( $id, 'skelstem_ins_reminder_' . $hours );
            }
        }
        $this->schedule_reminders( $id, $status, $start->getTimestamp() );
        if ( ! $existing || $old_snapshot['status'] !== $status || $old_snapshot['start_utc'] !== $start_utc
            || $old_snapshot['property_id'] !== $property_id || $old_snapshot['agent_id'] !== $agent_id || $old_snapshot['staff_id'] !== $staff_id || $old_snapshot['access_status'] !== $access ) {
            do_action( 'skelstem_inspection_changed', $id, $lead_id, $old_status, $old_start, $existing ? $existing->property_id : 0 );
        }
        $this->redirect( $lead_id, 'ok:Inspection saved', $assigned_only );
    }

    public function handle_follow_up_done() {
        $id = absint( $_POST['inspection_id'] ?? 0 );
        check_admin_referer( 'bos_inspection_follow_up_done_' . $id );
        if ( ! current_user_can( 'bos_manage_inspections' ) || ! self::visible_to_current_user( $id, get_current_user_id() ) ) {
            wp_die( esc_html__( 'You cannot update this inspection follow-up.', 'skelstem' ), '', [ 'response' => 403 ] );
        }
        $row = self::data( $id );
        if ( ! $row || get_post_meta( $id, 'skelstem_ins_deleted_at', true ) || ! $row->next_follow_up ) {
            wp_die( esc_html__( 'This inspection has no active follow-up to complete.', 'skelstem' ), '', [ 'response' => 404 ] );
        }
        if ( $row->follow_up_done ) $this->redirect_to_schedule( $id, __( 'This follow-up was already completed.', 'skelstem' ) );
        if ( $row->next_follow_up > current_time( 'mysql' ) ) {
            wp_die( esc_html__( 'This follow-up is not due yet.', 'skelstem' ), '', [ 'response' => 409 ] );
        }

        $before = get_object_vars( $row );
        $after = array_merge( $before, [ 'follow_up_done' => true ] );
        update_post_meta( $id, 'skelstem_ins_follow_up_done', 1 );
        if ( ! self::log_event( $id, $row->lead_id, 'follow_up_completed', $before, $after ) ) {
            update_post_meta( $id, 'skelstem_ins_follow_up_done', 0 );
            wp_die( esc_html__( 'Could not record this change. The follow-up was not completed.', 'skelstem' ), '', [ 'response' => 500 ] );
        }
        $lead_due = get_post_meta( $row->lead_id, 'skelstem_lead_next_follow_up', true );
        if ( $lead_due === $row->next_follow_up ) {
            Leads_Meta::update( $row->lead_id, [ 'skelstem_lead_next_follow_up' => '', 'skelstem_lead_next_action' => '' ] );
        }
        Activities::log( $row->lead_id, 'system', 'Inspection follow-up completed (#' . (int) $id . ').' );
        $this->redirect_to_schedule( $id, __( 'Follow-up marked done and added to inspection history.', 'skelstem' ) );
    }

    private function redirect_to_schedule( $id, $message ) {
        $url = wp_get_referer();
        if ( ! $url || strpos( $url, admin_url() ) !== 0 ) $url = self::admin_url( $id );
        wp_safe_redirect( add_query_arg( 'bosmsg', rawurlencode( 'ok:' . $message ), $url ) );
        exit;
    }

    public function handle_delete() {
        $id = absint( $_POST['inspection_id'] ?? 0 );
        check_admin_referer( 'bos_inspection_delete_' . $id );
        if ( ! current_user_can( 'bos_delete_inspections' ) ) {
            wp_die( esc_html__( 'You are not allowed to delete inspections.', 'skelstem' ), '', [ 'response' => 403 ] );
        }
        if ( ! self::visible_to_current_user( $id ) ) {
            wp_die( esc_html__( 'Inspection not found or not assigned to you.', 'skelstem' ), '', [ 'response' => 404 ] );
        }
        $row = self::data( $id );
        $lead_id = $row ? $row->lead_id : 0;
        if ( ! $row || get_post_meta( $id, 'skelstem_ins_deleted_at', true ) ) {
            wp_safe_redirect( add_query_arg( [ 'view' => 'trash', 'bosmsg' => rawurlencode( 'Inspection is already in Recently deleted.' ) ], self::admin_url() ) );
            exit;
        }
        $snapshot = get_object_vars( $row );
        if ( ! self::log_event( $id, $lead_id, 'deleted', $snapshot, array_merge( $snapshot, [ 'deleted' => true ] ) ) ) {
            wp_die( esc_html__( 'Could not record this change. The inspection was not deleted.', 'skelstem' ), '', [ 'response' => 500 ] );
        }
        update_post_meta( $id, 'skelstem_ins_deleted_at', current_time( 'mysql' ) );
        update_post_meta( $id, 'skelstem_ins_deleted_by', get_current_user_id() );
        foreach ( [ 48, 24, 12, 2, 1 ] as $hours ) {
            wp_clear_scheduled_hook( 'bos_inspection_reminder', [ (int) $id, $hours ] );
        }
        wp_safe_redirect( add_query_arg( [ 'view' => 'trash', 'bosmsg' => rawurlencode( 'Inspection moved to Recently deleted. You can restore it later.' ) ], self::admin_url() ) );
        exit;
    }

    public function handle_restore() {
        $id = absint( $_POST['inspection_id'] ?? 0 );
        check_admin_referer( 'bos_inspection_restore_' . $id );
        if ( ! current_user_can( 'bos_delete_inspections' ) ) {
            wp_die( esc_html__( 'You are not allowed to restore inspections.', 'skelstem' ), '', [ 'response' => 403 ] );
        }
        if ( ! self::visible_to_user( $id, get_current_user_id(), true ) ) {
            wp_die( esc_html__( 'Inspection not found or not assigned to you.', 'skelstem' ), '', [ 'response' => 404 ] );
        }
        $row = self::data( $id );
        if ( ! $row || ! get_post_meta( $id, 'skelstem_ins_deleted_at', true ) ) {
            wp_safe_redirect( self::admin_url() );
            exit;
        }
        $snapshot = get_object_vars( $row );
        if ( ! self::log_event( $id, $row->lead_id, 'restored', array_merge( $snapshot, [ 'deleted' => true ] ), array_merge( $snapshot, [ 'deleted' => false ] ) ) ) {
            wp_die( esc_html__( 'Could not record this change. The inspection was not restored.', 'skelstem' ), '', [ 'response' => 500 ] );
        }
        delete_post_meta( $id, 'skelstem_ins_deleted_at' );
        delete_post_meta( $id, 'skelstem_ins_deleted_by' );
        if ( $row->start_utc && in_array( $row->status, [ 'scheduled', 'confirmed' ], true ) ) {
            $start_ts = ( new \DateTimeImmutable( $row->start_utc, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
            $this->schedule_reminders( $id, $row->status, $start_ts );
        }
        wp_safe_redirect( add_query_arg( 'bosmsg', rawurlencode( 'Inspection restored.' ), self::admin_url() ) );
        exit;
    }

    private static function transition_allowed( $old, $new ) {
        if ( $old === $new ) return true;
        $allowed = [ 'requested' => [ 'scheduled', 'cancelled' ], 'scheduled' => [ 'confirmed', 'cancelled', 'no_show', 'completed' ],
            'confirmed' => [ 'scheduled', 'cancelled', 'no_show', 'completed' ] ];
        return in_array( $new, $allowed[ $old ] ?? [], true );
    }

    /** Upgrade original CPT/meta appointments without deleting or replacing their records. */
    private static function migrate_legacy_records() {
        if ( get_option( 'bos_inspection_migration_v1' ) ) return;
        $posts = get_posts( [ 'post_type' => self::CPT, 'post_status' => 'any', 'posts_per_page' => -1,
            'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => true ] );
        foreach ( $posts as $post ) {
            $id = (int) $post->ID;
            $legacy = get_post_meta( $id, 'skelstem_ins_at', true );
            $start = get_post_meta( $id, 'skelstem_ins_start_utc', true );
            if ( ! $start && $legacy ) {
                $local = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $legacy, wp_timezone() );
                if ( $local ) {
                    $utc = $local->setTimezone( new \DateTimeZone( 'UTC' ) );
                    $start = $utc->format( 'Y-m-d H:i:s' );
                    $duration = (int) get_post_meta( $id, 'skelstem_ins_duration', true ) ?: 60;
                    update_post_meta( $id, 'skelstem_ins_start_utc', $start );
                    update_post_meta( $id, 'skelstem_ins_end_utc', $utc->modify( '+' . $duration . ' minutes' )->format( 'Y-m-d H:i:s' ) );
                    update_post_meta( $id, 'skelstem_ins_duration', $duration );
                    update_post_meta( $id, 'skelstem_ins_timezone', wp_timezone_string() );
                }
            }
            $lead_id = (int) get_post_meta( $id, 'skelstem_ins_lead_id', true );
            if ( ! get_post_meta( $id, 'skelstem_ins_property_id', true ) && $lead_id ) update_post_meta( $id, 'skelstem_ins_property_id', (int) get_post_meta( $lead_id, 'skelstem_lead_property_id', true ) );
            if ( ! get_post_meta( $id, 'skelstem_ins_agent_id', true ) && $lead_id ) update_post_meta( $id, 'skelstem_ins_agent_id', (int) get_post_meta( $lead_id, 'skelstem_lead_owner', true ) );
            if ( get_post_meta( $id, 'skelstem_ins_status', true ) === 'rescheduled' ) update_post_meta( $id, 'skelstem_ins_status', 'scheduled' );
            $row = self::data( $id );
            if ( $row && $row->start_utc && in_array( $row->status, [ 'scheduled', 'confirmed' ], true ) ) {
                ( new self() )->schedule_reminders( $id, $row->status, ( new \DateTimeImmutable( $row->start_utc, new \DateTimeZone( 'UTC' ) ) )->getTimestamp() );
            }
        }
        update_option( 'bos_inspection_migration_v1', current_time( 'mysql' ), false );
    }

    private static function find_conflict( $exclude_id, $property, $agent, $staff, $start, $end ) {
        global $wpdb;
        if ( ! $start || ! $end ) return 0;
        $resources = [];
        if ( $property && ! apply_filters( 'bos_inspection_allow_property_overlap', false, $property ) ) $resources[] = $wpdb->prepare( "(m_property.meta_value = %s)", (string) $property );
        foreach ( array_unique( array_filter( [ $agent, $staff ] ) ) as $uid ) {
            $resources[] = $wpdb->prepare( "(m_agent.meta_value = %s OR m_staff.meta_value = %s)", (string) $uid, (string) $uid );
        }
        if ( ! $resources ) return 0;
        $sql = "SELECT p.ID FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} m_status ON m_status.post_id=p.ID AND m_status.meta_key='skelstem_ins_status'
            INNER JOIN {$wpdb->postmeta} m_start ON m_start.post_id=p.ID AND m_start.meta_key='skelstem_ins_start_utc'
            INNER JOIN {$wpdb->postmeta} m_end ON m_end.post_id=p.ID AND m_end.meta_key='skelstem_ins_end_utc'
            LEFT JOIN {$wpdb->postmeta} m_deleted ON m_deleted.post_id=p.ID AND m_deleted.meta_key='skelstem_ins_deleted_at'
            LEFT JOIN {$wpdb->postmeta} m_property ON m_property.post_id=p.ID AND m_property.meta_key='skelstem_ins_property_id'
            LEFT JOIN {$wpdb->postmeta} m_agent ON m_agent.post_id=p.ID AND m_agent.meta_key='skelstem_ins_agent_id'
            LEFT JOIN {$wpdb->postmeta} m_staff ON m_staff.post_id=p.ID AND m_staff.meta_key='skelstem_ins_staff_id'
            WHERE p.post_type=%s AND p.post_status='publish' AND p.ID<>%d AND m_deleted.meta_id IS NULL
            AND m_status.meta_value IN ('requested','scheduled','confirmed','rescheduled')
            AND m_start.meta_value < %s AND m_end.meta_value > %s AND (" . implode( ' OR ', $resources ) . ') ORDER BY p.ID ASC LIMIT 1';
        return (int) $wpdb->get_var( $wpdb->prepare( $sql, self::CPT, (int) $exclude_id, $end, $start ) );
    }

    private static function transactional_storage_available() {
        global $wpdb;
        foreach ( [ $wpdb->users, $wpdb->posts, $wpdb->postmeta ] as $table ) {
            $engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
            if ( strtoupper( (string) $engine ) !== 'INNODB' ) return false;
        }
        return true;
    }

    private static function log_event( $id, $lead_id, $event, $before, $after, $actor_id = null ) {
        $actor_id = null === $actor_id ? get_current_user_id() : absint( $actor_id );
        $event_id = wp_insert_post( [ 'post_type' => self::EVENT_CPT, 'post_status' => 'publish', 'post_title' => 'Inspection ' . $event, 'post_author' => $actor_id ], true );
        if ( is_wp_error( $event_id ) || ! $event_id ) return false;
        update_post_meta( $event_id, 'skelstem_ins_event_inspection_id', (int) $id );
        update_post_meta( $event_id, 'skelstem_ins_event_lead_id', (int) $lead_id );
        update_post_meta( $event_id, 'skelstem_ins_event_action', sanitize_key( $event ) );
        update_post_meta( $event_id, 'skelstem_ins_event_before', wp_json_encode( $before ) );
        update_post_meta( $event_id, 'skelstem_ins_event_after', wp_json_encode( $after ) );
        update_post_meta( $event_id, 'skelstem_ins_event_actor', $actor_id );
        return true;
    }

    private static function event_summary( $before, $after, $status ) {
        if ( isset( $before['start_utc'] ) && $before['start_utc'] !== $after['start_utc'] ) return 'Inspection rescheduled from ' . $before['start_utc'] . ' UTC to ' . $after['start_utc'] . ' UTC; status ' . $status . '.';
        if ( isset( $before['status'] ) && $before['status'] !== $after['status'] ) return 'Inspection status changed from ' . $before['status'] . ' to ' . $after['status'] . '.';
        return 'Inspection ' . ( isset( $before['status'] ) ? 'details updated' : 'scheduled' ) . ' (#' . (int) ( $after['id'] ?? 0 ) . ').';
    }

    private function redirect( $lead_id, $message, $assigned = false ) {
        $url = $assigned ? admin_url( 'admin.php?page=bos-inspections' ) : Lead_View_Page::url( $lead_id );
        wp_safe_redirect( add_query_arg( 'bosmsg', rawurlencode( $message ), $url ) );
        exit;
    }

    public function notify( $id, $lead_id, $old_status, $old_start = '', $old_property_id = 0, $actor_id = null ) {
        $row = self::data( $id );
        if ( ! $row ) return;
        $actor_id = null === $actor_id ? get_current_user_id() : absint( $actor_id );
        $recipients = array_values( array_unique( array_filter( [ $row->agent_id, $row->staff_id ] ) ) );
        $message = 'Inspection ' . ( $old_status ? 'updated' : 'scheduled' ) . ': ' . get_the_title( $lead_id ) . ' — ' . get_the_title( $row->property_id ) . ' — ' . ( self::statuses()[ $row->status ] ?? $row->status );
        Notifications::push( $recipients, 'inspection.changed', $message, $id, 'inspection' );
        foreach ( $recipients as $uid ) {
            if ( $uid === $actor_id ) continue;
            $user = get_userdata( $uid );
            if ( $user && $user->user_email && User_Preferences::enabled( $uid, 'inspection_update_emails' ) ) Emails::send( $user->user_email, $message, '<p>' . esc_html( $message ) . '</p><p>' . esc_html( self::display_time( $row ) ) . '</p>' . self::property_notice_details( $row->property_id ) . '<p>' . esc_html( self::DISCLOSURE ) . '</p>' );
        }
        $email = sanitize_email( get_post_meta( $lead_id, 'skelstem_lead_email', true ) );
        if ( ! $email ) {
            self::revoke_prospect_action( $id );
            return;
        }
        if ( $row->status === 'confirmed' && $old_status !== 'confirmed' ) {
            self::revoke_prospect_action( $id );
            self::send_prospect_notice( $id, $email, 'confirmed', 'Property inspection confirmed', '<p>Your property viewing is confirmed for ' . esc_html( self::display_time( $row ) ) . '.</p>' . self::property_notice_details( $row->property_id ) . self::agent_contact_details( $row ) );
        } elseif ( $row->status === 'cancelled' && $old_status !== 'cancelled' ) {
            self::revoke_prospect_action( $id );
            self::send_prospect_notice( $id, $email, 'cancelled', 'Property inspection cancelled', '<p>Your property viewing has been cancelled.</p><p>' . esc_html( self::display_time( $row ) ) . '</p><p>' . esc_html( $row->cancellation_reason ) . '</p>' . self::property_notice_details( $row->property_id ) . self::agent_contact_details( $row ) );
        } elseif ( $row->status === 'scheduled' && ( $old_status !== 'scheduled' || $old_start !== $row->start_utc || (int) $old_property_id !== (int) $row->property_id ) ) {
            $token = self::issue_prospect_action( $id, $row );
            if ( $token ) {
                $event = in_array( $old_status, [ 'scheduled', 'confirmed' ], true ) ? 'rescheduled' : 'scheduled';
                $subject = $event === 'rescheduled' ? 'Property inspection rescheduled' : 'Proposed property inspection time';
                $intro = $event === 'rescheduled'
                    ? '<p>Your property viewing has been updated to ' . esc_html( self::display_time( $row ) ) . '.</p>'
                    : '<p>A property viewing has been proposed for ' . esc_html( self::display_time( $row ) ) . '.</p>';
                $intro .= '<p>Please confirm this appointment or request a different time using the secure link below. Your request will be reviewed by the agency team.</p>';
                $body = $intro . self::property_notice_details( $row->property_id ) . self::agent_contact_details( $row )
                    . Emails::button( self::prospect_response_url( $token ), 'Review appointment' );
                self::send_prospect_notice( $id, $email, $event, $subject, $body );
            }
        }
    }

    /** Handle the bearer-link page sent to a prospect. GET requests never change appointment data. */
    public function handle_prospect_response() {
        $raw_token = 'POST' === strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' )
            ? ( $_POST['token'] ?? '' ) : ( $_GET['token'] ?? '' );
        $raw_token = is_string( $raw_token ) ? sanitize_text_field( wp_unslash( $raw_token ) ) : '';
        $id = self::inspection_for_prospect_token( $raw_token );
        if ( ! $id ) self::render_prospect_response_page( null, '', 'invalid' );

        $row = self::data( $id );
        if ( 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
            self::render_prospect_response_page( $row, $raw_token );
        }

        $intent = isset( $_POST['response'] ) && is_string( $_POST['response'] )
            ? sanitize_key( wp_unslash( $_POST['response'] ) ) : '';
        if ( ! in_array( $intent, [ 'confirm', 'reschedule' ], true ) ) {
            self::render_prospect_response_page( $row, $raw_token, 'form', __( 'Choose one of the appointment options below.', 'skelstem' ) );
        }

        $requested_utc = '';
        $note = '';
        if ( 'reschedule' === $intent ) {
            $raw_datetime = isset( $_POST['requested_at'] ) && is_string( $_POST['requested_at'] )
                ? sanitize_text_field( wp_unslash( $_POST['requested_at'] ) ) : '';
            $requested = $raw_datetime ? \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $raw_datetime, wp_timezone() ) : false;
            if ( ! $requested || $requested->format( 'Y-m-d\TH:i' ) !== $raw_datetime || $requested->getTimestamp() <= time() ) {
                self::render_prospect_response_page( $row, $raw_token, 'form', __( 'Choose a valid future date and time for your request.', 'skelstem' ) );
            }
            if ( $requested->getTimestamp() > time() + YEAR_IN_SECONDS ) {
                self::render_prospect_response_page( $row, $raw_token, 'form', __( 'Please request a time within the next year.', 'skelstem' ) );
            }
            $requested_utc = $requested->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
            $note = isset( $_POST['note'] ) && is_string( $_POST['note'] )
                ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
            $note_length = function_exists( 'mb_strlen' ) ? mb_strlen( $note ) : strlen( $note );
            if ( $note_length > 500 ) {
                self::render_prospect_response_page( $row, $raw_token, 'form', __( 'Please keep your note to 500 characters or fewer.', 'skelstem' ) );
            }
        }

        $saved = self::save_prospect_response( $id, $raw_token, $intent, $requested_utc, $note );
        if ( empty( $saved['ok'] ) ) self::render_prospect_response_page( null, '', 'invalid' );

        $row = $saved['row'];
        if ( 'confirm' === $intent ) {
            Activities::log( $row->lead_id, 'system', 'Prospect confirmed the inspection appointment for ' . self::display_time( $row ) . '.', '', 0 );
            do_action( 'skelstem_inspection_changed', $id, $row->lead_id, 'scheduled', $row->start_utc, $row->property_id, 0 );
            self::render_prospect_response_page( $row, '', 'confirmed' );
        }

        $request = get_post_meta( $id, 'skelstem_ins_prospect_reschedule_request', true );
        Activities::log( $row->lead_id, 'system', 'Prospect requested a different inspection time: ' . self::prospect_request_display_time( $requested_utc ) . '.', '', 0 );
        self::notify_staff_reschedule_request( $row, is_array( $request ) ? $request : [] );
        $email = sanitize_email( get_post_meta( $row->lead_id, 'skelstem_lead_email', true ) );
        if ( $email ) {
            self::send_prospect_notice( $id, $email, 'reschedule_requested', 'We received your appointment request', '<p>We have sent your requested time to the agency team. Your current appointment remains in place until they review it.</p><p>Requested time: ' . esc_html( self::prospect_request_display_time( $requested_utc ) ) . '</p>' . self::property_notice_details( $row->property_id ) . self::agent_contact_details( $row ) );
        }
        self::render_prospect_response_page( $row, '', 'reschedule_requested' );
    }

    private static function issue_prospect_action( $id, $row ) {
        if ( ! $row || 'scheduled' !== $row->status || ! $row->start_utc || $row->start_utc <= gmdate( 'Y-m-d H:i:s' ) ) {
            self::revoke_prospect_action( $id );
            return '';
        }
        $lead_email = sanitize_email( get_post_meta( $row->lead_id, 'skelstem_lead_email', true ) );
        if ( ! $lead_email ) {
            self::revoke_prospect_action( $id );
            return '';
        }
        try {
            $token = bin2hex( random_bytes( 32 ) );
        } catch ( \Throwable $exception ) {
            self::revoke_prospect_action( $id );
            return '';
        }
        $expires = min( time() + ( 90 * DAY_IN_SECONDS ), strtotime( $row->start_utc . ' UTC' ) );
        if ( $expires <= time() ) $expires = time() + DAY_IN_SECONDS;
        update_post_meta( $id, 'skelstem_ins_prospect_token_hash', hash( 'sha256', $token ) );
        update_post_meta( $id, 'skelstem_ins_prospect_token_expires', (int) $expires );
        return $token;
    }

    private static function revoke_prospect_action( $id ) {
        delete_post_meta( $id, 'skelstem_ins_prospect_token_hash' );
        delete_post_meta( $id, 'skelstem_ins_prospect_token_expires' );
    }

    private static function prospect_response_url( $token ) {
        return add_query_arg( [ 'action' => 'bos_inspection_prospect_response', 'token' => rawurlencode( $token ) ], admin_url( 'admin-post.php' ) );
    }

    private static function inspection_for_prospect_token( $token ) {
        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) return 0;
        $hash = hash( 'sha256', $token );
        $ids = get_posts( [
            'post_type' => self::CPT,
            'post_status' => 'publish',
            'posts_per_page' => 2,
            'fields' => 'ids',
            'meta_query' => [ [ 'key' => 'skelstem_ins_prospect_token_hash', 'value' => $hash ] ],
            'suppress_filters' => true,
        ] );
        foreach ( $ids as $id ) {
            $stored = (string) get_post_meta( $id, 'skelstem_ins_prospect_token_hash', true );
            $expires = (int) get_post_meta( $id, 'skelstem_ins_prospect_token_expires', true );
            $row = self::data( $id );
            if ( $row && hash_equals( $stored, $hash ) && $expires > time() && 'scheduled' === $row->status
                && $row->start_utc > gmdate( 'Y-m-d H:i:s' ) && ! get_post_meta( $id, 'skelstem_ins_deleted_at', true ) ) return (int) $id;
        }
        return 0;
    }

    /** Consume a prospect token and persist the response while holding the inspection row lock. */
    private static function save_prospect_response( $id, $token, $intent, $requested_utc, $note ) {
        global $wpdb;
        if ( ! self::transactional_storage_available() || false === $wpdb->query( 'START TRANSACTION' ) ) return [ 'ok' => false ];
        $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id ) );
        wp_cache_delete( $id, 'post_meta' );
        $row = self::data( $id );
        $hash = hash( 'sha256', $token );
        $stored = (string) get_post_meta( $id, 'skelstem_ins_prospect_token_hash', true );
        $expires = (int) get_post_meta( $id, 'skelstem_ins_prospect_token_expires', true );
        if ( ! $row || ! hash_equals( $stored, $hash ) || $expires <= time() || 'scheduled' !== $row->status
            || ! $row->start_utc || $row->start_utc <= gmdate( 'Y-m-d H:i:s' ) || get_post_meta( $id, 'skelstem_ins_deleted_at', true ) ) {
            $wpdb->query( 'ROLLBACK' );
            wp_cache_delete( $id, 'post_meta' );
            return [ 'ok' => false ];
        }
        $deleted = $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
            $id, 'skelstem_ins_prospect_token_hash', $hash
        ) );
        if ( false === $deleted || 0 === $deleted ) {
            $wpdb->query( 'ROLLBACK' );
            wp_cache_delete( $id, 'post_meta' );
            return [ 'ok' => false ];
        }
        $wpdb->delete( $wpdb->postmeta, [ 'post_id' => $id, 'meta_key' => 'skelstem_ins_prospect_token_expires' ], [ '%d', '%s' ] );
        if ( 'confirm' === $intent ) {
            update_post_meta( $id, 'skelstem_ins_status', 'confirmed' );
            $after = [ 'status' => 'confirmed', 'start_utc' => $row->start_utc, 'property_id' => $row->property_id ];
            $event = 'prospect_confirmed';
        } else {
            $request = [ 'requested_start_utc' => $requested_utc, 'note' => $note, 'requested_at' => current_time( 'mysql' ) ];
            update_post_meta( $id, 'skelstem_ins_prospect_reschedule_request', $request );
            $after = [ 'status' => $row->status, 'start_utc' => $row->start_utc, 'property_id' => $row->property_id,
                'requested_start_utc' => $requested_utc, 'note' => $note ];
            $event = 'prospect_reschedule_requested';
        }
        $before = [ 'status' => $row->status, 'start_utc' => $row->start_utc, 'property_id' => $row->property_id ];
        if ( ! self::log_event( $id, $row->lead_id, $event, $before, $after, 0 ) || false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            wp_cache_delete( $id, 'post_meta' );
            return [ 'ok' => false ];
        }
        wp_cache_delete( $id, 'post_meta' );
        return [ 'ok' => true, 'row' => self::data( $id ) ];
    }

    private static function notify_staff_reschedule_request( $row, $request ) {
        $recipients = array_values( array_unique( array_filter( [ (int) $row->agent_id, (int) $row->staff_id ] ) ) );
        $property = get_post( $row->property_id );
        $property_name = $property ? $property->post_title : __( 'Property inspection', 'skelstem' );
        $message = sprintf( __( 'Prospect requested a different inspection time: %1$s — %2$s', 'skelstem' ), $property_name, self::prospect_request_display_time( $request['requested_start_utc'] ?? '' ) );
        Notifications::push( $recipients, 'inspection.reschedule_requested', $message, $row->ID, 'inspection' );
        $body = '<p>' . esc_html( $message ) . '</p><p>Current appointment: ' . esc_html( self::display_time( $row ) ) . '</p>';
        if ( ! empty( $request['note'] ) ) $body .= '<p><strong>Prospect note:</strong><br>' . nl2br( esc_html( $request['note'] ) ) . '</p>';
        $body .= self::property_notice_details( $row->property_id ) . Emails::button( self::admin_url( $row->ID ), 'Review inspection' );
        foreach ( $recipients as $uid ) {
            $user = get_userdata( $uid );
            if ( $user && $user->user_email && User_Preferences::enabled( $uid, 'inspection_update_emails' ) ) {
                Emails::send( $user->user_email, 'Prospect requested a different inspection time', $body );
            }
        }
    }

    private static function prospect_request_display_time( $utc ) {
        if ( ! $utc ) return __( 'Time not available', 'skelstem' );
        try {
            return ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'D, M j, Y · g:i A' );
        } catch ( \Exception $exception ) {
            return __( 'Time not available', 'skelstem' );
        }
    }

    private static function render_prospect_response_page( $row, $token = '', $state = 'form', $error = '' ) {
        nocache_headers();
        header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
        header( 'Referrer-Policy: no-referrer' );
        header( 'X-Content-Type-Options: nosniff' );
        header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" );
        if ( 'invalid' === $state ) status_header( 404 );
        $site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        $property = $row ? get_post( $row->property_id ) : null;
        $property_name = $property ? $property->post_title : __( 'Property inspection', 'skelstem' );
        $endpoint = admin_url( 'admin-post.php' );
        $min_time = current_time( 'Y-m-d\TH:i' );
        $form_token = $token ? '<input type="hidden" name="token" value="' . esc_attr( $token ) . '">' : '';
        echo '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ?: 'en' ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html__( 'Property inspection', 'skelstem' ) . ' · ' . esc_html( $site_name ) . '</title>';
        echo '<style>*,*:before,*:after{box-sizing:border-box}body{margin:0;background:#f3f6f6;color:#1d3136;font:16px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}.shell{min-height:100vh;display:grid;place-items:center;padding:28px 16px}.card{width:min(100%,620px);overflow:hidden;background:#fff;border:1px solid #dfe8e7;border-radius:20px;box-shadow:0 20px 60px rgba(24,55,61,.09)}.brand{padding:22px 30px;background:#15343b;color:#fff;font-size:14px;font-weight:700;letter-spacing:.04em}.content{padding:30px}.eyebrow{margin:0 0 8px;color:#568183;font-size:12px;font-weight:700;letter-spacing:.12em;text-transform:uppercase}h1{margin:0 0 12px;font-size:clamp(25px,5vw,34px);line-height:1.2;letter-spacing:-.03em}.intro{margin:0 0 22px;color:#5a6e72}.facts{margin:0 0 24px;padding:18px 20px;border:1px solid #e3eceb;border-radius:13px;background:#f8fbfa}.facts strong{display:block;color:#1d3136;font-size:18px}.facts span{display:block;margin-top:4px;color:#61767a;font-size:14px}.actions{display:grid;gap:14px}.action{padding:18px;border:1px solid #e2e9e8;border-radius:13px}.action h2{margin:0 0 5px;font-size:17px}.action p{margin:0 0 13px;color:#64777b;font-size:14px}.button{display:inline-flex;justify-content:center;align-items:center;min-height:46px;padding:10px 18px;border:0;border-radius:9px;background:#0c7776;color:#fff;text-decoration:none;font:inherit;font-size:14px;font-weight:700;cursor:pointer}.button:hover{background:#095f60}.button.secondary{background:#213d43}.button.secondary:hover{background:#172f34}label{display:block;margin:12px 0 6px;font-size:13px;font-weight:650}input,textarea{width:100%;padding:11px 12px;border:1px solid #cbd9d7;border-radius:8px;background:#fff;color:#1d3136;font:inherit}textarea{min-height:88px;resize:vertical}.error{margin:0 0 16px;padding:11px 13px;border-radius:9px;background:#fff2ef;color:#983f31;font-size:14px}.success{padding:15px;border-radius:10px;background:#eaf6f0;color:#245b43}.fine{margin:18px 0 0;color:#75868a;font-size:12px}.footer{padding:16px 30px;border-top:1px solid #edf1f0;color:#849295;font-size:12px}@media(max-width:520px){.content{padding:23px}.brand{padding:18px 23px}.footer{padding:14px 23px}}</style></head><body><main class="shell"><section class="card"><div class="brand">' . esc_html( $site_name ) . '</div><div class="content">';
        if ( 'invalid' === $state ) {
            echo '<p class="eyebrow">' . esc_html__( 'Appointment link', 'skelstem' ) . '</p><h1>' . esc_html__( 'This link is no longer available', 'skelstem' ) . '</h1><p class="intro">' . esc_html__( 'It may have expired, already been used, or the appointment may have changed. Please contact the agency team for help.', 'skelstem' ) . '</p>';
        } elseif ( 'confirmed' === $state ) {
            echo '<p class="eyebrow">' . esc_html__( 'Appointment update', 'skelstem' ) . '</p><h1>' . esc_html__( 'Your appointment is confirmed', 'skelstem' ) . '</h1><div class="success">' . esc_html__( 'We have notified the agency team.', 'skelstem' ) . '</div><div class="facts"><strong>' . esc_html( $property_name ) . '</strong><span>' . esc_html( self::display_time( $row ) ) . '</span></div>';
        } elseif ( 'reschedule_requested' === $state ) {
            echo '<p class="eyebrow">' . esc_html__( 'Appointment update', 'skelstem' ) . '</p><h1>' . esc_html__( 'Your request is with the team', 'skelstem' ) . '</h1><div class="success">' . esc_html__( 'Your current appointment remains in place until the agency team reviews your requested time.', 'skelstem' ) . '</div><div class="facts"><strong>' . esc_html( $property_name ) . '</strong><span>' . esc_html__( 'Currently proposed', 'skelstem' ) . ': ' . esc_html( self::display_time( $row ) ) . '</span></div>';
        } else {
            echo '<p class="eyebrow">' . esc_html__( 'Property inspection', 'skelstem' ) . '</p><h1>' . esc_html__( 'Review your appointment', 'skelstem' ) . '</h1><p class="intro">' . esc_html__( 'Please confirm the proposed time or request another time. The team will review any change request before updating the appointment.', 'skelstem' ) . '</p><div class="facts"><strong>' . esc_html( $property_name ) . '</strong><span>' . esc_html( self::display_time( $row ) ) . ' · ' . esc_html( wp_timezone_string() ) . '</span></div>';
            if ( $error ) echo '<p class="error" role="alert">' . esc_html( $error ) . '</p>';
            echo '<div class="actions"><section class="action"><h2>' . esc_html__( 'The time works for me', 'skelstem' ) . '</h2><p>' . esc_html__( 'Confirm this appointment with the agency team.', 'skelstem' ) . '</p><form method="post" action="' . esc_url( $endpoint ) . '"><input type="hidden" name="action" value="bos_inspection_prospect_response"><input type="hidden" name="response" value="confirm">' . $form_token . '<button class="button" type="submit">' . esc_html__( 'Confirm appointment', 'skelstem' ) . '</button></form></section>';
            echo '<section class="action"><h2>' . esc_html__( 'I need a different time', 'skelstem' ) . '</h2><p>' . esc_html__( 'Suggest a time that suits you. The team will check availability and follow up.', 'skelstem' ) . '</p><form method="post" action="' . esc_url( $endpoint ) . '"><input type="hidden" name="action" value="bos_inspection_prospect_response"><input type="hidden" name="response" value="reschedule">' . $form_token . '<label for="bos-requested-at">' . esc_html__( 'Preferred date and time', 'skelstem' ) . '</label><input id="bos-requested-at" type="datetime-local" name="requested_at" min="' . esc_attr( $min_time ) . '" required><label for="bos-request-note">' . esc_html__( 'Note for the team (optional)', 'skelstem' ) . '</label><textarea id="bos-request-note" name="note" maxlength="500"></textarea><p><button class="button secondary" type="submit">' . esc_html__( 'Request this time', 'skelstem' ) . '</button></p></form></section></div><p class="fine">' . esc_html__( 'This secure link works only while the proposed appointment is still upcoming. Times follow the agency site timezone.', 'skelstem' ) . '</p>';
        }
        echo '</div><footer class="footer">' . esc_html__( 'Questions? Reply to the appointment email to reach the agency team.', 'skelstem' ) . '</footer></section></main></body></html>';
        exit;
    }

    private static function send_prospect_notice( $id, $email, $event, $subject, $body ) {
        $sent = Emails::send( $email, $subject, $body );
        update_post_meta( $id, 'skelstem_ins_last_prospect_notice', [ 'event' => sanitize_key( $event ), 'status' => $sent ? 'sent' : 'failed', 'at' => current_time( 'mysql' ) ] );
        return $sent;
    }

    private static function property_notice_details( $property_id ) {
        $property = get_post( $property_id );
        if ( ! $property ) return '<p>Property details are unavailable. Please contact your agent.</p>';
        $address = apply_filters( 'bos_inspection_property_address', '', $property );
        $html = '<p><strong>' . esc_html( $property->post_title ) . '</strong>';
        if ( is_string( $address ) && trim( $address ) !== '' ) $html .= '<br>' . esc_html( sanitize_text_field( $address ) );
        return $html . '</p>';
    }

    private static function agent_contact_details( $row ) {
        $agent = get_userdata( $row->agent_id );
        $name = $agent ? $agent->display_name : 'the agency team';
        $email = $agent ? sanitize_email( $agent->user_email ) : sanitize_email( get_option( 'admin_email' ) );
        $phone = $agent ? sanitize_text_field( get_user_meta( $agent->ID, 'phone', true ) ) : '';
        $html = '<p>Your contact: ' . esc_html( $name );
        if ( $email ) $html .= ' · <a href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>';
        if ( $phone ) $html .= ' · ' . esc_html( $phone );
        return $html . '</p>';
    }

    private function schedule_reminders( $id, $status, $start_ts ) {
        $hours_list = self::reminder_hours();
        foreach ( array_unique( array_merge( [ 48, 24, 12, 2, 1 ], $hours_list ) ) as $hours ) wp_clear_scheduled_hook( 'bos_inspection_reminder', [ (int) $id, (int) $hours ] );
        if ( get_post_meta( $id, 'skelstem_ins_deleted_at', true ) || ! in_array( $status, [ 'scheduled', 'confirmed' ], true ) ) return;
        foreach ( $hours_list as $hours ) {
            $when = $start_ts - ( $hours * HOUR_IN_SECONDS );
            if ( $when > time() ) wp_schedule_single_event( $when, 'bos_inspection_reminder', [ (int) $id, $hours ] );
        }
    }

    private static function reminder_hours() {
        $settings = get_option( 'skelstem_settings', [] );
        $hours = isset( $settings['inspection_reminders'] ) && is_array( $settings['inspection_reminders'] ) ? $settings['inspection_reminders'] : [ 24, 2 ];
        $hours = array_values( array_unique( array_filter( array_map( 'absint', $hours ), static function ( $value ) { return in_array( $value, [ 48, 24, 12, 2, 1 ], true ); } ) ) );
        rsort( $hours, SORT_NUMERIC );
        return $hours;
    }

    public static function settings_updated( $old, $new ) {
        $posts = get_posts( [ 'post_type' => self::CPT, 'post_status' => 'publish', 'posts_per_page' => -1,
            'meta_query' => [ [ 'key' => 'skelstem_ins_status', 'value' => [ 'scheduled', 'confirmed' ], 'compare' => 'IN' ] ] ] );
        $self = new self();
        foreach ( $posts as $post ) {
            $row = self::data( $post->ID );
            if ( $row && $row->start_utc ) {
                $timestamp = ( new \DateTimeImmutable( $row->start_utc, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
                $self->schedule_reminders( $row->ID, $row->status, $timestamp );
            }
        }
    }

    public function send_reminder( $id, $hours ) {
        $row = self::data( $id );
        if ( ! $row || get_post_meta( $id, 'skelstem_ins_deleted_at', true ) || ! in_array( $row->status, [ 'scheduled', 'confirmed' ], true ) ) return;
        $key = 'skelstem_ins_reminder_' . absint( $hours );
        $prior = get_post_meta( $id, $key, true );
        if ( is_array( $prior ) && ( $prior['status'] ?? '' ) === 'sent' ) return;
        $attempt = is_array( $prior ) ? (int) ( $prior['attempt'] ?? 0 ) : 0;
        $delivery = is_array( $prior ) && is_array( $prior['delivery'] ?? null ) ? $prior['delivery'] : [];
        $lead = get_post( $row->lead_id );
        if ( ! $lead ) return;
        $message = 'Reminder: property inspection for ' . $lead->post_title . ' at ' . get_the_title( $row->property_id ) . ' in ' . absint( $hours ) . ' hours.';
        $ok = true;
        $email = sanitize_email( get_post_meta( $row->lead_id, 'skelstem_lead_email', true ) );
        $recipients = array_values( array_unique( array_filter( [ $row->agent_id, $row->staff_id ] ) ) );
        if ( empty( $delivery['in_app'] ) ) {
            Notifications::push( $recipients, 'inspection.reminder', $message, $id, 'inspection' );
            $delivery['in_app'] = 'sent';
        }
        if ( $email && $row->status === 'confirmed' && ( $delivery['prospect'] ?? '' ) !== 'sent' ) {
            $delivery['prospect'] = Emails::send( $email, 'Upcoming property inspection', '<p>' . esc_html( $message ) . '</p><p>' . esc_html( self::display_time( $row ) ) . '</p>' . self::property_notice_details( $row->property_id ) . self::agent_contact_details( $row ) ) ? 'sent' : 'failed';
            update_post_meta( $id, $key, [ 'status' => 'sending', 'attempt' => $attempt, 'delivery' => $delivery, 'at' => current_time( 'mysql' ) ] );
        }
        foreach ( $recipients as $uid ) {
            $user = get_userdata( $uid );
            $recipient_key = 'user_' . (int) $uid;
            if ( ! $user || ! $user->user_email || ! User_Preferences::enabled( $uid, 'inspection_reminder_emails' ) ) {
                $delivery[ $recipient_key ] = 'skipped';
                continue;
            }
            if ( ( $delivery[ $recipient_key ] ?? '' ) !== 'sent' ) {
                $phone = sanitize_text_field( get_post_meta( $row->lead_id, 'skelstem_lead_phone', true ) );
                $prospect_email = sanitize_email( get_post_meta( $row->lead_id, 'skelstem_lead_email', true ) );
                $contact = '<p>Prospect: ' . esc_html( $lead->post_title );
                if ( $phone ) $contact .= ' · ' . esc_html( $phone );
                if ( $prospect_email ) $contact .= ' · ' . esc_html( $prospect_email );
                $contact .= '</p>';
                $delivery[ $recipient_key ] = Emails::send( $user->user_email, 'Upcoming property inspection', '<p>' . esc_html( $message ) . '</p><p>' . esc_html( self::display_time( $row ) ) . '</p>' . self::property_notice_details( $row->property_id ) . $contact ) ? 'sent' : 'failed';
                update_post_meta( $id, $key, [ 'status' => 'sending', 'attempt' => $attempt, 'delivery' => $delivery, 'at' => current_time( 'mysql' ) ] );
            }
        }
        if ( $email && $row->status === 'confirmed' && ( $delivery['prospect'] ?? '' ) !== 'sent' ) $ok = false;
        foreach ( $recipients as $uid ) {
            $user = get_userdata( $uid );
            if ( $user && $user->user_email && User_Preferences::enabled( $uid, 'inspection_reminder_emails' ) && ( $delivery[ 'user_' . (int) $uid ] ?? '' ) !== 'sent' ) $ok = false;
        }
        update_post_meta( $id, $key, [ 'status' => $ok ? 'sent' : 'failed', 'attempt' => $attempt + 1, 'delivery' => $delivery, 'at' => current_time( 'mysql' ) ] );
        if ( ! $ok && $attempt < 2 ) wp_schedule_single_event( time() + ( 15 * MINUTE_IN_SECONDS ), 'bos_inspection_reminder', [ (int) $id, (int) $hours ] );
    }

    public static function display_time( $row ) {
        if ( ! $row->start_utc ) return '';
        return ( new \DateTimeImmutable( $row->start_utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'D j M Y, g:i A' ) . ' (' . $row->timezone . ')';
    }

    /** Format a prospect's requested alternative appointment time in the site timezone. */
    public static function prospect_request_time( $utc ) {
        return self::prospect_request_display_time( $utc );
    }

    public static function render_for_lead( $lead_id, $can_edit ) {
        echo '<p><strong>' . esc_html( self::DISCLOSURE ) . '</strong></p>';
        foreach ( self::for_lead( $lead_id ) as $row ) {
            $prop = get_post( $row->property_id );
            $agent = get_userdata( $row->agent_id );
            $staff = get_userdata( $row->staff_id );
            echo '<div class="sk-inspection"><p><strong>#' . (int) $row->ID . ' — ' . esc_html( self::statuses()[ $row->status ] ?? $row->status ) . '</strong> · ' . esc_html( self::display_time( $row ) ) . '</p>';
            echo '<p>Property: ' . esc_html( $prop ? $prop->post_title : 'Unavailable property record' ) . ' · Access: ' . esc_html( self::access_statuses()[ $row->access_status ] ?? $row->access_status ) . '</p>';
            echo '<p>Agent: ' . esc_html( $agent ? $agent->display_name : 'Unassigned' ) . ' · Inspection staff: ' . esc_html( $staff ? $staff->display_name : 'Unassigned' ) . '</p>';
            if ( $row->notes ) echo '<p>' . esc_html( $row->notes ) . '</p>';
            if ( $row->outcome ) echo '<p>Outcome: ' . esc_html( self::outcomes()[ $row->outcome ] ?? $row->outcome ) . ' · Next: ' . esc_html( self::next_actions()[ $row->next_action ] ?? $row->next_action ) . '</p>';
            if ( $can_edit && ! in_array( $row->status, [ 'completed', 'cancelled', 'no_show' ], true ) ) self::render_form( $lead_id, $row );
            echo '</div>';
            self::render_history( $row->ID );
        }
        if ( $can_edit ) { echo '<h3>Schedule an inspection</h3>'; self::render_form( $lead_id ); }
    }

    public static function render_form( $lead_id, $row = null, $assigned_only = false ) {
        $id = $row ? $row->ID : 0;
        $properties = self::properties( $lead_id );
        $selected_property = $row ? $row->property_id : (int) get_post_meta( $lead_id, 'skelstem_lead_property_id', true );
        $agents = get_users( [ 'fields' => 'all' ] );
        $at_value = $row && $row->start_utc ? ( new \DateTimeImmutable( $row->start_utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' ) : '';
        echo '<form class="sk-inspection-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="skelstem_inspection_action"><input type="hidden" name="lead_id" value="' . (int) $lead_id . '"><input type="hidden" name="inspection_id" value="' . (int) $id . '">';
        wp_nonce_field( 'bos_inspection_' . ( $id ?: $lead_id ) );
        if ( ! $assigned_only ) {
            echo '<p><label>Property <select required name="property_id"><option value="">Select a property</option>';
            $selected_found = false;
            foreach ( $properties as $property ) {
                if ( (int) $selected_property === (int) $property->ID ) $selected_found = true;
                echo '<option value="' . (int) $property->ID . '" ' . selected( $selected_property, $property->ID, false ) . '>' . esc_html( $property->post_title ) . '</option>';
            }
            if ( $selected_property && ! $selected_found ) {
                $unavailable = get_post( $selected_property );
                echo '<option value="' . (int) $selected_property . '" selected>' . esc_html( $unavailable ? $unavailable->post_title . ' (unavailable)' : 'Property #' . (int) $selected_property . ' (unavailable)' ) . '</option>';
            }
            echo '</select></label> ';
            if ( ! $properties ) echo '<span class="description">No published property listing was detected. Connect the property post type with the bos_inspection_property_post_types filter.</span>';
            echo '<label>Date and time <input required type="datetime-local" name="at" value="' . esc_attr( $at_value ) . '"></label> ';
            echo '<label>Duration <select name="duration">';
            foreach ( [ 30, 60, 90 ] as $minutes ) echo '<option value="' . $minutes . '" ' . selected( $row ? $row->duration : 60, $minutes, false ) . '>' . $minutes . ' minutes</option>';
            echo '</select></label></p>';
            echo '<p><label>Responsible sales agent <select name="agent_id">';
            $chosen_agent = $row ? $row->agent_id : (int) get_post_meta( $lead_id, 'skelstem_lead_owner', true );
            foreach ( $agents as $user ) if ( user_can( $user, 'bos_manage_inspections' ) ) echo '<option value="' . (int) $user->ID . '" ' . selected( $chosen_agent, $user->ID, false ) . '>' . esc_html( $user->display_name ) . '</option>';
            echo '</select></label> <label>Inspection coordinator <select name="staff_id"><option value="0">Same as agent / not assigned</option>';
            foreach ( $agents as $user ) if ( user_can( $user, 'bos_manage_inspections' ) ) echo '<option value="' . (int) $user->ID . '" ' . selected( $row ? $row->staff_id : 0, $user->ID, false ) . '>' . esc_html( $user->display_name ) . '</option>';
            echo '</select></label></p>';
        }
        echo '<p><label>Appointment status <select name="status">';
        foreach ( self::statuses() as $key => $label ) {
            if ( ! $row && ! in_array( $key, [ 'requested', 'scheduled' ], true ) ) continue;
            if ( $assigned_only && $row && ! ( $key === $row->status || in_array( $key, [ 'requested', 'scheduled', 'confirmed', 'completed', 'no_show', 'cancelled' ], true ) ) ) continue;
            echo '<option value="' . esc_attr( $key ) . '" ' . selected( $row ? $row->status : 'scheduled', $key, false ) . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select></label> <label>Property access <select name="access_status">';
        foreach ( self::access_statuses() as $key => $label ) echo '<option value="' . esc_attr( $key ) . '" ' . selected( $row ? $row->access_status : 'pending', $key, false ) . '>' . esc_html( $label ) . '</option>';
        echo '</select></label></p>';
        echo '<p><label>Inspection notes <textarea name="notes">' . esc_textarea( $row ? $row->notes : '' ) . '</textarea></label></p>';
        echo '<p><label>Outcome <select name="outcome"><option value="">Select after viewing</option>';
        foreach ( self::outcomes() as $key => $label ) echo '<option value="' . esc_attr( $key ) . '" ' . selected( $row ? $row->outcome : '', $key, false ) . '>' . esc_html( $label ) . '</option>';
        echo '</select></label></p><p><label>Feedback <textarea name="feedback">' . esc_textarea( $row ? $row->feedback : '' ) . '</textarea></label></p>';
        echo '<p><label>Next action <select name="next_action"><option value="">Choose next action</option>';
        foreach ( self::next_actions() as $key => $label ) echo '<option value="' . esc_attr( $key ) . '" ' . selected( $row ? $row->next_action : '', $key, false ) . '>' . esc_html( $label ) . '</option>';
        echo '</select></label> <label>Follow-up date <input type="datetime-local" name="next_follow_up" value="' . esc_attr( $row && $row->next_follow_up ? str_replace( ' ', 'T', substr( $row->next_follow_up, 0, 16 ) ) : '' ) . '"></label> ';
        if ( $row ) echo '<label><input type="checkbox" name="follow_up_done" value="1" ' . checked( $row->follow_up_done, true, false ) . '> Follow-up completed</label>';
        echo '</p>';
        echo '<p><label>Lead loss reason if closing <select name="lost_reason"><option value="">Choose only if closing the lead</option>';
        foreach ( Leads_Service::lost_reasons() as $key => $label ) echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
        echo '</select></label></p>';
        echo '<p><label>Cancellation reason <input type="text" name="cancellation_reason" value="' . esc_attr( $row ? $row->cancellation_reason : '' ) . '"></label></p>';
        echo '<button class="button button-primary" type="submit">' . ( $id ? 'Save inspection' : 'Schedule inspection' ) . '</button></form>';
    }

    public static function render_history( $id ) {
        $events = get_posts( [ 'post_type' => self::EVENT_CPT, 'post_status' => 'publish', 'posts_per_page' => 20,
            'orderby' => 'date', 'order' => 'DESC', 'meta_key' => 'skelstem_ins_event_inspection_id', 'meta_value' => (int) $id ] );
        if ( ! $events ) return;
        echo '<details><summary>Change history</summary><ul>';
        foreach ( $events as $event ) {
            $actor_id = (int) get_post_meta( $event->ID, 'skelstem_ins_event_actor', true );
            $actor = get_userdata( $actor_id );
            $action = get_post_meta( $event->ID, 'skelstem_ins_event_action', true );
            $before = json_decode( get_post_meta( $event->ID, 'skelstem_ins_event_before', true ), true );
            $after = json_decode( get_post_meta( $event->ID, 'skelstem_ins_event_after', true ), true );
            $actor_label = 0 === $actor_id && strpos( (string) $action, 'prospect_' ) === 0 ? __( 'Prospect', 'skelstem' ) : ( $actor ? $actor->display_name : __( 'System', 'skelstem' ) );
            echo '<li>' . esc_html( $event->post_date . ' — ' . $actor_label . ' — ' . $action );
            if ( ! empty( $before['start_utc'] ) && ! empty( $after['start_utc'] ) && $before['start_utc'] !== $after['start_utc'] ) echo ' — moved from ' . esc_html( $before['start_utc'] . ' UTC' );
            if ( ! empty( $after['start_utc'] ) ) echo ' — ' . esc_html( $after['start_utc'] . ' UTC / ' . ( $after['status'] ?? '' ) );
            if ( ! empty( $after['requested_start_utc'] ) ) echo ' — requested time: ' . esc_html( self::prospect_request_display_time( $after['requested_start_utc'] ) );
            if ( ! empty( $after['note'] ) ) echo ' — prospect note: ' . esc_html( $after['note'] );
            if ( ! empty( $after['access_status'] ) ) echo ' · access ' . esc_html( $after['access_status'] );
            if ( ! empty( $after['cancellation_reason'] ) ) echo ' · reason: ' . esc_html( $after['cancellation_reason'] );
            if ( ! empty( $after['outcome'] ) ) echo ' · outcome: ' . esc_html( $after['outcome'] );
            echo '</li>';
        }
        echo '</ul></details>';
    }
}

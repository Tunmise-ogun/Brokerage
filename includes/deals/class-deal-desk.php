<?php
namespace SKELSTEM\Deals;

use SKELSTEM\Core\Permission;
use SKELSTEM\Leads\Activities;
use SKELSTEM\Leads\Property_Catalog;
use SKELSTEM\Notifications\Notifications;

/** Offer negotiation and linked, auditable deal follow-through. */
class Deal_Desk {
    const POST_TYPE = 'bos_offer';
    const DEAL_POST_TYPE = 'bos_deal';
    const LEGACY_POST_TYPE = 'skelstem_transaction';
    const AUDIT_POST_TYPE = 'bos_offer_audit';

    private static $offer_keys = [ 'lead_id', 'property_id', 'offer_type', 'amount', 'currency', 'offer_date', 'expires_on', 'terms', 'status', 'counter_amount', 'counter_note', 'counter_terms', 'counter_direction', 'accepted_amount', 'history' ];
    private static $deal_keys = [ 'offer_id', 'lead_id', 'property_id', 'agreed_amount', 'agreed_terms', 'currency', 'status', 'milestone', 'milestone_history', 'target_close', 'next_action', 'next_action_due', 'owner_id', 'progress_note', 'closed_at', 'cancel_reason', 'property_status_before', 'property_status_on_complete' ];

    public static function offer_statuses() {
        return [ 'draft' => 'Draft', 'submitted' => 'Submitted', 'counter_received' => 'Counter-offer received', 'counter_sent' => 'Counter-offer sent', 'accepted' => 'Accepted', 'declined' => 'Declined', 'withdrawn' => 'Withdrawn' ];
    }

    public static function milestones() {
        return [ 'accepted' => 'Offer accepted', 'due_diligence' => 'Due diligence', 'documentation' => 'Documentation', 'settlement' => 'Payment / settlement' ];
    }

    public static function deal_statuses() { return [ 'active' => 'Active', 'completed' => 'Completed', 'cancelled' => 'Cancelled' ]; }

    public static function offer_transitions() {
        return [
            'draft' => [ 'submitted', 'withdrawn' ],
            'submitted' => [ 'counter_received', 'counter_sent', 'accepted', 'declined', 'withdrawn' ],
            'counter_received' => [ 'submitted', 'counter_sent', 'accepted', 'declined', 'withdrawn' ],
            'counter_sent' => [ 'submitted', 'counter_received', 'accepted', 'declined', 'withdrawn' ],
        ];
    }

    public static function can_transition_offer( $from, $to ) { return in_array( $to, self::offer_transitions()[ $from ] ?? [], true ); }

    private function visible_offer_transitions( $status ) {
        $next = self::offer_transitions()[ $status ] ?? [];
        if ( ! current_user_can( 'bos_decide_offers' ) ) $next = array_values( array_diff( $next, [ 'accepted', 'declined' ] ) );
        return $next;
    }

    public function register() {
        foreach ( [ self::POST_TYPE => 'Offer', self::DEAL_POST_TYPE => 'Deal', self::LEGACY_POST_TYPE => 'Legacy transaction' ] as $type => $label ) {
            register_post_type( $type, [ 'labels' => [ 'name' => $label ], 'public' => false, 'show_ui' => false, 'show_in_rest' => false, 'supports' => [ 'title', 'author' ], 'rewrite' => false ] );
        }
        register_post_type( self::AUDIT_POST_TYPE, [
            'labels' => [ 'name' => 'Offer audit records' ], 'public' => false, 'show_ui' => false, 'show_in_rest' => false,
            'supports' => [ 'title', 'author' ], 'rewrite' => false, 'capability_type' => [ 'bos_offer_audit', 'bos_offer_audits' ], 'map_meta_cap' => true,
            'capabilities' => [ 'edit_post' => 'bos_edit_offer_audit', 'read_post' => 'bos_view_offer_audit', 'delete_post' => 'bos_delete_offer_audit', 'edit_posts' => 'bos_create_offer_audit', 'edit_others_posts' => 'bos_edit_offer_audit', 'publish_posts' => 'bos_create_offer_audit', 'read_private_posts' => 'bos_view_offer_audit', 'delete_posts' => 'bos_delete_offer_audit', 'delete_private_posts' => 'bos_delete_offer_audit', 'delete_published_posts' => 'bos_delete_offer_audit', 'delete_others_posts' => 'bos_delete_offer_audit', 'create_posts' => 'bos_create_offer_audit' ],
        ] );
        $this->migrate_legacy_records();
        add_action( 'bos_retry_offer_deletion_notifications', [ $this, 'retry_offer_deletion_notifications' ], 10, 1 );
    }

    public function admin_register() {
        add_action( 'admin_menu', [ $this, 'add_page' ], 30 );
        add_action( 'admin_post_bos_offer_create', [ $this, 'create_offer' ] );
        add_action( 'admin_post_bos_offer_update', [ $this, 'update_offer' ] );
        add_action( 'admin_post_bos_deal_update', [ $this, 'update_deal' ] );
        add_action( 'admin_post_bos_offer_archive', [ $this, 'archive_offer' ] );
        add_action( 'admin_post_bos_offer_restore', [ $this, 'restore_offer' ] );
        add_action( 'admin_post_bos_offer_delete', [ $this, 'delete_offer' ] );
        add_action( 'admin_post_bos_offer_retry_notifications', [ $this, 'retry_offer_deletion_notifications_admin' ] );
        add_action( 'init', [ $this, 'schedule_offer_notification_retries' ], 30 );
    }

    public function add_page() { add_submenu_page( 'skelstem-dashboard', 'Offers & Deals', 'Offers & Deals', 'bos_view_deals', 'bos-offers-deals', [ $this, 'render' ] ); }
    public function schedule_offer_notification_retries() {
        if ( wp_next_scheduled( 'bos_retry_offer_deletion_notifications' ) ) return;
        $pending = get_posts( [ 'post_type' => self::AUDIT_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => [ [ 'key' => 'bos_offer_audit_event', 'value' => 'permanent_deletion' ], [ 'key' => 'bos_offer_audit_notification_status', 'value' => [ 'pending', 'failed' ], 'compare' => 'IN' ] ] ] );
        foreach ( $pending as $audit_id ) if ( ! wp_next_scheduled( 'bos_retry_offer_deletion_notifications', [ (int) $audit_id ] ) ) { wp_schedule_single_event( time() + 300, 'bos_retry_offer_deletion_notifications', [ (int) $audit_id ] ); break; }
    }
    public static function page_url( $args = [] ) { return add_query_arg( array_merge( [ 'page' => 'bos-offers-deals' ], $args ), admin_url( 'admin.php' ) ); }
    public static function lead_url( $lead_id ) { return self::page_url( [ 'new_offer_lead' => absint( $lead_id ) ] ); }

    private function can_view( $lead ) {
        return $lead && $lead->post_type === 'skelstem_lead' && Permission::can( 'bos_view_deals', $lead ) && Permission::can( 'bos_view_leads', $lead );
    }

    private function can_manage( $lead ) { return $this->can_view( $lead ) && Permission::can( 'bos_manage_deals', $lead ) && Permission::can( 'bos_edit_leads', $lead ); }

    private static function read_meta( $id, $keys, $prefix ) {
        $out = [];
        foreach ( $keys as $key ) { $value = get_post_meta( $id, $prefix . $key, true ); $out[ $key ] = $value === '' && in_array( $key, [ 'history', 'milestone_history' ], true ) ? [] : $value; }
        return $out;
    }

    private static function offer_meta( $id ) { return self::read_meta( $id, self::$offer_keys, 'bos_offer_' ); }
    private static function deal_meta( $id ) { return self::read_meta( $id, self::$deal_keys, 'bos_deal_' ); }

    private function find_record( $id, $post_type, $prefix, $keys ) {
        $post = get_post( absint( $id ) );
        if ( ! $post || $post->post_type !== $post_type || $post->post_status !== 'publish' ) return null;
        $meta = self::read_meta( $post->ID, $keys, $prefix );
        $lead = get_post( absint( $meta['lead_id'] ) );
        if ( ! $this->can_view( $lead ) ) return null;
        return [ 'post' => $post, 'lead' => $lead, 'meta' => $meta ];
    }

    private function offer( $id ) { if ( $this->offer_is_archived( $id ) && ! current_user_can( 'bos_archive_offers' ) ) return null; return $this->find_record( $id, self::POST_TYPE, 'bos_offer_', self::$offer_keys ); }
    private function deal( $id ) { return $this->find_record( $id, self::DEAL_POST_TYPE, 'bos_deal_', self::$deal_keys ); }
    private function offer_is_archived( $id ) { return (bool) get_post_meta( (int) $id, 'bos_offer_archived_at', true ); }

    private function redirect( $args = [] ) { wp_safe_redirect( self::page_url( $args ) ); exit; }
    private function notice( $message, $kind = 'success', $args = [] ) { $this->redirect( array_merge( $args, [ 'bos_notice' => rawurlencode( $message ), 'bos_notice_kind' => sanitize_key( $kind ) ] ) ); }

    private function valid_date( $value, $allow_blank = true ) {
        $value = sanitize_text_field( (string) $value );
        if ( $value === '' && $allow_blank ) return '';
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
        return $date && $date->format( 'Y-m-d' ) === $value ? $value : false;
    }

    private function activity( $lead_id, $message ) { Activities::log( (int) $lead_id, 'system', $message ); }

    private function snapshot( $offer_id, $event, $note = '', $extra = [] ) {
        $m = self::offer_meta( $offer_id );
        $history = is_array( $m['history'] ) ? $m['history'] : [];
        $history[] = array_merge( [
            'at' => current_time( 'mysql' ), 'actor_id' => get_current_user_id(),
            'status' => $m['status'], 'amount' => $m['amount'], 'currency' => $m['currency'],
            'terms' => $m['terms'], 'expires_on' => $m['expires_on'], 'event' => sanitize_text_field( $event ),
            'note' => sanitize_textarea_field( $note ),
        ], $extra );
        update_post_meta( $offer_id, 'bos_offer_history', $history );
    }

    private function notify_users( $lead, $ref_id, $ref_type, $message, $extra_users = [] ) {
        $owner_id = (int) get_post_meta( $lead->ID, 'skelstem_lead_owner', true );
        $candidate_ids = array_merge( Notifications::managers(), [ $owner_id ], (array) $extra_users );
        $users = [];
        foreach ( array_unique( array_filter( array_map( 'intval', $candidate_ids ) ) ) as $user_id ) {
            if ( $user_id !== get_current_user_id() && Permission::can_for_user( $user_id, 'bos_view_deals', $lead ) && Permission::can_for_user( $user_id, 'bos_view_leads', $lead ) ) $users[] = $user_id;
        }
        Notifications::push( $users, 'deal.updated', $message, $ref_id, $ref_type );
    }

    private function record_deal( $offer_id, $lead, $property_id, $amount, $currency, $target_close, $owner_id = 0, $next_action = '', $next_action_due = '', $agreed_terms = '' ) {
        $existing = get_posts( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'meta_query' => [ [ 'key' => 'bos_deal_offer_id', 'value' => (int) $offer_id ] ] ] );
        if ( $existing ) return (int) $existing[0];
        $property = get_post( (int) $property_id );
        $offer = get_post( (int) $offer_id );
        $post_id = wp_insert_post( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'publish', 'post_author' => get_current_user_id(), 'post_title' => sprintf( 'Deal — %s — %s', $lead->post_title, $property ? $property->post_title : 'Property' ) ], true );
        if ( is_wp_error( $post_id ) ) return $post_id;
        $m = [ 'offer_id' => $offer_id, 'lead_id' => $lead->ID, 'property_id' => $property_id, 'agreed_amount' => number_format( (float) $amount, 2, '.', '' ), 'agreed_terms' => $agreed_terms, 'currency' => $currency, 'status' => 'active', 'milestone' => 'accepted', 'milestone_history' => [], 'target_close' => $target_close, 'next_action' => $next_action ?: 'Confirm due diligence checklist', 'next_action_due' => $next_action_due, 'owner_id' => $owner_id ?: (int) get_post_meta( $lead->ID, 'skelstem_lead_owner', true ), 'progress_note' => 'Offer accepted; deal opened.', 'closed_at' => '', 'cancel_reason' => '', 'property_status_before' => '', 'property_status_on_complete' => '' ];
        foreach ( $m as $key => $value ) update_post_meta( $post_id, 'bos_deal_' . $key, $value );
        $this->deal_event( $post_id, 'Deal opened from accepted offer.', 'accepted' );
        if ( $offer ) update_post_meta( $offer->ID, 'bos_offer_deal_id', (int) $post_id );
        return (int) $post_id;
    }

    /** Offer acceptance updates posts and postmeta as one unit; refuse unsafe table engines. */
    private function acceptance_storage_is_transactional() {
        global $wpdb;
        foreach ( [ $wpdb->posts, $wpdb->postmeta ] as $table ) {
            $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ) );
            if ( ! $status || strtolower( (string) $status->Engine ) !== 'innodb' ) return false;
        }
        return true;
    }

    private function deal_event( $deal_id, $note, $milestone = '' ) {
        $m = self::deal_meta( $deal_id );
        $history = is_array( $m['milestone_history'] ) ? $m['milestone_history'] : [];
        $history[] = [ 'at' => current_time( 'mysql' ), 'actor_id' => get_current_user_id(), 'status' => $m['status'], 'milestone' => $milestone ?: $m['milestone'], 'note' => sanitize_textarea_field( $note ), 'next_action' => $m['next_action'], 'next_action_due' => $m['next_action_due'], 'owner_id' => (int) $m['owner_id'], 'target_close' => $m['target_close'], 'agreed_amount' => $m['agreed_amount'], 'agreed_terms' => $m['agreed_terms'], 'property_status_before' => $m['property_status_before'], 'property_status_on_complete' => $m['property_status_on_complete'] ];
        update_post_meta( $deal_id, 'bos_deal_milestone_history', $history );
    }

    /** Idempotently move v0.19 combined records to offers and create linked deal records. */
    private function migrate_legacy_records() {
        if ( get_option( 'bos_offers_deals_schema_v2' ) ) return;
        $lock = 'bos_offers_deals_migration_lock'; $locked_at = (int) get_option( $lock, 0 );
        if ( $locked_at && time() - $locked_at > 120 ) delete_option( $lock );
        if ( ! add_option( $lock, time(), '', false ) ) return;
        try {
        $legacy = get_posts( [ 'post_type' => self::LEGACY_POST_TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'suppress_filters' => true ] );
        $partially_migrated = get_posts( [ 'post_type' => self::POST_TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'meta_key' => 'bos_tx_lead_id', 'meta_compare' => 'EXISTS', 'suppress_filters' => true ] );
        $legacy = array_merge( $legacy, $partially_migrated );
        foreach ( $legacy as $old ) {
            if ( ! metadata_exists( 'post', $old->ID, 'bos_tx_lead_id' ) ) continue;
            $m = [];
            foreach ( [ 'lead_id', 'property_id', 'offer_type', 'amount', 'currency', 'offer_date', 'expires_on', 'terms', 'status', 'counter_amount', 'counter_note', 'accepted_amount', 'deal_stage', 'target_close', 'deal_note', 'closed_at' ] as $key ) $m[ $key ] = get_post_meta( $old->ID, 'bos_tx_' . $key, true );
            if ( $old->post_type !== self::POST_TYPE ) {
                $changed = wp_update_post( [ 'ID' => $old->ID, 'post_type' => self::POST_TYPE ], true );
                if ( is_wp_error( $changed ) || ! $changed ) return;
            }
            foreach ( $m as $key => $value ) update_post_meta( $old->ID, 'bos_offer_' . $key, $value );
            update_post_meta( $old->ID, 'bos_offer_counter_direction', 'received' );
            $history = [];
            if ( $m['counter_amount'] !== '' ) $history[] = [ 'at' => $old->post_date, 'actor_id' => (int) $old->post_author, 'status' => 'counter_received', 'amount' => $m['counter_amount'], 'currency' => $m['currency'], 'terms' => $m['terms'], 'expires_on' => $m['expires_on'], 'event' => 'Imported counter-offer snapshot', 'note' => $m['counter_note'] ];
            $history[] = [ 'at' => $old->post_modified, 'actor_id' => (int) $old->post_author, 'status' => $m['status'], 'amount' => $m['amount'], 'currency' => $m['currency'], 'terms' => $m['terms'], 'expires_on' => $m['expires_on'], 'event' => 'Imported current offer snapshot', 'note' => 'Migrated from the previous Offers & Deals version. Earlier revisions were not stored there.' ];
            update_post_meta( $old->ID, 'bos_offer_history', $history );
            if ( $m['status'] === 'accepted' ) {
                $legacy_lead = get_post( (int) $m['lead_id'] );
                if ( ! $legacy_lead ) return;
                $deal_id = $this->record_deal( $old->ID, $legacy_lead, (int) $m['property_id'], $m['accepted_amount'] !== '' ? $m['accepted_amount'] : $m['amount'], $m['currency'], $m['target_close'], (int) get_post_meta( $m['lead_id'], 'skelstem_lead_owner', true ), 'Review migrated transaction and confirm next steps', '', $m['terms'] );
                if ( is_wp_error( $deal_id ) ) return;
                $legacy_stage_map = [ 'accepted' => 'accepted', 'due_diligence' => 'due_diligence', 'documentation' => 'documentation', 'payment' => 'settlement', 'completed' => 'settlement', 'cancelled' => 'accepted' ];
                $stage = $legacy_stage_map[ $m['deal_stage'] ] ?? 'accepted';
                update_post_meta( $deal_id, 'bos_deal_milestone', $stage );
                if ( $m['deal_stage'] === 'completed' ) { update_post_meta( $deal_id, 'bos_deal_status', 'completed' ); update_post_meta( $deal_id, 'bos_deal_closed_at', $m['closed_at'] ?: $old->post_modified ); }
                if ( $m['deal_stage'] === 'cancelled' ) { update_post_meta( $deal_id, 'bos_deal_status', 'cancelled' ); update_post_meta( $deal_id, 'bos_deal_cancel_reason', 'Imported from the previous Offers & Deals version.' ); }
                $this->deal_event( $deal_id, 'Deal status and milestone imported from the previous Offers & Deals version.', $stage );
                update_post_meta( $old->ID, 'bos_offer_deal_id', (int) $deal_id );
            }
        }
        update_option( 'bos_offers_deals_schema_v2', 1, false );
        } finally { delete_option( $lock ); }
    }

    public function create_offer() {
        if ( ! current_user_can( 'bos_manage_deals' ) ) wp_die( esc_html__( 'You are not allowed to record offers.', 'skelstem' ), '', [ 'response' => 403 ] );
        check_admin_referer( 'bos_offer_create' );
        $lead = get_post( absint( $_POST['lead_id'] ?? 0 ) );
        if ( ! $this->can_manage( $lead ) ) wp_die( esc_html__( 'This lead is not available to your account.', 'skelstem' ), '', [ 'response' => 403 ] );
        $property_id = absint( $_POST['property_id'] ?? 0 ); $property = get_post( $property_id );
        if ( ! $property || $property->post_type !== Property_Catalog::POST_TYPE || $property->post_status !== 'publish' ) $this->notice( 'Choose a published property.', 'error' );
        $types = [ 'purchase' => 'Purchase', 'rent' => 'Rental', 'lease' => 'Lease' ];
        $type = sanitize_key( wp_unslash( $_POST['offer_type'] ?? '' ) ); $currency = strtoupper( sanitize_text_field( wp_unslash( $_POST['currency'] ?? \SKELSTEM\Leads\Property_Catalog::default_currency() ) ) );
        $amount = filter_var( sanitize_text_field( wp_unslash( $_POST['amount'] ?? '' ) ), FILTER_VALIDATE_FLOAT );
        $expires = $this->valid_date( wp_unslash( $_POST['expires_on'] ?? '' ) ); $terms = sanitize_textarea_field( wp_unslash( $_POST['terms'] ?? '' ) );
        if ( ! isset( $types[ $type ] ) || ! isset( \SKELSTEM\Leads\Property_Catalog::currencies()[ $currency ] ) || $amount === false || $amount <= 0 || $expires === false || strlen( $terms ) > 4000 ) $this->notice( 'Check the offer type, amount, currency, expiry date, and terms.', 'error' );
        $id = wp_insert_post( [ 'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'post_author' => get_current_user_id(), 'post_title' => sprintf( 'Offer — %s — %s', $lead->post_title, $property->post_title ) ], true );
        if ( is_wp_error( $id ) ) $this->notice( 'The offer could not be saved. Try again.', 'error' );
        $values = [ 'lead_id' => $lead->ID, 'property_id' => $property_id, 'offer_type' => $type, 'amount' => number_format( (float) $amount, 2, '.', '' ), 'currency' => $currency, 'offer_date' => current_time( 'Y-m-d' ), 'expires_on' => $expires, 'terms' => $terms, 'status' => 'draft', 'counter_amount' => '', 'counter_note' => '', 'counter_terms' => '', 'counter_direction' => '', 'accepted_amount' => '', 'history' => [] ];
        foreach ( $values as $key => $value ) update_post_meta( $id, 'bos_offer_' . $key, $value );
        $this->snapshot( $id, 'Draft offer recorded' );
        $message = 'Draft ' . $types[ $type ] . ' offer recorded for ' . $property->post_title . '.';
        $this->activity( $lead->ID, $message ); $this->notify_users( $lead, $id, 'offer', 'Offer updated for ' . $lead->post_title . '.' );
        $this->redirect( [ 'offer_id' => $id, 'bos_notice' => rawurlencode( 'Draft offer recorded.' ) ] );
    }

    private function accept_offer( $offer, $target_close, $note, $accept_counter, $override, $next_action, $next_action_due, $owner_id ) {
        $id = (int) $offer['post']->ID;
        if ( ! current_user_can( 'bos_decide_offers' ) ) wp_die( esc_html__( 'Only an authorized manager can accept an offer.', 'skelstem' ), '', [ 'response' => 403 ] );
        if ( ! $this->acceptance_storage_is_transactional() ) $this->notice( 'Offer acceptance is disabled because the WordPress posts and postmeta tables do not both support safe transactions.', 'error', [ 'offer_id' => $id ] );

        $property_id = (int) $offer['meta']['property_id'];
        $lock = 'bos_accept_property_' . $property_id;
        $existing_lock = (int) get_option( $lock, 0 );
        if ( $existing_lock && time() - $existing_lock > 120 ) delete_option( $lock );
        if ( ! add_option( $lock, time(), '', false ) ) $this->notice( 'Another offer for this property is being accepted. Refresh and review the deal queue.', 'error', [ 'offer_id' => $id ] );

        global $wpdb;
        $deal_id = 0;
        $failure = '';
        $offer = null;
        $lead = null;
        $m = [];
        $conflict = false;
        $resolved = 0;
        if ( $wpdb->query( 'START TRANSACTION' ) === false ) {
            delete_option( $lock );
            $this->notice( 'The database could not start a safe offer-acceptance transaction. No changes were saved.', 'error', [ 'offer_id' => $id ] );
        }
        try {
            $locked_property = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s FOR UPDATE", $property_id, Property_Catalog::POST_TYPE ) );
            $locked_offer = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s FOR UPDATE", $id, self::POST_TYPE ) );
            $wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s FOR UPDATE", $property_id, 'skelstem_property_availability' ) );
            if ( ! $locked_property || ! $locked_offer ) {
                $failure = 'The offer or property changed before acceptance. Refresh and review the record.';
            } else {
                clean_post_cache( $id );
                clean_post_cache( $property_id );
                wp_cache_delete( $id, 'post_meta' );
                wp_cache_delete( $property_id, 'post_meta' );
                $offer = $this->offer( $id );
                if ( ! $offer || ! $this->can_manage( $offer['lead'] ) || $this->offer_is_archived( $id ) ) {
                    $failure = 'This offer is no longer available to your account or has been archived.';
                } else {
                    $lead = $offer['lead'];
                    $m = $offer['meta'];
                    $property = get_post( $property_id );
                    $availability = $property ? Property_Catalog::meta( $property_id, 'availability' ) : '';
                    if ( ! in_array( $m['status'], [ 'submitted', 'counter_received', 'counter_sent' ], true ) ) {
                        $failure = 'Only a current, unaccepted offer can be accepted.';
                    } elseif ( $m['expires_on'] && $m['expires_on'] < current_time( 'Y-m-d' ) ) {
                        $failure = 'This offer has expired. Revise its expiry and submit the updated offer before accepting.';
                    } elseif ( ! $property || $property->post_type !== Property_Catalog::POST_TYPE || $property->post_status !== 'publish' ) {
                        $failure = 'The linked property is no longer available.';
                    } elseif ( in_array( $availability, [ 'unavailable', 'rented', 'sold', 'withdrawn' ], true ) ) {
                        $failure = 'This property is marked ' . ( Property_Catalog::availability()[ $availability ] ?? $availability ) . '. Update its availability before accepting an offer.';
                    } else {
                        $existing_deals = get_posts( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => [ [ 'key' => 'bos_deal_offer_id', 'value' => $id ] ] ] );
                        if ( $existing_deals ) {
                            $failure = 'A deal is already linked to this offer. An administrator must review the existing transaction record.';
                        } else {
                            $active = get_posts( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1, 'meta_query' => [ [ 'key' => 'bos_deal_property_id', 'value' => $property_id ], [ 'key' => 'bos_deal_status', 'value' => 'active' ] ] ] );
                            $conflict = $active || $availability === 'under_offer';
                            if ( $conflict && ( ! current_user_can( 'bos_override_deal_conflicts' ) || ! $override || trim( $note ) === '' ) ) {
                                $failure = 'This property already has an active deal or is marked Under offer. An authorized manager must review the conflict, add an override reason, and explicitly confirm acceptance.';
                            } else {
                                $resolved = $accept_counter && $m['counter_amount'] !== '' ? (float) $m['counter_amount'] : (float) $m['amount'];
                                $resolved_formatted = number_format( $resolved, 2, '.', '' );
                                $agreed_terms = $accept_counter && $m['counter_terms'] !== '' ? $m['counter_terms'] : $m['terms'];
                                $deal_id = $this->record_deal( $id, $lead, $property_id, $resolved, $m['currency'], $target_close, $owner_id, $next_action, $next_action_due, $agreed_terms );
                                if ( is_wp_error( $deal_id ) || ! $deal_id ) {
                                    $failure = 'The deal could not be opened. The offer was not accepted.';
                                } else {
                                    update_post_meta( $id, 'bos_offer_accepted_amount', $resolved_formatted );
                                    update_post_meta( $id, 'bos_offer_status', 'accepted' );
                                    $this->snapshot( $id, 'Offer accepted and linked deal opened', $note, [ 'accepted_amount' => $resolved_formatted, 'deal_id' => (int) $deal_id, 'conflict_override' => (bool) $conflict ] );
                                    clean_post_cache( $id );
                                    clean_post_cache( $deal_id );
                                    wp_cache_delete( $id, 'post_meta' );
                                    wp_cache_delete( $deal_id, 'post_meta' );
                                    $saved_history = get_post_meta( $id, 'bos_offer_history', true );
                                    if ( get_post_meta( $id, 'bos_offer_status', true ) !== 'accepted'
                                        || get_post_meta( $id, 'bos_offer_accepted_amount', true ) !== $resolved_formatted
                                        || (int) get_post_meta( $id, 'bos_offer_deal_id', true ) !== (int) $deal_id
                                        || (int) get_post_meta( $deal_id, 'bos_deal_offer_id', true ) !== $id
                                        || (int) get_post_meta( $deal_id, 'bos_deal_lead_id', true ) !== (int) $lead->ID
                                        || (int) get_post_meta( $deal_id, 'bos_deal_property_id', true ) !== $property_id
                                        || get_post_meta( $deal_id, 'bos_deal_agreed_amount', true ) !== $resolved_formatted
                                        || get_post_meta( $deal_id, 'bos_deal_currency', true ) !== $m['currency']
                                        || get_post_meta( $deal_id, 'bos_deal_agreed_terms', true ) !== $agreed_terms
                                        || ! is_array( $saved_history )
                                        || empty( $saved_history[ count( $saved_history ) - 1 ]['event'] )
                                        || $saved_history[ count( $saved_history ) - 1 ]['event'] !== 'Offer accepted and linked deal opened' ) {
                                        $failure = 'The accepted offer and linked deal could not be verified in storage.';
                                    }
                                }
                            }
                        }
                    }
                }
            }
            if ( $failure ) {
                $wpdb->query( 'ROLLBACK' );
                clean_post_cache( $id );
                if ( $deal_id ) clean_post_cache( $deal_id );
                $deal_id = 0;
            } elseif ( $wpdb->query( 'COMMIT' ) === false ) {
                $wpdb->query( 'ROLLBACK' );
                clean_post_cache( $id );
                if ( $deal_id ) clean_post_cache( $deal_id );
                $deal_id = 0;
                $failure = 'The database could not commit the offer acceptance. No acceptance was recorded.';
            }
        } catch ( \Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            clean_post_cache( $id );
            if ( $deal_id ) clean_post_cache( $deal_id );
            $deal_id = 0;
            $failure = 'An unexpected database error prevented offer acceptance. No acceptance was recorded.';
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) error_log( 'SKELSTEM offer acceptance failed: ' . $error->getMessage() );
        } finally {
            delete_option( $lock );
        }
        if ( $failure ) $this->notice( $failure, 'error', [ 'offer_id' => $id ] );
        $message = 'Offer accepted at ' . $m['currency'] . ' ' . number_format_i18n( $resolved ) . '; a linked deal was opened.' . ( $note ? ' ' . $note : '' );
        $this->activity( $lead->ID, $message ); $this->notify_users( $lead, $deal_id, 'deal', 'A deal was opened for ' . $lead->post_title . '.' );
        $this->redirect( [ 'deal_id' => $deal_id, 'bos_notice' => rawurlencode( 'Offer accepted and linked deal opened.' ) ] );
    }

    public function update_offer() {
        $id = absint( $_POST['offer_id'] ?? 0 ); check_admin_referer( 'bos_offer_update_' . $id );
        $offer = $this->offer( $id ); if ( ! $offer || ! $this->can_manage( $offer['lead'] ) ) wp_die( esc_html__( 'This offer is not available to your account.', 'skelstem' ), '', [ 'response' => 403 ] );
        if ( $this->offer_is_archived( $id ) ) wp_die( esc_html__( 'Archived offers are read-only. Restore the offer with a reason before updating it.', 'skelstem' ), '', [ 'response' => 403 ] );
        $m = $offer['meta']; $op = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) ); $note = sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) );
        if ( $op === 'status' ) {
            $next = sanitize_key( wp_unslash( $_POST['offer_status'] ?? '' ) );
            if ( ! self::can_transition_offer( $m['status'], $next ) ) $this->notice( 'That offer status change is not allowed.', 'error', [ 'offer_id' => $id ] );
            if ( in_array( $next, [ 'accepted', 'declined' ], true ) && ! current_user_can( 'bos_decide_offers' ) ) wp_die( esc_html__( 'Only an authorized manager can accept or decline offers.', 'skelstem' ), '', [ 'response' => 403 ] );
            if ( in_array( $next, [ 'declined', 'withdrawn' ], true ) && trim( $note ) === '' ) $this->notice( 'Add a short reason so this decision is recorded in the offer history.', 'error', [ 'offer_id' => $id ] );
            if ( $next === 'accepted' ) {
                $target = $this->valid_date( wp_unslash( $_POST['target_close'] ?? '' ) );
                $next_action = sanitize_text_field( wp_unslash( $_POST['initial_next_action'] ?? '' ) );
                $next_action_due = $this->valid_date( wp_unslash( $_POST['initial_next_action_due'] ?? '' ), false );
                $owner_id = absint( $_POST['initial_owner_id'] ?? 0 ) ?: (int) get_post_meta( $offer['lead']->ID, 'skelstem_lead_owner', true );
                if ( $target === false || $next_action_due === false || trim( $next_action ) === '' || trim( $note ) === '' || ! $owner_id ) $this->notice( 'Add the decision note, responsible staff member, next action and due date before accepting.', 'error', [ 'offer_id' => $id ] );
                if ( ! user_can( $owner_id, 'bos_view_deals' ) || ! Permission::can_for_user( $owner_id, 'bos_view_leads', $offer['lead'] ) ) $this->notice( 'Choose a responsible staff member who can access this lead.', 'error', [ 'offer_id' => $id ] );
                $this->accept_offer( $offer, $target, $note, ! empty( $_POST['accept_counter'] ), ! empty( $_POST['override_conflict'] ), $next_action, $next_action_due, $owner_id );
            }
            $extra = [];
            if ( in_array( $next, [ 'counter_received', 'counter_sent' ], true ) ) {
                $amount = filter_var( sanitize_text_field( wp_unslash( $_POST['counter_amount'] ?? '' ) ), FILTER_VALIDATE_FLOAT );
                $counter_terms = sanitize_textarea_field( wp_unslash( $_POST['counter_terms'] ?? '' ) );
                if ( $amount === false || $amount <= 0 || trim( $note ) === '' || trim( $counter_terms ) === '' || strlen( $counter_terms ) > 4000 ) $this->notice( 'Enter a valid counter-offer amount, terms and note.', 'error', [ 'offer_id' => $id ] );
                update_post_meta( $id, 'bos_offer_counter_amount', number_format( (float) $amount, 2, '.', '' ) ); update_post_meta( $id, 'bos_offer_counter_note', $note ); update_post_meta( $id, 'bos_offer_counter_direction', $next === 'counter_sent' ? 'sent' : 'received' );
                update_post_meta( $id, 'bos_offer_counter_terms', $counter_terms );
                $extra = [ 'counter_amount' => number_format( (float) $amount, 2, '.', '' ), 'counter_direction' => $next === 'counter_sent' ? 'sent' : 'received', 'counter_terms' => $counter_terms ];
            }
            update_post_meta( $id, 'bos_offer_status', $next ); $this->snapshot( $id, 'Status changed to ' . ( self::offer_statuses()[ $next ] ?? $next ), $note, $extra );
            $message = 'Offer status changed to ' . self::offer_statuses()[ $next ] . '.';
            $this->activity( $offer['lead']->ID, $message . ( $note ? ' ' . $note : '' ) ); $this->notify_users( $offer['lead'], $id, 'offer', 'Offer updated for ' . $offer['lead']->post_title . '.' );
            $this->redirect( [ 'offer_id' => $id, 'bos_notice' => rawurlencode( 'Offer updated.' ) ] );
        }
        if ( $op === 'terms' && in_array( $m['status'], [ 'draft', 'submitted', 'counter_received', 'counter_sent' ], true ) ) {
            $amount = filter_var( sanitize_text_field( wp_unslash( $_POST['amount'] ?? '' ) ), FILTER_VALIDATE_FLOAT ); $expires = $this->valid_date( wp_unslash( $_POST['expires_on'] ?? '' ) ); $terms = sanitize_textarea_field( wp_unslash( $_POST['terms'] ?? '' ) );
            if ( $amount === false || $amount <= 0 || $expires === false || strlen( $terms ) > 4000 || trim( $note ) === '' ) $this->notice( 'Enter a valid amount, expiry and terms, with a short revision note.', 'error', [ 'offer_id' => $id ] );
            update_post_meta( $id, 'bos_offer_amount', number_format( (float) $amount, 2, '.', '' ) ); update_post_meta( $id, 'bos_offer_expires_on', $expires ); update_post_meta( $id, 'bos_offer_terms', $terms );
            $reset_to_draft = $m['status'] !== 'draft';
            if ( $reset_to_draft ) {
                update_post_meta( $id, 'bos_offer_status', 'draft' );
                update_post_meta( $id, 'bos_offer_counter_amount', '' ); update_post_meta( $id, 'bos_offer_counter_note', '' ); update_post_meta( $id, 'bos_offer_counter_terms', '' ); update_post_meta( $id, 'bos_offer_counter_direction', '' );
            }
            $revision_note = 'Offer terms revised' . ( $reset_to_draft ? '; previous submission and counter were superseded, so the revised offer returned to Draft.' : '.' );
            $this->snapshot( $id, $revision_note, $note, [ 'previous_status' => $m['status'] ] ); $this->activity( $offer['lead']->ID, $revision_note . ' ' . $m['currency'] . ' ' . number_format_i18n( $amount ) . '. ' . $note );
            $this->notify_users( $offer['lead'], $id, 'offer', 'Offer terms changed for ' . $offer['lead']->post_title . '.' ); $this->redirect( [ 'offer_id' => $id, 'bos_notice' => rawurlencode( 'Offer revision recorded.' ) ] );
        }
        $this->notice( 'That update is not available for this offer.', 'error', [ 'offer_id' => $id ] );
    }

    public function archive_offer() {
        $id = absint( $_POST['offer_id'] ?? 0 ); check_admin_referer( 'bos_offer_archive_' . $id );
        $offer = $this->offer( $id );
        if ( ! $offer || ! current_user_can( 'bos_archive_offers' ) || ! $this->can_manage( $offer['lead'] ) ) wp_die( esc_html__( 'Only a manager with access to this lead can archive offers.', 'skelstem' ), '', [ 'response' => 403 ] );
        if ( $this->offer_is_archived( $id ) ) $this->notice( 'This offer is already archived.', 'error', [ 'view' => 'archived', 'offer_id' => $id ] );
        $reason = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) );
        if ( trim( $reason ) === '' || strlen( $reason ) > 1500 ) $this->notice( 'Add a reason of up to 1,500 characters before archiving.', 'error', [ 'offer_id' => $id ] );
        update_post_meta( $id, 'bos_offer_archived_at', current_time( 'mysql' ) );
        update_post_meta( $id, 'bos_offer_archived_by', get_current_user_id() );
        update_post_meta( $id, 'bos_offer_archive_reason', $reason );
        $this->snapshot( $id, 'Offer archived', $reason );
        $this->activity( $offer['lead']->ID, 'Offer #' . $id . ' archived: ' . $reason );
        $this->redirect( [ 'view' => 'archived', 'offer_id' => $id, 'bos_notice' => rawurlencode( 'Offer archived. Its negotiation history and any linked deal have been retained.' ) ] );
    }

    public function restore_offer() {
        $id = absint( $_POST['offer_id'] ?? 0 ); check_admin_referer( 'bos_offer_restore_' . $id );
        $offer = $this->offer( $id );
        if ( ! $offer || ! current_user_can( 'bos_archive_offers' ) || ! $this->can_manage( $offer['lead'] ) ) wp_die( esc_html__( 'Only a manager with access to this lead can restore offers.', 'skelstem' ), '', [ 'response' => 403 ] );
        if ( ! $this->offer_is_archived( $id ) ) $this->notice( 'This offer is not archived.', 'error', [ 'offer_id' => $id ] );
        $reason = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) );
        if ( trim( $reason ) === '' || strlen( $reason ) > 1500 ) $this->notice( 'Add a reason of up to 1,500 characters before restoring.', 'error', [ 'view' => 'archived', 'offer_id' => $id ] );
        $property = get_post( (int) $offer['meta']['property_id'] );
        if ( ! $property || $property->post_type !== Property_Catalog::POST_TYPE ) $this->notice( 'The linked property is no longer available. Resolve that record before restoring this offer.', 'error', [ 'view' => 'archived', 'offer_id' => $id ] );
        $deal_ids = get_posts( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => [ [ 'key' => 'bos_deal_offer_id', 'value' => $id ] ] ] );
        if ( $offer['meta']['status'] === 'accepted' ) {
            $linked_deal = $deal_ids ? get_post( (int) $deal_ids[0] ) : null;
            if ( ! $linked_deal || (int) get_post_meta( $linked_deal->ID, 'bos_deal_lead_id', true ) !== (int) $offer['lead']->ID || (int) get_post_meta( $linked_deal->ID, 'bos_deal_property_id', true ) !== (int) $property->ID ) $this->notice( 'This accepted offer does not have a valid linked deal for the same lead and property. An administrator must resolve the transaction record before restoring it.', 'error', [ 'view' => 'archived', 'offer_id' => $id ] );
        } elseif ( in_array( Property_Catalog::meta( $property->ID, 'availability' ), [ 'unavailable', 'rented', 'sold', 'withdrawn' ], true ) ) {
            $this->notice( 'The linked property is no longer available for an unaccepted offer. Update the property state before restoring this offer.', 'error', [ 'view' => 'archived', 'offer_id' => $id ] );
        }
        delete_post_meta( $id, 'bos_offer_archived_at' );
        $this->snapshot( $id, 'Offer restored', $reason );
        $this->activity( $offer['lead']->ID, 'Offer #' . $id . ' restored: ' . $reason );
        $this->redirect( [ 'view' => 'offers', 'offer_id' => $id, 'bos_notice' => rawurlencode( 'Offer restored to the active offers queue.' ) ] );
    }

    public function delete_offer() {
        $id = absint( $_POST['offer_id'] ?? 0 ); check_admin_referer( 'bos_offer_delete_' . $id );
        if ( ! current_user_can( 'bos_delete_offers' ) ) wp_die( esc_html__( 'Only an administrator can permanently delete an offer.', 'skelstem' ), '', [ 'response' => 403 ] );
        $offer = $this->offer( $id );
        if ( ! $offer ) wp_die( esc_html__( 'This offer could not be found.', 'skelstem' ), '', [ 'response' => 404 ] );
        $reason = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) );
        if ( empty( $_POST['confirm_delete'] ) || sanitize_text_field( wp_unslash( $_POST['confirm_delete'] ) ) !== 'DELETE' || trim( $reason ) === '' || strlen( $reason ) > 1500 ) $this->notice( 'Type DELETE and provide a reason before permanent deletion.', 'error', [ 'offer_id' => $id ] );
        global $wpdb;
        $property_id = (int) $offer['meta']['property_id']; $lock = 'bos_accept_property_' . $property_id;
        $locked_at = (int) get_option( $lock, 0 ); if ( $locked_at && time() - $locked_at > 120 ) delete_option( $lock );
        if ( ! add_option( $lock, time(), '', false ) ) $this->notice( 'Another offer decision is being processed for this property. Refresh and try again.', 'error', [ 'offer_id' => $id ] );
        $tables = [ $wpdb->posts, $wpdb->postmeta, $wpdb->comments, $wpdb->commentmeta, $wpdb->term_relationships, $wpdb->term_taxonomy ];
        foreach ( $tables as $table ) { $table_status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ) ); if ( ! $table_status || strtolower( (string) $table_status->Engine ) !== 'innodb' ) { delete_option( $lock ); $this->notice( 'Permanent deletion is disabled because the WordPress records it would touch do not all support an atomic audit-and-delete transaction.', 'error', [ 'offer_id' => $id ] ); } }
        if ( $wpdb->query( 'START TRANSACTION' ) === false ) { delete_option( $lock ); $this->notice( 'The database could not start a safe deletion transaction. No offer data was changed.', 'error', [ 'offer_id' => $id ] ); }
        $abort = function ( $message, $args = [] ) use ( $wpdb, $lock ) { $wpdb->query( 'ROLLBACK' ); delete_option( $lock ); $this->notice( $message, 'error', $args ); };
        $locked_post = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_type FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $id ) );
        if ( ! $locked_post || $locked_post->post_type !== self::POST_TYPE ) $abort( 'The offer changed or disappeared before deletion. No data was deleted.' );
        $wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d FOR UPDATE", $id ) );
        clean_post_cache( $id ); wp_cache_delete( $id, 'post_meta' );
        $offer = $this->offer( $id );
        if ( ! $offer || ! current_user_can( 'bos_delete_offers' ) ) $abort( 'The offer is no longer available to this administrator. No data was deleted.' );
        if ( (int) $offer['meta']['property_id'] !== $property_id || $offer['meta']['status'] === 'accepted' ) $abort( 'The offer state changed and is no longer eligible for deletion. No data was deleted.', [ 'offer_id' => $id ] );
        $deal_ids = get_posts( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => [ [ 'key' => 'bos_deal_offer_id', 'value' => $id ] ] ] );
        if ( $deal_ids || get_post_meta( $id, 'bos_offer_deal_id', true ) ) $abort( 'A deal is now linked to this offer. Permanent deletion is blocked; no related records were changed.', [ 'offer_id' => $id ] );
        $actor = wp_get_current_user(); $property = get_post( $property_id ); $deleted_at = current_time( 'mysql' );
        $snapshot = [ 'offer_id' => $id, 'offer_title' => $offer['post']->post_title, 'lead_id' => (int) $offer['lead']->ID, 'lead_name' => $offer['lead']->post_title, 'property_id' => $property_id, 'property_name' => $property ? $property->post_title : 'Property unavailable', 'actor_id' => (int) $actor->ID, 'actor_name' => $actor->display_name, 'deleted_at' => $deleted_at, 'reason' => $reason, 'offer' => $offer['meta'], 'archive' => [ 'at' => get_post_meta( $id, 'bos_offer_archived_at', true ), 'by' => get_post_meta( $id, 'bos_offer_archived_by', true ), 'reason' => get_post_meta( $id, 'bos_offer_archive_reason', true ) ] ];
        $manager_ids = [];
        foreach ( Notifications::managers() as $user_id ) if ( $user_id !== (int) $actor->ID && Permission::can_for_user( $user_id, 'bos_view_deals', $offer['lead'] ) && Permission::can_for_user( $user_id, 'bos_view_leads', $offer['lead'] ) ) $manager_ids[] = $user_id;
        $message = sprintf( 'Offer #%d permanently deleted for %s by %s at %s. Reason: %s', $id, wp_html_excerpt( $snapshot['property_name'], 72, '…' ), wp_html_excerpt( $actor->display_name, 32, '…' ), $deleted_at, wp_html_excerpt( $reason, 64, '…' ) );
        $encoded_snapshot = wp_json_encode( $snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
        if ( ! $encoded_snapshot ) $abort( 'The offer snapshot could not be encoded. The offer was not deleted.', [ 'offer_id' => $id ] );
        $audit_id = wp_insert_post( [ 'post_type' => self::AUDIT_POST_TYPE, 'post_status' => 'publish', 'post_author' => $actor->ID, 'post_title' => sprintf( 'Deleted offer #%d — %s', $id, $snapshot['property_name'] ), 'post_content' => $encoded_snapshot ], true );
        if ( is_wp_error( $audit_id ) || ! $audit_id ) $abort( 'A durable deletion audit record could not be created, so the offer was not deleted.', [ 'offer_id' => $id ] );
        update_post_meta( $audit_id, 'bos_offer_audit_event', 'permanent_deletion' );
        update_post_meta( $audit_id, 'bos_offer_audit_lead_id', (int) $offer['lead']->ID );
        update_post_meta( $audit_id, 'bos_offer_audit_snapshot', $snapshot );
        update_post_meta( $audit_id, 'bos_offer_audit_notification_status', $manager_ids ? 'pending' : 'no_recipients' );
        update_post_meta( $audit_id, 'bos_offer_audit_notification_users', $manager_ids );
        update_post_meta( $audit_id, 'bos_offer_audit_notification_message', $message );
        $wpdb->last_error = ''; $stored_content = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s", $audit_id, self::AUDIT_POST_TYPE ) );
        $stored_snapshot = get_post_meta( $audit_id, 'bos_offer_audit_snapshot', true ); $stored_recipients = array_map( 'intval', (array) get_post_meta( $audit_id, 'bos_offer_audit_notification_users', true ) );
        $expected_recipients = array_map( 'intval', $manager_ids ); $expected_notification_status = $manager_ids ? 'pending' : 'no_recipients';
        if ( $wpdb->last_error || ! is_string( $stored_content ) || ! hash_equals( $encoded_snapshot, $stored_content ) || get_post_meta( $audit_id, 'bos_offer_audit_event', true ) !== 'permanent_deletion' || ! is_array( $stored_snapshot ) || (int) ( $stored_snapshot['offer_id'] ?? 0 ) !== $id || $stored_recipients !== $expected_recipients || get_post_meta( $audit_id, 'bos_offer_audit_notification_status', true ) !== $expected_notification_status || get_post_meta( $audit_id, 'bos_offer_audit_notification_message', true ) !== $message ) $abort( 'The deletion audit snapshot or notification record could not be verified in storage. The offer was not deleted.', [ 'offer_id' => $id ] );
        $deleted_post = wp_delete_post( $id, true ); $wpdb->last_error = ''; $remaining_offer = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $id ) );
        if ( ! $deleted_post || $wpdb->last_error || $remaining_offer !== null ) $abort( 'WordPress could not remove the eligible offer. The audit and offer changes were rolled back.', [ 'offer_id' => $id ] );
        if ( $wpdb->query( 'COMMIT' ) === false ) { $wpdb->query( 'ROLLBACK' ); delete_option( $lock ); clean_post_cache( $id ); $this->notice( 'The database could not commit the deletion transaction. Check the offer and audit records before retrying.', 'error' ); }
        delete_option( $lock ); clean_post_cache( $id );
        if ( $manager_ids ) { $this->retry_offer_deletion_notifications( (int) $audit_id ); if ( get_post_meta( $audit_id, 'bos_offer_audit_notification_status', true ) === 'pending' && ! wp_next_scheduled( 'bos_retry_offer_deletion_notifications', [ (int) $audit_id ] ) ) wp_schedule_single_event( time() + 300, 'bos_retry_offer_deletion_notifications', [ (int) $audit_id ] ); }
        $this->activity( $offer['lead']->ID, 'Offer #' . $id . ' permanently deleted by ' . $actor->display_name . ': ' . $reason );
        $this->redirect( [ 'view' => 'offers', 'bos_notice' => rawurlencode( 'Offer permanently deleted. Its terms, negotiation history, actor, time and reason remain in the protected deletion audit.' ) ] );
    }

    public function retry_offer_deletion_notifications_admin() {
        $audit_id = absint( $_POST['audit_id'] ?? 0 ); check_admin_referer( 'bos_offer_retry_notifications_' . $audit_id );
        if ( ! current_user_can( 'bos_delete_offers' ) ) wp_die( esc_html__( 'Only an administrator can retry deletion notifications.', 'skelstem' ), '', [ 'response' => 403 ] );
        $this->retry_offer_deletion_notifications( $audit_id );
        $this->redirect( [ 'view' => 'deletions', 'bos_notice' => rawurlencode( 'The deletion notification was checked and queued for retry if delivery is still pending.' ) ] );
    }

    public function retry_offer_deletion_notifications( $audit_id ) {
        $audit = get_post( absint( $audit_id ) );
        if ( ! $audit || $audit->post_type !== self::AUDIT_POST_TYPE || get_post_meta( $audit->ID, 'bos_offer_audit_event', true ) !== 'permanent_deletion' ) return false;
        $status = get_post_meta( $audit->ID, 'bos_offer_audit_notification_status', true );
        if ( in_array( $status, [ 'delivered', 'no_recipients' ], true ) ) return true;
        $lead_id = (int) get_post_meta( $audit->ID, 'bos_offer_audit_lead_id', true ); $lead = get_post( $lead_id );
        if ( ! $lead || $lead->post_type !== 'skelstem_lead' ) { update_post_meta( $audit->ID, 'bos_offer_audit_notification_status', 'failed' ); update_post_meta( $audit->ID, 'bos_offer_audit_notification_error', 'The lead record is unavailable; no notification was sent.' ); return false; }
        $saved_users = array_map( 'intval', (array) get_post_meta( $audit->ID, 'bos_offer_audit_notification_users', true ) );
        $manager_ids = [];
        foreach ( array_intersect( $saved_users, Notifications::managers() ) as $user_id ) if ( Permission::can_for_user( $user_id, 'bos_view_deals', $lead ) && Permission::can_for_user( $user_id, 'bos_view_leads', $lead ) ) $manager_ids[] = (int) $user_id;
        if ( ! $manager_ids ) { update_post_meta( $audit->ID, 'bos_offer_audit_notification_status', 'no_recipients' ); update_post_meta( $audit->ID, 'bos_offer_audit_notification_error', 'No manager currently has permission to view this lead.' ); wp_clear_scheduled_hook( 'bos_retry_offer_deletion_notifications', [ (int) $audit->ID ] ); return true; }
        $attempts = (int) get_post_meta( $audit->ID, 'bos_offer_audit_notification_attempts', true ) + 1;
        update_post_meta( $audit->ID, 'bos_offer_audit_notification_status', 'pending' ); update_post_meta( $audit->ID, 'bos_offer_audit_notification_attempts', $attempts ); update_post_meta( $audit->ID, 'bos_offer_audit_notification_last_attempt', current_time( 'mysql' ) );
        $message = (string) get_post_meta( $audit->ID, 'bos_offer_audit_notification_message', true );
        $delivered = Notifications::push( $manager_ids, 'offer.deleted', $message, $lead_id, 'lead', true, 'bos_offer_deleted_' . $audit->ID );
        update_post_meta( $audit->ID, 'bos_offer_audit_notification_delivered_count', (int) $delivered );
        if ( $delivered >= count( $manager_ids ) ) { update_post_meta( $audit->ID, 'bos_offer_audit_notification_status', 'delivered' ); update_post_meta( $audit->ID, 'bos_offer_audit_notification_sent_at', current_time( 'mysql' ) ); delete_post_meta( $audit->ID, 'bos_offer_audit_notification_error' ); wp_clear_scheduled_hook( 'bos_retry_offer_deletion_notifications', [ (int) $audit->ID ] ); return true; }
        update_post_meta( $audit->ID, 'bos_offer_audit_notification_error', sprintf( 'Notification creation incomplete (%d of %d authorized managers); retry %d is pending.', (int) $delivered, count( $manager_ids ), $attempts ) );
        if ( ! wp_next_scheduled( 'bos_retry_offer_deletion_notifications', [ (int) $audit->ID ] ) ) wp_schedule_single_event( time() + min( 3600, 300 * $attempts ), 'bos_retry_offer_deletion_notifications', [ (int) $audit->ID ] );
        return false;
    }

    public function update_deal() {
        $id = absint( $_POST['deal_id'] ?? 0 ); check_admin_referer( 'bos_deal_update_' . $id );
        $deal = $this->deal( $id ); if ( ! $deal || ! $this->can_manage( $deal['lead'] ) ) wp_die( esc_html__( 'This deal is not available to your account.', 'skelstem' ), '', [ 'response' => 403 ] );
        $m = $deal['meta']; $op = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) ); $note = sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) );
        if ( $op === 'reopen' ) {
            if ( ! current_user_can( 'bos_close_deals' ) ) wp_die( esc_html__( 'Only an authorized manager can reopen a closed deal.', 'skelstem' ), '', [ 'response' => 403 ] );
            if ( ! in_array( $m['status'], [ 'completed', 'cancelled' ], true ) || trim( $note ) === '' ) $this->notice( 'Add a reason to reopen this completed or cancelled deal.', 'error', [ 'deal_id' => $id ] );
            $active = get_posts( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1, 'post__not_in' => [ $id ], 'meta_query' => [ [ 'key' => 'bos_deal_property_id', 'value' => (int) $m['property_id'] ], [ 'key' => 'bos_deal_status', 'value' => 'active' ] ] ] );
            if ( $active && ( ! current_user_can( 'bos_override_deal_conflicts' ) || empty( $_POST['override_conflict'] ) ) ) $this->notice( 'Another active deal now exists for this property. An authorized manager must explicitly review the conflict, confirm the override and record a reason.', 'error', [ 'deal_id' => $id ] );
            update_post_meta( $id, 'bos_deal_status', 'active' ); update_post_meta( $id, 'bos_deal_closed_at', '' ); update_post_meta( $id, 'bos_deal_progress_note', $note );
            if ( $m['status'] === 'completed' && $m['property_status_before'] && $m['property_status_on_complete'] ) { $property = get_post( (int) $m['property_id'] ); if ( $property && Property_Catalog::meta( $property->ID, 'availability' ) === $m['property_status_on_complete'] ) update_post_meta( $property->ID, 'skelstem_property_availability', $m['property_status_before'] ); }
            $this->deal_event( $id, 'Deal reopened from ' . $m['status'] . ': ' . $note ); $this->activity( $deal['lead']->ID, 'Deal reopened from ' . $m['status'] . ': ' . $note );
            $this->notify_users( $deal['lead'], $id, 'deal', 'A deal was reopened for ' . $deal['lead']->post_title . '.' ); $this->redirect( [ 'deal_id' => $id, 'bos_notice' => rawurlencode( 'Deal reopened and logged.' ) ] );
        }
        if ( $m['status'] !== 'active' ) $this->notice( 'Completed or cancelled deals are read-only. An authorized manager can reopen with a reason.', 'error', [ 'deal_id' => $id ] );
        if ( $op === 'terms' ) {
            if ( ! current_user_can( 'bos_close_deals' ) ) wp_die( esc_html__( 'Only an authorized manager can revise agreed deal terms.', 'skelstem' ), '', [ 'response' => 403 ] );
            $amount = filter_var( sanitize_text_field( wp_unslash( $_POST['agreed_amount'] ?? '' ) ), FILTER_VALIDATE_FLOAT ); $terms = sanitize_textarea_field( wp_unslash( $_POST['agreed_terms'] ?? '' ) );
            if ( $amount === false || $amount <= 0 || strlen( $terms ) > 4000 || trim( $note ) === '' ) $this->notice( 'Enter valid agreed terms and a reason for the correction.', 'error', [ 'deal_id' => $id ] );
            update_post_meta( $id, 'bos_deal_agreed_amount', number_format( (float) $amount, 2, '.', '' ) ); update_post_meta( $id, 'bos_deal_agreed_terms', $terms ); update_post_meta( $id, 'bos_deal_progress_note', $note );
            $this->deal_event( $id, 'Agreed terms corrected: ' . $note ); $this->activity( $deal['lead']->ID, 'Agreed deal terms revised to ' . $m['currency'] . ' ' . number_format_i18n( $amount ) . ': ' . $note );
            $this->notify_users( $deal['lead'], $id, 'deal', 'Agreed deal terms changed for ' . $deal['lead']->post_title . '.' ); $this->redirect( [ 'deal_id' => $id, 'bos_notice' => rawurlencode( 'Agreed terms correction recorded.' ) ] );
        }
        if ( $op === 'progress' ) {
            $milestone = sanitize_key( wp_unslash( $_POST['milestone'] ?? '' ) ); $target = $this->valid_date( wp_unslash( $_POST['target_close'] ?? '' ) ); $due = $this->valid_date( wp_unslash( $_POST['next_action_due'] ?? '' ) );
            $next_action = sanitize_text_field( wp_unslash( $_POST['next_action'] ?? '' ) ); $owner_id = absint( $_POST['owner_id'] ?? $m['owner_id'] );
            if ( ! isset( self::milestones()[ $milestone ] ) || $target === false || $due === false || $due === '' || trim( $next_action ) === '' || trim( $note ) === '' || strlen( $next_action ) > 250 ) $this->notice( 'Choose a milestone, next action, due date and add a progress note.', 'error', [ 'deal_id' => $id ] );
            if ( $owner_id !== (int) $m['owner_id'] && ! current_user_can( 'bos_assign_deal_owners' ) ) wp_die( esc_html__( 'Only a manager can reassign deal ownership.', 'skelstem' ), '', [ 'response' => 403 ] );
            if ( $owner_id && ( ! user_can( $owner_id, 'bos_view_deals' ) || ! Permission::can_for_user( $owner_id, 'bos_view_leads', $deal['lead'] ) ) ) $this->notice( 'Choose a staff member who can access this lead and its deals.', 'error', [ 'deal_id' => $id ] );
            $owner = $m['owner_id']; $changed = $milestone !== $m['milestone'];
            update_post_meta( $id, 'bos_deal_milestone', $milestone ); update_post_meta( $id, 'bos_deal_target_close', $target ); update_post_meta( $id, 'bos_deal_next_action', $next_action ); update_post_meta( $id, 'bos_deal_next_action_due', $due ); update_post_meta( $id, 'bos_deal_owner_id', $owner_id ); update_post_meta( $id, 'bos_deal_progress_note', $note );
            $this->deal_event( $id, $note, $milestone );
            $message = 'Deal updated' . ( $changed ? ' — milestone: ' . self::milestones()[ $milestone ] : '' ) . '. ' . $note;
            $this->activity( $deal['lead']->ID, $message ); $this->notify_users( $deal['lead'], $id, 'deal', 'Deal progress updated for ' . $deal['lead']->post_title . '.', [ $owner_id ] );
            if ( $owner_id && $owner_id !== (int) $owner && $owner_id !== get_current_user_id() ) Notifications::push( [ $owner_id ], 'deal.updated', 'A deal has been assigned to you for ' . $deal['lead']->post_title . '.', $id, 'deal' );
            $this->redirect( [ 'deal_id' => $id, 'bos_notice' => rawurlencode( 'Deal progress saved.' ) ] );
        }
        if ( $op === 'close' ) {
            if ( ! current_user_can( 'bos_close_deals' ) ) wp_die( esc_html__( 'Only an authorized manager can complete or cancel a deal.', 'skelstem' ), '', [ 'response' => 403 ] );
            $status = sanitize_key( wp_unslash( $_POST['deal_status'] ?? '' ) );
            if ( ! in_array( $status, [ 'completed', 'cancelled' ], true ) || trim( $note ) === '' ) $this->notice( 'Choose Completed or Cancelled and provide a reason.', 'error', [ 'deal_id' => $id ] );
            update_post_meta( $id, 'bos_deal_status', $status ); update_post_meta( $id, 'bos_deal_closed_at', current_time( 'mysql' ) ); update_post_meta( $id, 'bos_deal_cancel_reason', $status === 'cancelled' ? $note : '' ); update_post_meta( $id, 'bos_deal_progress_note', $note );
            if ( $status === 'completed' ) { $property = get_post( (int) $m['property_id'] ); $offer = get_post( (int) $m['offer_id'] ); if ( $property && $offer && $property->post_type === Property_Catalog::POST_TYPE ) { $before = Property_Catalog::meta( $property->ID, 'availability' ); $offer_type = get_post_meta( $offer->ID, 'bos_offer_offer_type', true ); $closed_status = $offer_type === 'purchase' ? 'sold' : 'rented'; update_post_meta( $id, 'bos_deal_property_status_before', $before ); update_post_meta( $id, 'bos_deal_property_status_on_complete', $closed_status ); update_post_meta( $property->ID, 'skelstem_property_availability', $closed_status ); } }
            $this->deal_event( $id, $note ); $label = self::deal_statuses()[ $status ];
            $this->activity( $deal['lead']->ID, 'Deal ' . strtolower( $label ) . ': ' . $note ); $this->notify_users( $deal['lead'], $id, 'deal', 'Deal marked ' . strtolower( $label ) . ' for ' . $deal['lead']->post_title . '.' );
            $this->redirect( [ 'deal_id' => $id, 'bos_notice' => rawurlencode( 'Deal marked ' . strtolower( $label ) . '.' ) ] );
        }
        $this->notice( 'That deal update is not available.', 'error', [ 'deal_id' => $id ] );
    }

    private function rows( $post_type ) {
        $posts = get_posts( [ 'post_type' => $post_type, 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'modified', 'order' => 'DESC' ] ); $rows = [];
        foreach ( $posts as $post ) {
            $meta = $post_type === self::POST_TYPE ? self::offer_meta( $post->ID ) : self::deal_meta( $post->ID ); $lead = get_post( (int) $meta['lead_id'] );
            $is_archived = $post_type === self::POST_TYPE && $this->offer_is_archived( $post->ID );
            if ( $this->can_view( $lead ) && ( ! $is_archived || current_user_can( 'bos_archive_offers' ) ) ) $rows[] = [ 'post' => $post, 'lead' => $lead, 'meta' => $meta, 'archived' => $is_archived ];
        }
        if ( $post_type === self::DEAL_POST_TYPE ) usort( $rows, static function ( $a, $b ) { $aa = $a['meta']; $bb = $b['meta']; if ( $aa['status'] !== $bb['status'] ) return $aa['status'] === 'active' ? -1 : 1; return strcmp( $aa['next_action_due'] ?: '9999-12-31', $bb['next_action_due'] ?: '9999-12-31' ); } );
        return $rows;
    }

    private function leads_for_user() {
        $posts = get_posts( [ 'post_type' => 'skelstem_lead', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'date', 'order' => 'DESC' ] );
        return array_values( array_filter( $posts, function ( $lead ) { return $this->can_manage( $lead ); } ) );
    }
    private function properties() { return get_posts( [ 'post_type' => Property_Catalog::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ] ); }
    private function money( $amount, $currency ) { $symbols = [ 'NGN' => '₦', 'USD' => '$', 'GBP' => '£', 'EUR' => '€' ]; return ( $symbols[ $currency ] ?? $currency . ' ' ) . number_format_i18n( (float) $amount, 2 ); }
    private function offer_label( $meta ) {
        $label = self::offer_statuses()[ $meta['status'] ] ?? $meta['status'];
        if ( $meta['expires_on'] && $meta['expires_on'] < current_time( 'Y-m-d' ) && in_array( $meta['status'], [ 'submitted', 'counter_received', 'counter_sent' ], true ) ) return 'Expired · ' . $label;
        return $label;
    }

    private function render_tabs( $view ) {
        echo '<nav class="bos-deal-tabs" aria-label="Offers and deals">';
        foreach ( [ 'offers' => 'Offers', 'archived' => 'Archived offers', 'deletions' => 'Deletion audit', 'deals' => 'Deals' ] as $key => $label ) { if ( $key === 'archived' && ! current_user_can( 'bos_archive_offers' ) ) continue; if ( $key === 'deletions' && ! current_user_can( 'bos_delete_offers' ) ) continue; echo '<a class="button ' . ( $view === $key ? 'button-primary' : '' ) . '" href="' . esc_url( self::page_url( [ 'view' => $key ] ) ) . '">' . esc_html( $label ) . '</a>'; }
        echo '</nav>';
    }

    private function render_create_form( $leads, $properties, $selected ) {
        if ( ! current_user_can( 'bos_manage_deals' ) || ! $leads || ! $properties ) return;
        ?>
        <details class="bos-deal-create"><summary>Record an offer</summary><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bos_offer_create"><?php wp_nonce_field( 'bos_offer_create' ); ?><div class="bos-deal-form-grid">
            <label>Lead<select name="lead_id" required><option value="">Choose a lead</option><?php foreach ( $leads as $lead ) : ?><option value="<?php echo (int) $lead->ID; ?>" <?php selected( $selected, $lead->ID ); ?>><?php echo esc_html( $lead->post_title ); ?></option><?php endforeach; ?></select></label>
            <label>Property<select name="property_id" required><option value="">Choose a property</option><?php foreach ( $properties as $property ) : ?><option value="<?php echo (int) $property->ID; ?>"><?php echo esc_html( $property->post_title ); ?></option><?php endforeach; ?></select></label>
            <label>Offer type<select name="offer_type" required><option value="purchase">Purchase</option><option value="rent">Rental</option><option value="lease">Lease</option></select></label>
            <label>Currency<select name="currency"><?php foreach ( \SKELSTEM\Leads\Property_Catalog::currencies() as $code => $label ) : ?><option value="<?php echo esc_attr( $code ); ?>" <?php selected( \SKELSTEM\Leads\Property_Catalog::default_currency(), $code ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
            <label>Offer amount<input name="amount" type="number" min="0.01" step="0.01" required></label><label>Offer expires<input name="expires_on" type="date"></label>
            <label class="bos-deal-full">Terms or conditions<textarea name="terms" rows="3" maxlength="4000"></textarea></label></div><p><button class="button button-primary" type="submit">Save draft offer</button></p></form></details>
        <?php
    }

    private function render_offer_detail( $row ) {
        $id = (int) $row['post']->ID; $m = $row['meta']; $lead = $row['lead']; $property = get_post( (int) $m['property_id'] ); $status = $this->offer_label( $m ); $can_edit = $this->can_manage( $lead ); $archived = $this->offer_is_archived( $id );
        ?>
        <p><a href="<?php echo esc_url( self::page_url( [ 'view' => $archived ? 'archived' : 'offers' ] ) ); ?>">&larr; Back to <?php echo $archived ? 'archived offers' : 'offers'; ?></a></p><section class="bos-deal-detail-card"><header><div><p class="bos-eyebrow">OFFER RECORD</p><h2><?php echo esc_html( $lead->post_title ); ?></h2><p><?php echo esc_html( $property ? $property->post_title : 'Property unavailable' ); ?></p></div><span class="bos-deal-status"><?php echo esc_html( $archived ? 'Archived · ' . $status : $status ); ?></span></header>
        <?php if ( $archived ) : $archived_by = get_userdata( (int) get_post_meta( $id, 'bos_offer_archived_by', true ) ); ?><div class="notice notice-info inline"><p><strong>Archived <?php echo esc_html( get_post_meta( $id, 'bos_offer_archived_at', true ) ); ?></strong><?php echo $archived_by ? ' by ' . esc_html( $archived_by->display_name ) : ''; ?><br><?php echo esc_html( get_post_meta( $id, 'bos_offer_archive_reason', true ) ); ?></p></div><?php endif; ?>
        <?php if ( current_user_can( 'bos_decide_offers' ) && $property ) : $active_conflicts = get_posts( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1, 'meta_query' => [ [ 'key' => 'bos_deal_property_id', 'value' => (int) $property->ID ], [ 'key' => 'bos_deal_status', 'value' => 'active' ] ] ] ); if ( $active_conflicts || Property_Catalog::meta( $property->ID, 'availability' ) === 'under_offer' ) : ?><div class="notice notice-warning inline"><p><strong>Property conflict review required.</strong> This listing is already under offer or linked to an active deal. <?php foreach ( $active_conflicts as $conflict ) : $cm=self::deal_meta($conflict->ID); $cl=get_post((int)$cm['lead_id']); ?><a href="<?php echo esc_url( self::page_url( [ 'deal_id' => $conflict->ID ] ) ); ?>">Review active deal<?php echo $cl ? ' for ' . esc_html( $cl->post_title ) : ''; ?></a><?php endforeach; ?> Accepting another offer requires a manager override and a recorded reason.</p></div><?php endif; endif; ?>
        <div class="bos-deal-facts"><div><span>Current offer</span><strong><?php echo esc_html( $this->money( $m['amount'], $m['currency'] ) ); ?></strong></div><div><span>Offer type</span><strong><?php echo esc_html( ucfirst( $m['offer_type'] ) ); ?></strong></div><div><span>Expires</span><strong><?php echo esc_html( $m['expires_on'] ?: 'No expiry set' ); ?></strong></div><?php if ( $m['counter_amount'] !== '' ) : ?><div><span>Latest counter · <?php echo esc_html( $m['counter_direction'] ); ?></span><strong><?php echo esc_html( $this->money( $m['counter_amount'], $m['currency'] ) ); ?></strong></div><?php endif; ?><?php if ( $m['accepted_amount'] !== '' ) : ?><div><span>Agreed amount</span><strong><?php echo esc_html( $this->money( $m['accepted_amount'], $m['currency'] ) ); ?></strong></div><?php endif; ?></div>
        <?php if ( $m['terms'] ) : ?><div class="bos-deal-terms"><strong>Current terms</strong><p><?php echo nl2br( esc_html( $m['terms'] ) ); ?></p></div><?php endif; ?><p><a class="button" href="<?php echo esc_url( \SKELSTEM\Leads\Lead_View_Page::url( $lead->ID ) ); ?>">Open lead record</a><?php if ( ! empty( get_post_meta( $id, 'bos_offer_deal_id', true ) ) ) : ?> <a class="button button-primary" href="<?php echo esc_url( self::page_url( [ 'deal_id' => (int) get_post_meta( $id, 'bos_offer_deal_id', true ) ] ) ); ?>">Open linked deal</a><?php endif; ?></p></section>
        <?php if ( $can_edit && current_user_can( 'bos_archive_offers' ) && ! $archived ) : ?><section class="bos-deal-panel"><h2>Offer record actions</h2><p>Archiving removes this offer from the active queue while preserving its negotiation history and any linked deal.</p><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-deal-form"><input type="hidden" name="action" value="bos_offer_archive"><input type="hidden" name="offer_id" value="<?php echo $id; ?>"><?php wp_nonce_field( 'bos_offer_archive_' . $id ); ?><label class="bos-deal-full">Reason for archiving<textarea name="reason" required maxlength="1500" rows="2"></textarea></label><button class="button" type="submit">Archive offer</button></form></section><?php endif; ?>
        <?php if ( $can_edit && current_user_can( 'bos_archive_offers' ) && $archived ) : ?><section class="bos-deal-panel"><h2>Restore offer</h2><p>Restoring returns it to the active offer queue. Its archived history will remain recorded.</p><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-deal-form"><input type="hidden" name="action" value="bos_offer_restore"><input type="hidden" name="offer_id" value="<?php echo $id; ?>"><?php wp_nonce_field( 'bos_offer_restore_' . $id ); ?><label class="bos-deal-full">Reason for restoring<textarea name="reason" required maxlength="1500" rows="2"></textarea></label><button class="button button-primary" type="submit">Restore offer</button></form></section><?php endif; ?>
        <?php if ( current_user_can( 'bos_delete_offers' ) && $m['status'] !== 'accepted' && empty( get_post_meta( $id, 'bos_offer_deal_id', true ) ) && ! get_posts( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => [ [ 'key' => 'bos_deal_offer_id', 'value' => $id ] ] ] ) ) : ?><section class="bos-deal-panel"><h2>Permanent deletion</h2><p>This action cannot be undone. A separate audit record will preserve the offer terms, negotiation history, administrator, time and reason.</p><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-deal-form" onsubmit="return window.confirm('Permanently delete this offer? This cannot be undone.');"><input type="hidden" name="action" value="bos_offer_delete"><input type="hidden" name="offer_id" value="<?php echo $id; ?>"><?php wp_nonce_field( 'bos_offer_delete_' . $id ); ?><label>Type DELETE to confirm<input name="confirm_delete" required pattern="DELETE" autocomplete="off"></label><label class="bos-deal-full">Reason for permanent deletion<textarea name="reason" required maxlength="1500" rows="2"></textarea></label><button class="button button-link-delete" type="submit">Permanently delete offer</button></form></section><?php endif; ?>
        <?php if ( $can_edit && ! $archived && in_array( $m['status'], [ 'draft', 'submitted', 'counter_received', 'counter_sent' ], true ) ) : ?>
        <section class="bos-deal-panel"><h2>Revise offer</h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-deal-form"><input type="hidden" name="action" value="bos_offer_update"><input type="hidden" name="offer_id" value="<?php echo $id; ?>"><input type="hidden" name="operation" value="terms"><?php wp_nonce_field( 'bos_offer_update_' . $id ); ?><label>Amount<input type="number" name="amount" min="0.01" step="0.01" value="<?php echo esc_attr( $m['amount'] ); ?>" required></label><label>Expiry<input type="date" name="expires_on" value="<?php echo esc_attr( $m['expires_on'] ); ?>"></label><label class="bos-deal-full">Terms<textarea name="terms" rows="3" maxlength="4000"><?php echo esc_textarea( $m['terms'] ); ?></textarea></label><label class="bos-deal-full">Revision note<input name="note" required maxlength="1500"></label><button class="button" type="submit">Save new revision</button></form>
        <h2>Negotiation update</h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-deal-form"><input type="hidden" name="action" value="bos_offer_update"><input type="hidden" name="offer_id" value="<?php echo $id; ?>"><input type="hidden" name="operation" value="status"><?php wp_nonce_field( 'bos_offer_update_' . $id ); ?><label>Next status<select name="offer_status" required><?php foreach ( $this->visible_offer_transitions( $m['status'] ) as $next ) : ?><option value="<?php echo esc_attr( $next ); ?>"><?php echo esc_html( self::offer_statuses()[ $next ] ); ?></option><?php endforeach; ?></select></label><label class="bos-counter-field">Counter-offer amount<input type="number" min="0.01" step="0.01" name="counter_amount"></label><label class="bos-deal-full">Counter-offer terms<textarea name="counter_terms" rows="2" maxlength="4000"></textarea></label><?php if ( current_user_can( 'bos_decide_offers' ) ) : ?><label>Target closing date<input type="date" name="target_close"></label><label>First next action (required to accept)<input name="initial_next_action" maxlength="250" placeholder="e.g. Request due diligence documents"></label><label>First action due date (required to accept)<input type="date" name="initial_next_action_due"></label><label>Deal owner (required)<select name="initial_owner_id"><option value="">Choose responsible staff</option><?php foreach ( get_users( [ 'role__in' => [ 'administrator', 'skelstem_manager', 'skelstem_sales' ] ] ) as $user ) : if ( ! Permission::can_for_user( $user->ID, 'bos_view_leads', $lead ) ) continue; ?><option value="<?php echo (int) $user->ID; ?>" <?php selected( (int) get_post_meta( $lead->ID, 'skelstem_lead_owner', true ), $user->ID ); ?>><?php echo esc_html( $user->display_name ); ?></option><?php endforeach; ?></select></label><?php if ( current_user_can( 'bos_override_deal_conflicts' ) ) : ?><label class="bos-counter-field"><span>Conflict review</span><span><input type="checkbox" name="override_conflict" value="1"> Manager-approved override if another active deal exists; explain it below.</span></label><?php endif; ?><?php endif; ?><label class="bos-deal-full">Negotiation note<textarea name="note" rows="2" maxlength="1500" placeholder="Required for decisions and counter-offers"></textarea></label><?php if ( $m['counter_amount'] !== '' && current_user_can( 'bos_decide_offers' ) ) : ?><label class="bos-counter-field"><span>Agreed amount</span><span><input type="checkbox" name="accept_counter" value="1"<?php checked( in_array( $m['status'], [ 'counter_sent', 'counter_received' ], true ) ); ?>> Accept latest counter amount (<?php echo esc_html( $this->money( $m['counter_amount'], $m['currency'] ) ); ?>); otherwise the current offer amount is used.</span></label><?php endif; ?><button class="button button-primary" type="submit">Save negotiation update</button></form></section>
        <?php endif; ?>
        <section class="bos-deal-panel"><h2>Negotiation history</h2><?php $history = array_reverse( (array) $m['history'] ); if ( ! $history ) : ?><p>No revisions recorded.</p><?php else : ?><ol class="bos-deal-history"><?php foreach ( $history as $event ) : $actor = get_userdata( (int) ( $event['actor_id'] ?? 0 ) ); ?><li><strong><?php echo esc_html( $event['event'] ?? 'Offer update' ); ?></strong><span><?php echo esc_html( $event['at'] ?? '' ); ?> · <?php echo esc_html( $actor ? $actor->display_name : 'System' ); ?></span><p><?php echo esc_html( $this->money( $event['amount'] ?? 0, $event['currency'] ?? $m['currency'] ) ); ?><?php if ( ! empty( $event['counter_amount'] ) ) : ?> · Counter: <?php echo esc_html( $this->money( $event['counter_amount'], $m['currency'] ) ); ?> (<?php echo esc_html( $event['counter_direction'] ?? '' ); ?>)<?php endif; ?><?php if ( ! empty( $event['terms'] ) ) : ?><br><?php echo nl2br( esc_html( $event['terms'] ) ); ?><?php endif; ?><?php if ( ! empty( $event['counter_terms'] ) ) : ?><br>Counter terms: <?php echo nl2br( esc_html( $event['counter_terms'] ) ); ?><?php endif; ?><?php if ( ! empty( $event['note'] ) ) : ?><br><?php echo nl2br( esc_html( $event['note'] ) ); ?><?php endif; ?></p></li><?php endforeach; ?></ol><?php endif; ?></section>
        <?php
    }

    private function render_deal_detail( $row ) {
        $id = (int) $row['post']->ID; $m = $row['meta']; $lead = $row['lead']; $property = get_post( (int) $m['property_id'] ); $can_edit = $this->can_manage( $lead );
        ?>
        <p><a href="<?php echo esc_url( self::page_url( [ 'view' => 'deals' ] ) ); ?>">&larr; Back to deals</a></p><section class="bos-deal-detail-card"><header><div><p class="bos-eyebrow">DEAL TRACKER</p><h2><?php echo esc_html( $lead->post_title ); ?></h2><p><?php echo esc_html( $property ? $property->post_title : 'Property unavailable' ); ?></p></div><span class="bos-deal-status"><?php echo esc_html( self::deal_statuses()[ $m['status'] ] ?? 'Active' ); ?> · <?php echo esc_html( self::milestones()[ $m['milestone'] ] ?? $m['milestone'] ); ?></span></header><div class="bos-deal-facts"><div><span>Agreed amount</span><strong><?php echo esc_html( $this->money( $m['agreed_amount'], $m['currency'] ) ); ?></strong></div><div><span>Target close</span><strong><?php echo esc_html( $m['target_close'] ?: 'Not set' ); ?></strong></div><div><span>Responsible staff</span><strong><?php $owner = get_userdata( (int) $m['owner_id'] ); echo esc_html( $owner ? $owner->display_name : 'Unassigned' ); ?></strong></div><div><span>Next action</span><strong><?php echo esc_html( $m['next_action'] ?: 'Not set' ); ?></strong></div><div><span>Action due</span><strong><?php echo esc_html( $m['next_action_due'] ?: 'Not set' ); ?></strong></div><div><span>Current milestone</span><strong><?php echo esc_html( self::milestones()[ $m['milestone'] ] ?? '—' ); ?></strong></div></div>
        <p><a class="button" href="<?php echo esc_url( self::page_url( [ 'offer_id' => (int) $m['offer_id'] ] ) ); ?>">Open accepted offer and negotiation history</a> <a class="button" href="<?php echo esc_url( \SKELSTEM\Leads\Lead_View_Page::url( $lead->ID ) ); ?>">Open lead record</a></p><?php if ( $m['status'] === 'cancelled' ) : ?><p class="bos-deal-closed-note">Cancelled: <?php echo esc_html( $m['cancel_reason'] ); ?></p><?php elseif ( $m['status'] === 'completed' ) : ?><p class="bos-deal-closed-note">Completed <?php echo esc_html( $m['closed_at'] ? mysql2date( 'j M Y, H:i', $m['closed_at'] ) : '' ); ?>. Review the lead and update its outcome separately.</p><?php endif; ?></section>
        <?php if ( $can_edit && $m['status'] === 'active' ) : ?><section class="bos-deal-panel"><h2>Next steps and milestone</h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-deal-form"><input type="hidden" name="action" value="bos_deal_update"><input type="hidden" name="deal_id" value="<?php echo $id; ?>"><input type="hidden" name="operation" value="progress"><?php wp_nonce_field( 'bos_deal_update_' . $id ); ?><label>Current milestone<select name="milestone"><?php foreach ( self::milestones() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $m['milestone'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label><label>Target closing date<input type="date" name="target_close" value="<?php echo esc_attr( $m['target_close'] ); ?>"></label><label>Next action<input name="next_action" maxlength="250" required value="<?php echo esc_attr( $m['next_action'] ); ?>" placeholder="e.g. Send updated documents"></label><label>Action due date<input type="date" name="next_action_due" required value="<?php echo esc_attr( $m['next_action_due'] ); ?>"></label><?php if ( current_user_can( 'bos_assign_deal_owners' ) ) : ?><label>Responsible staff<select name="owner_id"><option value="0">Unassigned</option><?php foreach ( get_users( [ 'role__in' => [ 'administrator', 'skelstem_manager', 'skelstem_sales' ] ] ) as $user ) : if ( ! Permission::can_for_user( $user->ID, 'bos_view_leads', $lead ) ) continue; ?><option value="<?php echo (int) $user->ID; ?>" <?php selected( (int) $m['owner_id'], $user->ID ); ?>><?php echo esc_html( $user->display_name ); ?></option><?php endforeach; ?></select></label><?php else : ?><input type="hidden" name="owner_id" value="<?php echo (int) $m['owner_id']; ?>"><?php endif; ?><label class="bos-deal-full">Progress note<textarea name="note" required rows="3" maxlength="1500" placeholder="What changed, and what happens next?"></textarea></label><button class="button button-primary" type="submit">Save deal update</button></form>
        <?php if ( current_user_can( 'bos_close_deals' ) ) : ?><h2>Correct agreed terms</h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-deal-form"><input type="hidden" name="action" value="bos_deal_update"><input type="hidden" name="deal_id" value="<?php echo $id; ?>"><input type="hidden" name="operation" value="terms"><?php wp_nonce_field( 'bos_deal_update_' . $id ); ?><label>Agreed amount<input type="number" name="agreed_amount" min="0.01" step="0.01" value="<?php echo esc_attr( $m['agreed_amount'] ); ?>" required></label><label class="bos-deal-full">Agreed terms<textarea name="agreed_terms" maxlength="4000" rows="3"><?php echo esc_textarea( $m['agreed_terms'] ); ?></textarea></label><label class="bos-deal-full">Correction reason<textarea name="note" required maxlength="1500" rows="2"></textarea></label><button class="button" type="submit">Save audited correction</button></form><h2>Close deal</h2><p>Completing a purchase marks the property Sold; completing a rental or lease marks it Rented. Reopening can restore the previous availability if it has not been changed since.</p><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-deal-form"><input type="hidden" name="action" value="bos_deal_update"><input type="hidden" name="deal_id" value="<?php echo $id; ?>"><input type="hidden" name="operation" value="close"><?php wp_nonce_field( 'bos_deal_update_' . $id ); ?><label>Outcome<select name="deal_status"><option value="completed">Completed</option><option value="cancelled">Cancelled</option></select></label><label class="bos-deal-full">Reason or closing note<textarea name="note" required rows="2" maxlength="1500"></textarea></label><button class="button" type="submit">Close deal</button></form><?php endif; ?></section><?php endif; ?>
        <?php if ( current_user_can( 'bos_close_deals' ) && in_array( $m['status'], [ 'completed', 'cancelled' ], true ) ) : ?><section class="bos-deal-panel"><h2>Reopen deal</h2><p>Reopening preserves the prior completion or cancellation in the history.</p><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bos-deal-form"><input type="hidden" name="action" value="bos_deal_update"><input type="hidden" name="deal_id" value="<?php echo $id; ?>"><input type="hidden" name="operation" value="reopen"><?php wp_nonce_field( 'bos_deal_update_' . $id ); ?><label class="bos-deal-full">Reason for reopening<textarea name="note" required maxlength="1500" rows="2"></textarea></label><?php if ( current_user_can( 'bos_override_deal_conflicts' ) ) : ?><label class="bos-deal-full"><span><input type="checkbox" name="override_conflict" value="1"> Manager-reviewed override if another active deal exists for this property.</span></label><?php endif; ?><button class="button" type="submit">Reopen deal</button></form></section><?php endif; ?>
        <section class="bos-deal-panel"><h2>Deal history</h2><ol class="bos-deal-history"><?php foreach ( array_reverse( (array) $m['milestone_history'] ) as $event ) : $actor = get_userdata( (int) ( $event['actor_id'] ?? 0 ) ); ?><li><strong><?php echo esc_html( self::deal_statuses()[ $event['status'] ?? 'active' ] ?? 'Active' ); ?> · <?php echo esc_html( self::milestones()[ $event['milestone'] ?? '' ] ?? ( $event['milestone'] ?? '' ) ); ?></strong><span><?php echo esc_html( $event['at'] ?? '' ); ?> · <?php echo esc_html( $actor ? $actor->display_name : 'System' ); ?></span><p><?php if ( ! empty( $event['agreed_terms'] ) ) : ?>Agreed terms: <?php echo nl2br( esc_html( $event['agreed_terms'] ) ); ?><br><?php endif; ?><?php echo esc_html( $event['note'] ?? '' ); ?><?php if ( ! empty( $event['next_action'] ) ) : ?><br>Next: <?php echo esc_html( $event['next_action'] ); ?><?php endif; ?><?php if ( ! empty( $event['next_action_due'] ) ) : ?> · Due <?php echo esc_html( $event['next_action_due'] ); ?><?php endif; ?></p></li><?php endforeach; ?></ol></section>
        <?php
    }

    private function render_list( $rows, $view ) {
        if ( ! $rows ) : ?><section class="bos-empty-state"><h2><?php echo $view === 'deals' ? 'No deals yet' : ( $view === 'archived' ? 'No archived offers' : 'No offers recorded yet' ); ?></h2><p><?php echo $view === 'deals' ? 'Accepted offers create linked deal records here.' : ( $view === 'archived' ? 'Offers archived by your team will appear here.' : 'Record an offer against a lead and property to begin negotiation tracking.' ); ?></p></section><?php return; endif;
        ?><div class="bos-transaction-list"><?php foreach ( $rows as $row ) : $m = $row['meta']; $property = get_post( (int) $m['property_id'] ); $is_deal = $view === 'deals'; $url = self::page_url( [ $is_deal ? 'deal_id' : 'offer_id' => $row['post']->ID ] ); $status = $is_deal ? ( self::deal_statuses()[ $m['status'] ] ?? 'Active' ) . ' · ' . ( self::milestones()[ $m['milestone'] ] ?? $m['milestone'] ) : $this->offer_label( $m ); if ( ! $is_deal && ! empty( $row['archived'] ) ) $status = 'Archived · ' . $status; $amount = $is_deal ? $m['agreed_amount'] : $m['amount']; ?><article class="bos-transaction-card"><div class="bos-transaction-card-main"><p class="bos-eyebrow"><?php echo $is_deal ? 'DEAL' : esc_html( ucfirst( $m['offer_type'] ) . ' · OFFER' ); ?></p><h2><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $row['lead']->post_title ); ?></a></h2><p><?php echo esc_html( $property ? $property->post_title : 'Property unavailable' ); ?></p></div><div class="bos-transaction-card-value"><strong><?php echo esc_html( $this->money( $amount, $m['currency'] ) ); ?></strong><span><?php echo esc_html( $status ); ?></span></div><div class="bos-transaction-card-meta"><span><?php if ( $is_deal ) : $owner=get_userdata((int)$m['owner_id']); echo 'Owner: ' . esc_html( $owner ? $owner->display_name : 'Unassigned' ); else : $owner=get_userdata((int)get_post_meta($row['lead']->ID,'skelstem_lead_owner',true)); echo 'Lead owner: ' . esc_html( $owner ? $owner->display_name : 'Unassigned' ); endif; ?></span><span><?php echo esc_html( $is_deal ? ( $m['next_action_due'] ? 'Next action due ' . $m['next_action_due'] : ( $m['target_close'] ? 'Target close ' . $m['target_close'] : 'No next action due' ) ) : ( $m['expires_on'] ? 'Offer expires ' . $m['expires_on'] : 'Recorded ' . $m['offer_date'] ) ); ?></span><a href="<?php echo esc_url( $url ); ?>">Open record →</a></div></article><?php endforeach; ?></div><?php
    }

    private function render_deletion_audit() {
        if ( ! current_user_can( 'bos_delete_offers' ) ) wp_die( esc_html__( 'Only an administrator can view permanent deletion records.', 'skelstem' ), '', [ 'response' => 403 ] );
        $entries = get_posts( [ 'post_type' => self::AUDIT_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => 100, 'orderby' => 'date', 'order' => 'DESC' ] );
        if ( ! $entries ) { echo '<section class="bos-empty-state"><h2>No permanent offer deletions</h2><p>Administrator deletion audit records will appear here.</p></section>'; return; }
        echo '<div class="bos-transaction-list">';
        foreach ( $entries as $entry ) {
            $data = json_decode( $entry->post_content, true ); if ( ! is_array( $data ) ) $data = (array) get_post_meta( $entry->ID, 'bos_offer_audit_snapshot', true );
            $offer = is_array( $data['offer'] ?? null ) ? $data['offer'] : []; $history = is_array( $offer['history'] ?? null ) ? $offer['history'] : [];
            $notification_status = get_post_meta( $entry->ID, 'bos_offer_audit_notification_status', true );
            $notification_label = [ 'delivered' => 'Delivered to authorized managers', 'pending' => 'Pending delivery; automatic retry scheduled', 'no_recipients' => 'No managers currently have access to this lead', 'failed' => 'Delivery failed; administrator review required' ][ $notification_status ] ?? 'Status unavailable';
            echo '<article class="bos-transaction-card"><div class="bos-transaction-card-main"><p class="bos-eyebrow">PERMANENT DELETION · AUDIT #' . (int) $entry->ID . '</p><h2>' . esc_html( $data['property_name'] ?? $entry->post_title ) . '</h2><p>Offer #' . (int) ( $data['offer_id'] ?? 0 ) . ' · ' . esc_html( $data['lead_name'] ?? 'Lead record unavailable' ) . '</p></div><div class="bos-transaction-card-value"><strong>' . esc_html( ( $offer['currency'] ?? '' ) . ' ' . number_format_i18n( (float) ( $offer['amount'] ?? 0 ), 2 ) ) . '</strong><span>' . esc_html( self::offer_statuses()[ $offer['status'] ?? '' ] ?? ( $offer['status'] ?? 'Deleted' ) ) . '</span></div><div class="bos-transaction-card-meta"><span>Deleted by ' . esc_html( $data['actor_name'] ?? 'Unknown administrator' ) . ' · ' . esc_html( $data['deleted_at'] ?? $entry->post_date ) . '</span><span>Reason: ' . esc_html( $data['reason'] ?? 'Not recorded' ) . '</span><span>Manager notification: ' . esc_html( $notification_label ) . '</span>';
            if ( in_array( $notification_status, [ 'pending', 'failed' ], true ) && current_user_can( 'bos_delete_offers' ) ) echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bos_offer_retry_notifications"><input type="hidden" name="audit_id" value="' . (int) $entry->ID . '">' . wp_nonce_field( 'bos_offer_retry_notifications_' . $entry->ID, '_wpnonce', true, false ) . '<button class="button">Retry manager notifications</button></form>';
            echo '<details><summary>Retained terms and negotiation history</summary><p><strong>Offer terms</strong><br>' . nl2br( esc_html( $offer['terms'] ?? '' ) ) . '</p><ol class="bos-deal-history">';
            foreach ( $history as $event ) { $actor = get_userdata( (int) ( $event['actor_id'] ?? 0 ) ); echo '<li><strong>' . esc_html( $event['event'] ?? 'Offer update' ) . '</strong><span>' . esc_html( $event['at'] ?? '' ) . ' · ' . esc_html( $actor ? $actor->display_name : 'Former user' ) . '</span><p>' . esc_html( $event['currency'] ?? ( $offer['currency'] ?? '' ) ) . ' ' . esc_html( number_format_i18n( (float) ( $event['amount'] ?? 0 ), 2 ) ) . ' · ' . esc_html( self::offer_statuses()[ $event['status'] ?? '' ] ?? ( $event['status'] ?? '' ) ) . '<br>' . nl2br( esc_html( $event['terms'] ?? '' ) ) . ( ! empty( $event['note'] ) ? '<br>Note: ' . nl2br( esc_html( $event['note'] ) ) : '' ) . '</p></li>'; }
            echo '</ol></details></div></article>';
        }
        echo '</div>';
    }

    /** Lead detail integration: linked offers and deals visible within the user's lead scope. */
    public static function render_lead_summary( $lead_id ) {
        $desk = new self(); $lead = get_post( (int) $lead_id ); if ( ! $desk->can_view( $lead ) ) return;
        $offers = get_posts( [ 'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'date', 'order' => 'DESC', 'meta_query' => [ [ 'key' => 'bos_offer_lead_id', 'value' => (int) $lead_id ] ] ] );
        $deals = get_posts( [ 'post_type' => self::DEAL_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'date', 'order' => 'DESC', 'meta_query' => [ [ 'key' => 'bos_deal_lead_id', 'value' => (int) $lead_id ] ] ] );
        echo '<section class="sk-card bos-lead-deals"><h2>Offers &amp; deals</h2>';
        if ( ! $offers && ! $deals ) echo '<p>No offers or deals have been recorded for this lead yet.</p>';
        foreach ( $offers as $post ) { $m=self::offer_meta($post->ID); $p=get_post((int)$m['property_id']); $archived = get_post_meta( $post->ID, 'bos_offer_archived_at', true ); if ( $archived && ! current_user_can( 'bos_archive_offers' ) ) continue; echo '<p><strong>Offer · ' . ( $archived ? 'Archived · ' : '' ) . esc_html( self::offer_statuses()[ $m['status'] ] ?? $m['status'] ) . '</strong> · ' . esc_html( $p ? $p->post_title : 'Property unavailable' ) . ' · ' . esc_html( $m['currency'] . ' ' . number_format_i18n( (float)$m['amount'] ) ) . ' <a href="' . esc_url( self::page_url( [ 'offer_id' => $post->ID, 'view' => $archived ? 'archived' : 'offers' ] ) ) . '">Open</a></p>'; }
        foreach ( $deals as $post ) { $m=self::deal_meta($post->ID); $p=get_post((int)$m['property_id']); echo '<p><strong>Deal · ' . esc_html( self::deal_statuses()[ $m['status'] ] ?? $m['status'] ) . ' · ' . esc_html( self::milestones()[ $m['milestone'] ] ?? $m['milestone'] ) . '</strong> · ' . esc_html( $p ? $p->post_title : 'Property unavailable' ) . ' · ' . esc_html( $m['currency'] . ' ' . number_format_i18n( (float)$m['agreed_amount'] ) ) . ' <a href="' . esc_url( self::page_url( [ 'deal_id' => $post->ID ] ) ) . '">Open</a></p>'; }
        if ( $desk->can_manage( $lead ) ) echo '<p><a class="button" href="' . esc_url( self::lead_url( $lead_id ) ) . '">Record an offer</a></p>';
        echo '</section>';
    }

    public function render() {
        if ( ! current_user_can( 'bos_view_deals' ) ) wp_die( esc_html__( 'You are not allowed to view offers and deals.', 'skelstem' ), '', [ 'response' => 403 ] );
        $all_offers = $this->rows( self::POST_TYPE ); $offers = array_values( array_filter( $all_offers, static function ( $r ) { return empty( $r['archived'] ); } ) ); $archived = array_values( array_filter( $all_offers, static function ( $r ) { return ! empty( $r['archived'] ); } ) ); $deals = $this->rows( self::DEAL_POST_TYPE ); $view = sanitize_key( wp_unslash( $_GET['view'] ?? 'offers' ) ); if ( ! in_array( $view, [ 'offers', 'archived', 'deletions', 'deals' ], true ) ) $view = 'offers'; if ( in_array( $view, [ 'archived' ], true ) && ! current_user_can( 'bos_archive_offers' ) ) wp_die( esc_html__( 'You are not allowed to view archived offers.', 'skelstem' ), '', [ 'response' => 403 ] ); if ( $view === 'deletions' && ! current_user_can( 'bos_delete_offers' ) ) wp_die( esc_html__( 'Only an administrator can view deletion audit records.', 'skelstem' ), '', [ 'response' => 403 ] );
        $pending = count( array_filter( $offers, static function ( $r ) { return in_array( $r['meta']['status'], [ 'draft', 'submitted', 'counter_received', 'counter_sent' ], true ); } ) );
        $active = count( array_filter( $deals, static function ( $r ) { return $r['meta']['status'] === 'active'; } ) ); $completed = count( array_filter( $deals, static function ( $r ) { return $r['meta']['status'] === 'completed'; } ) );
        $today = current_time( 'Y-m-d' ); $overdue = count( array_filter( $deals, static function ( $r ) use ( $today ) { return $r['meta']['status'] === 'active' && $r['meta']['next_action_due'] && $r['meta']['next_action_due'] < $today; } ) );
        $offer = isset( $_GET['offer_id'] ) ? $this->offer( absint( $_GET['offer_id'] ) ) : null; $deal = isset( $_GET['deal_id'] ) ? $this->deal( absint( $_GET['deal_id'] ) ) : null;
        ?>
        <div class="wrap bos-admin-screen bos-deal-desk"><header class="bos-page-hero"><div><p class="bos-eyebrow">NEGOTIATION TO COMPLETION</p><h1>Offers &amp; Deals</h1><p>Keep every offer revision, decision, deal milestone and next action connected to the right lead and property.</p></div></header>
        <?php if ( isset( $_GET['bos_notice'] ) ) : ?><div class="notice notice-<?php echo esc_attr( sanitize_key( wp_unslash( $_GET['bos_notice_kind'] ?? 'success' ) ) ); ?> is-dismissible"><p><?php echo esc_html( sanitize_text_field( rawurldecode( wp_unslash( $_GET['bos_notice'] ) ) ) ); ?></p></div><?php endif; ?>
        <div class="bos-deal-summary"><div><span>Active offers</span><strong><?php echo (int) $pending; ?></strong></div><div><span>Active deals</span><strong><?php echo (int) $active; ?></strong></div><div><span>Actions overdue</span><strong><?php echo (int) $overdue; ?></strong></div><div><span>Completed deals</span><strong><?php echo (int) $completed; ?></strong></div></div>
        <?php if ( $offer ) : $this->render_offer_detail( $offer ); elseif ( $deal ) : $this->render_deal_detail( $deal ); else : $this->render_tabs( $view ); if ( $view === 'offers' ) $this->render_create_form( $this->leads_for_user(), $this->properties(), absint( $_GET['new_offer_lead'] ?? 0 ) ); if ( $view === 'deletions' ) $this->render_deletion_audit(); else $this->render_list( $view === 'deals' ? $deals : ( $view === 'archived' ? $archived : $offers ), $view ); endif; ?></div>
        <?php
    }
}

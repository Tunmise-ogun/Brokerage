<?php
namespace SKELSTEM\Leads;

use SKELSTEM\Core\Audit;
use SKELSTEM\Core\Conflict;
use SKELSTEM\Core\Permission;

class Leads_Service {

    /* ---------------- Option lists ---------------- */

    public static function stages() {
        return [
            'new'                  => 'New',
            'contacted'            => 'Contacted',
            'qualified'            => 'Qualified',
            'inspection_scheduled' => 'Inspection scheduled',
            'negotiation'          => 'Negotiation',
            'won'                  => 'Won',
            'lost'                 => 'Lost',
        ];
    }

    /** Human-readable label for a stored lead source key (e.g. website_whatsapp → "WhatsApp (website)"). */
    public static function source_label( $source ) {
        $source = (string) $source;
        $labels = [
            'website'          => 'Website form',
            'website_whatsapp' => 'WhatsApp (website)',
            'whatsapp'         => 'WhatsApp provider',
            'meta_lead_ads'    => 'Meta lead ads',
            'property_portal'  => 'Property portal',
            'external'         => 'External source',
            'walk_in'          => 'Walk-in',
            'phone'            => 'Phone call',
            'referral'         => 'Referral',
        ];
        if ( isset( $labels[ $source ] ) ) return $labels[ $source ];
        return $source === '' ? '—' : ucfirst( str_replace( [ '_', '-' ], ' ', $source ) );
    }

    public static function lost_reasons() {
        return [
            'budget'        => 'Budget mismatch',
            'location'      => 'Location / area',
            'bought_else'   => 'Bought elsewhere',
            'unresponsive'  => 'Unresponsive',
            'not_serious'   => 'Not a serious buyer',
            'property_gone' => 'Property no longer available',
            'other'         => 'Other',
        ];
    }

    public static function property_types() {
        return [ 'flat' => 'Flat / Apartment', 'duplex' => 'Duplex', 'bungalow' => 'Bungalow', 'terrace' => 'Terrace', 'detached' => 'Detached house', 'land' => 'Land', 'commercial' => 'Commercial', 'other' => 'Other' ];
    }

    public static function timelines() {
        return [ 'now' => 'Ready now', '1_3' => '1–3 months', '3_6' => '3–6 months', '6_plus' => '6+ months', 'browsing' => 'Just browsing' ];
    }

    public static function readiness_levels() {
        return [ 'hot' => 'Hot', 'warm' => 'Warm', 'cold' => 'Cold' ];
    }

    /** Fields the Qualification auto-save is allowed to write. Nothing else. */
    public static function autosave_fields() {
        return [ 'budget_min', 'budget_max', 'area', 'property_type', 'timeline', 'readiness', 'requirements' ];
    }

    public static function field_labels() {
        return [
            'budget_min'    => 'Budget (min)',
            'budget_max'    => 'Budget (max)',
            'area'          => 'Preferred area',
            'property_type' => 'Property type',
            'timeline'      => 'Timeline',
            'readiness'     => 'Readiness',
            'requirements' => 'Additional requirements',
        ];
    }

    public static function qualification_values( $lead_id ) {
        $out = [];
        foreach ( self::autosave_fields() as $f ) {
            $out[ $f ] = (string) get_post_meta( $lead_id, 'skelstem_lead_' . $f, true );
        }
        return $out;
    }

    /* ---------------- Create ---------------- */

    public static function create( $data ) {
        $name = sanitize_text_field( $data['name'] ?? '' );
        if ( $name === '' ) {
            return new \WP_Error( 'skelstem_invalid_name', 'Name is required.', [ 'status' => 400 ] );
        }

        $property_value = $data['property_id'] ?? $data['skelstem_lead_property_id'] ?? 0;
        if ( ! is_scalar( $property_value ) ) {
            return new \WP_Error( 'skelstem_invalid_property', 'Choose a valid property.', [ 'status' => 400 ] );
        }
        $property_id = absint( $property_value );
        if ( $property_id && ! Property_Catalog::can_receive_inquiries( $property_id ) ) {
            return new \WP_Error( 'skelstem_invalid_property', 'That property is not available for enquiries.', [ 'status' => 400 ] );
        }

        $post_id = wp_insert_post( [ 'post_type' => 'skelstem_lead', 'post_status' => 'publish', 'post_title' => $name ], true );
        if ( is_wp_error( $post_id ) ) return $post_id;

        $pick = function ( $short, $default = '' ) use ( $data ) {
            if ( isset( $data[ $short ] ) ) return $data[ $short ];
            if ( isset( $data[ 'skelstem_lead_' . $short ] ) ) return $data[ 'skelstem_lead_' . $short ];
            return $default;
        };
        $source_value = $pick( 'source', 'website' );
        $owner_value = $pick( 'owner', 0 );

        $payload = [
            'skelstem_lead_phone'       => $pick( 'phone' ),
            'skelstem_lead_email'       => $pick( 'email' ),
            'skelstem_lead_message'     => $pick( 'message' ),
            'skelstem_lead_source'      => sanitize_text_field( is_scalar( $source_value ) ? $source_value : 'website' ),
            'skelstem_lead_referral_agent' => $pick( 'referral_agent' ),
            'skelstem_lead_referral_brokerage' => $pick( 'referral_brokerage' ),
            'skelstem_lead_owner'       => is_scalar( $owner_value ) ? absint( $owner_value ) : 0,
            'skelstem_lead_property_id' => $property_id,
            'skelstem_lead_status'      => 'new',
            'skelstem_lead_version'     => 1,
            'skelstem_lead_company_id'  => SKELSTEM_COMPANY_ID,
        ];

        // Website enquiries and trusted external integrations can be distributed
        // to the manager-configured sales roster. Public callers cannot request
        // external routing or provide an owner; an empty roster stays unassigned.
        $auto_assigned = false;
        $route_to_sales = $payload['skelstem_lead_source'] === 'website' || ! empty( $data['route_to_sales'] );
        if ( $route_to_sales && ! absint( $payload['skelstem_lead_owner'] ) ) {
            $website_owner = self::next_website_assignee();
            if ( $website_owner ) {
                $payload['skelstem_lead_owner'] = $website_owner;
                $auto_assigned = true;
            }
        }
        Leads_Meta::update( $post_id, $payload );
        update_post_meta( $post_id, 'skelstem_lead_created_at', current_time( 'mysql' ) );

        if ( $auto_assigned ) {
            update_post_meta( $post_id, 'skelstem_lead_assigned_at', current_time( 'mysql' ) );
            $assignee = get_userdata( (int) $payload['skelstem_lead_owner'] );
            $assignee_name = $assignee ? $assignee->display_name : '#' . (int) $payload['skelstem_lead_owner'];
            Audit::log( $post_id, 'lead.auto_assigned', [ 'owner_id' => (int) $payload['skelstem_lead_owner'] ] );
            $assignment_source = $payload['skelstem_lead_source'] === 'website' ? 'Website enquiry' : self::source_label( $payload['skelstem_lead_source'] ) . ' lead';
            Activities::log( $post_id, 'system', $assignment_source . ' automatically assigned to ' . $assignee_name, '', 0 );
        }

        Audit::log( $post_id, 'lead.created', [ 'source' => $payload['skelstem_lead_source'] ] );
        Activities::log( $post_id, 'system', 'Lead created via ' . self::source_label( $payload['skelstem_lead_source'] ), '', 0 );
        do_action( 'skelstem_lead_created', $post_id );

        return $post_id;
    }

    /* ---------------- Qualification auto-save (versioned, conflict-safe) ---------------- */

    public static function validate_qualification( $lead_id, $data ) {
        $clean  = [];
        $errors = [];

        foreach ( $data as $f => $v ) {
            $v = is_scalar( $v ) ? trim( (string) $v ) : '';
            switch ( $f ) {
                case 'budget_min':
                case 'budget_max':
                    $d = Leads_Meta::money( $v );
                    if ( $v !== '' && $d === '' ) $errors[ $f ] = 'Enter a number.';
                    else $clean[ $f ] = $d;
                    break;
                case 'area':
                    $clean[ $f ] = sanitize_text_field( $v );
                    if ( mb_strlen( $clean[ $f ] ) > 120 ) $errors[ $f ] = 'Too long (max 120 characters).';
                    break;
                case 'requirements':
                    $clean[ $f ] = sanitize_textarea_field( $v );
                    if ( mb_strlen( $clean[ $f ] ) > 2000 ) $errors[ $f ] = 'Too long (max 2000 characters).';
                    break;
                case 'property_type':
                    if ( $v !== '' && ! isset( self::property_types()[ $v ] ) ) $errors[ $f ] = 'Invalid property type.';
                    else $clean[ $f ] = sanitize_key( $v );
                    break;
                case 'timeline':
                    if ( $v !== '' && ! isset( self::timelines()[ $v ] ) ) $errors[ $f ] = 'Invalid timeline.';
                    else $clean[ $f ] = sanitize_key( $v );
                    break;
                case 'readiness':
                    if ( $v !== '' && ! isset( self::readiness_levels()[ $v ] ) ) $errors[ $f ] = 'Invalid readiness.';
                    else $clean[ $f ] = sanitize_key( $v );
                    break;
            }
        }

        $cur = self::qualification_values( $lead_id );
        $min = array_key_exists( 'budget_min', $clean ) ? $clean['budget_min'] : $cur['budget_min'];
        $max = array_key_exists( 'budget_max', $clean ) ? $clean['budget_max'] : $cur['budget_max'];
        if ( $min !== '' && $max !== '' && (float) $max < (float) $min ) {
            $errors['budget_max'] = 'Max budget must be at least the min budget.';
        }

        return [ 'clean' => $clean, 'errors' => $errors ];
    }

    /**
     * @param array  $data       short field => value (already whitelisted by REST)
     * @param int    $version    version the client loaded
     * @param array  $base       values the client loaded (for conflict detection)
     * @param string $resolution '' | 'server' | 'mine' | 'merge' (set by client after a conflict)
     */
    public static function update( $lead_id, $data, $version, $base = [], $resolution = '' ) {
        $v = self::validate_qualification( $lead_id, $data );
        if ( ! empty( $v['errors'] ) ) {
            return new \WP_Error( 'skelstem_validation', 'Some fields need attention.', [ 'status' => 400, 'errors' => $v['errors'] ] );
        }
        $clean = $v['clean'];

        $current_version = max( 1, (int) get_post_meta( $lead_id, 'skelstem_lead_version', true ) );
        $server          = self::qualification_values( $lead_id );

        if ( (int) $version !== $current_version ) {
            $det    = Conflict::detect( $base, $clean, $server );
            $others = [];
            foreach ( $base as $f => $bv ) {
                if ( ! array_key_exists( $f, $clean ) && array_key_exists( $f, $server ) && (string) $server[ $f ] !== (string) $bv ) {
                    $others[] = $f;
                }
            }
            return new \WP_Error( 'skelstem_conflict', 'This lead was updated by someone else while you were editing.', [
                'status'          => 409,
                'current_version' => $current_version,
                'your_version'    => (int) $version,
                'server_values'   => $server,
                'conflicts'       => $det['conflicts'],
                'safe'            => $det['safe'],
                'others_changed'  => $others,
            ] );
        }

        $changed = [];
        foreach ( $clean as $f => $val ) {
            if ( (string) ( $server[ $f ] ?? '' ) !== (string) $val ) {
                update_post_meta( $lead_id, 'skelstem_lead_' . $f, $val );
                Audit::log( $lead_id, 'field.updated', [ 'field' => $f, 'from' => $server[ $f ] ?? '', 'to' => $val ] );
                $changed[] = $f;
            }
        }

        $new_version = $current_version;
        if ( $changed ) {
            self::log_qualification_activity( $lead_id, $changed );
            if ( $resolution !== '' ) {
                Audit::log( $lead_id, 'conflict.resolved', [ 'mode' => $resolution, 'fields' => $changed ] );
                Activities::log( $lead_id, 'system', 'Edit conflict resolved (' . $resolution . '): ' . implode( ', ', array_map( fn( $f ) => self::field_labels()[ $f ] ?? $f, $changed ) ) );
            }
            $new_version = self::bump_version( $lead_id );
        }

        return [ 'id' => $lead_id, 'version' => $new_version, 'values' => self::qualification_values( $lead_id ) ];
    }

    /** One timeline entry per editing session (coalesces saves within 5 min by the same user). */
    private static function log_qualification_activity( $lead_id, $fields ) {
        $labels = self::field_labels();
        $names  = array_map( fn( $f ) => $labels[ $f ] ?? $f, $fields );
        $last   = Activities::for_lead( $lead_id, 1 )[0] ?? null;

        if ( $last
            && $last['type'] === 'system'
            && strpos( $last['note'], 'Qualification updated' ) === 0
            && (int) $last['user_id'] === get_current_user_id()
            && ( current_time( 'timestamp' ) - strtotime( $last['created_at'] ) ) < 5 * MINUTE_IN_SECONDS ) {
            $existing = array_map( 'trim', explode( ',', substr( $last['note'], strlen( 'Qualification updated:' ) ) ) );
            $merged   = array_values( array_unique( array_filter( array_merge( $existing, $names ) ) ) );
            update_post_meta( $last['id'], 'skelstem_act_note', 'Qualification updated: ' . implode( ', ', $merged ) );
            return;
        }
        Activities::log( $lead_id, 'system', 'Qualification updated: ' . implode( ', ', $names ) );
    }

    /* ---------------- Sales actions ---------------- */

    public static function mark_contacted( $lead_id, $channel = 'call', $note = '' ) {
        $channel = in_array( $channel, Activities::contact_types(), true ) ? $channel : 'call';
        self::record_first_contact( $lead_id );
        Activities::log( $lead_id, $channel, $note !== '' ? $note : 'Marked as contacted', 'reached' );
        self::bump_version( $lead_id );
        return true;
    }

    public static function log_activity( $lead_id, $type, $outcome, $note ) {
        if ( ! array_key_exists( $type, Activities::types() ) || $type === 'system' ) {
            return new \WP_Error( 'skelstem_bad_type', 'Invalid activity type.' );
        }
        if ( $note === '' && $outcome === '' ) {
            return new \WP_Error( 'skelstem_empty_activity', 'Add a note or an outcome.' );
        }
        if ( in_array( $type, Activities::contact_types(), true ) && $outcome === 'reached' ) {
            self::record_first_contact( $lead_id );
        }
        $r = Activities::log( $lead_id, $type, $note, $outcome );
        self::bump_version( $lead_id );
        return $r;
    }

    public static function set_follow_up( $lead_id, $datetime, $next_action = '' ) {
        $dt = \DateTimeImmutable::createFromFormat( '!Y-m-d\\TH:i', $datetime, wp_timezone() );
        if ( ! $dt ) {
            $dt = \DateTimeImmutable::createFromFormat( '!Y-m-d\\TH:i:s', $datetime, wp_timezone() );
        }
        $date_errors = \DateTimeImmutable::getLastErrors();
        if ( ! $dt || ( is_array( $date_errors ) && ( $date_errors['warning_count'] || $date_errors['error_count'] ) ) ) {
            return new \WP_Error( 'skelstem_bad_date', 'Please choose a valid follow-up date and time.' );
        }
        $ts = $dt->getTimestamp();
        $mysql = $dt->format( 'Y-m-d H:i:s' );
        update_post_meta( $lead_id, 'skelstem_lead_next_follow_up', $mysql );
        update_post_meta( $lead_id, 'skelstem_lead_next_action', sanitize_text_field( $next_action ) );
        Activities::log( $lead_id, 'system', 'Follow-up set for ' . wp_date( 'j M Y, H:i', $ts ) . ( $next_action !== '' ? ' — ' . $next_action : '' ) );
        Audit::log( $lead_id, 'follow_up.set', [ 'at' => $mysql, 'action' => $next_action ] );
        self::bump_version( $lead_id );
        return true;
    }

    public static function complete_follow_up( $lead_id ) {
        $prev = get_post_meta( $lead_id, 'skelstem_lead_next_follow_up', true );
        delete_post_meta( $lead_id, 'skelstem_lead_next_follow_up' );
        delete_post_meta( $lead_id, 'skelstem_lead_next_action' );
        Activities::log( $lead_id, 'system', 'Follow-up completed' . ( $prev ? ' (was due ' . date_i18n( 'j M Y, H:i', strtotime( $prev ) ) . ')' : '' ) );
        self::bump_version( $lead_id );
        return true;
    }

    public static function change_status( $lead_id, $new_status, $reason = '' ) {
        if ( ! array_key_exists( $new_status, self::stages() ) ) {
            return new \WP_Error( 'skelstem_bad_status', 'Invalid stage.' );
        }
        $old = get_post_meta( $lead_id, 'skelstem_lead_status', true ) ?: 'new';
        if ( in_array( $old, [ 'won', 'lost' ], true ) ) {
            return new \WP_Error( 'skelstem_closed', 'This lead is closed. Use "Reopen lead" to move it back into the pipeline.' );
        }
        if ( $new_status === 'won' && ! Permission::can( 'bos_move_lead_won' ) ) {
            return new \WP_Error( 'skelstem_forbidden', 'You are not allowed to mark leads as Won.' );
        }
        if ( $new_status === 'lost' ) {
            if ( ! Permission::can( 'bos_move_lead_lost' ) ) return new \WP_Error( 'skelstem_forbidden', 'You are not allowed to mark leads as Lost.' );
            if ( $reason === '' ) return new \WP_Error( 'skelstem_reason_required', 'Please select a loss reason.' );
        }
        if ( $old === $new_status ) return true;

        update_post_meta( $lead_id, 'skelstem_lead_status', $new_status );
        if ( $new_status === 'lost' ) update_post_meta( $lead_id, 'skelstem_lead_lost_reason', sanitize_text_field( $reason ) );

        $stages = self::stages();
        Activities::log( $lead_id, 'system', 'Stage changed: ' . $stages[ $old ] . ' → ' . $stages[ $new_status ] . ( $new_status === 'lost' ? ' (' . ( self::lost_reasons()[ $reason ] ?? $reason ) . ')' : '' ) );
        Audit::log( $lead_id, 'status.changed', [ 'from' => $old, 'to' => $new_status, 'reason' => $reason ] );
        do_action( 'skelstem_lead_status_changed', $lead_id, $old, $new_status );
        self::bump_version( $lead_id );
        return true;
    }

    /** Explicit, audited reopen of a Won/Lost lead. Requires the same cap that closed it + a reason. */
    public static function reopen( $lead_id, $to_status, $note ) {
        $old = get_post_meta( $lead_id, 'skelstem_lead_status', true ) ?: 'new';
        if ( ! in_array( $old, [ 'won', 'lost' ], true ) ) {
            return new \WP_Error( 'skelstem_not_closed', 'Only Won or Lost leads can be reopened.' );
        }
        $cap = $old === 'won' ? 'bos_move_lead_won' : 'bos_move_lead_lost';
        if ( ! Permission::can( $cap ) ) {
            return new \WP_Error( 'skelstem_forbidden', 'You are not allowed to reopen this lead.' );
        }
        if ( ! in_array( $to_status, [ 'new', 'contacted', 'qualified', 'negotiation' ], true ) ) {
            return new \WP_Error( 'skelstem_bad_status', 'Choose a valid stage to reopen into.' );
        }
        if ( trim( $note ) === '' ) {
            return new \WP_Error( 'skelstem_reason_required', 'A reason is required to reopen a closed lead.' );
        }

        update_post_meta( $lead_id, 'skelstem_lead_status', $to_status );
        delete_post_meta( $lead_id, 'skelstem_lead_lost_reason' );
        update_post_meta( $lead_id, 'skelstem_lead_reopened_at', current_time( 'mysql' ) );

        $stages = self::stages();
        Activities::log( $lead_id, 'system', 'Reopened: ' . $stages[ $old ] . ' → ' . $stages[ $to_status ] . ' — ' . sanitize_text_field( $note ) );
        Audit::log( $lead_id, 'lead.reopened', [ 'from' => $old, 'to' => $to_status, 'reason' => $note ] );
        do_action( 'skelstem_lead_status_changed', $lead_id, $old, $to_status );
        self::bump_version( $lead_id );
        return true;
    }

    public static function assign_owner( $lead_id, $user_id ) {
        if ( ! Permission::can( 'bos_assign_leads' ) ) {
            return new \WP_Error( 'skelstem_forbidden', 'You are not allowed to assign leads.' );
        }
        $user = get_userdata( (int) $user_id );
        if ( ! $user ) return new \WP_Error( 'skelstem_bad_user', 'User not found.' );

        $old = (int) get_post_meta( $lead_id, 'skelstem_lead_owner', true );
        update_post_meta( $lead_id, 'skelstem_lead_owner', (int) $user_id );
        update_post_meta( $lead_id, 'skelstem_lead_assigned_at', current_time( 'mysql' ) );
        $old_name = $old ? ( get_userdata( $old )->display_name ?? '#' . $old ) : 'Unassigned';
        Activities::log( $lead_id, 'system', 'Assigned: ' . $old_name . ' → ' . $user->display_name );
        Audit::log( $lead_id, 'owner.changed', [ 'from' => $old, 'to' => (int) $user_id ] );
        do_action( 'skelstem_lead_assigned', $lead_id, (int) $user_id, $old );
        self::bump_version( $lead_id );
        return true;
    }

    /* ---------------- Helpers ---------------- */

    /** Sales users who can receive public website enquiries. */
    public static function eligible_website_assignees() {
        $users = get_users( [ 'role' => 'skelstem_sales', 'orderby' => 'display_name', 'order' => 'ASC' ] );
        $ids = [];
        foreach ( $users as $user ) {
            if ( user_can( $user, 'bos_view_leads' ) ) {
                $ids[] = (int) $user->ID;
            }
        }
        return $ids;
    }

    /** Pick the next enabled sales user and persist the round-robin cursor. */
    private static function next_website_assignee() {
        $settings = get_option( 'skelstem_settings', [] );
        if ( ! is_array( $settings ) ) $settings = [];
        $configured = isset( $settings['website_lead_assignees'] ) && is_array( $settings['website_lead_assignees'] )
            ? array_values( array_unique( array_filter( array_map( 'absint', $settings['website_lead_assignees'] ) ) ) )
            : [];
        $eligible = array_values( array_intersect( self::eligible_website_assignees(), $configured ) );
        if ( ! $eligible ) return 0;

        $last = absint( $settings['website_lead_last_assignee'] ?? 0 );
        $last_index = array_search( $last, $eligible, true );
        $next_index = $last_index === false ? 0 : ( ( $last_index + 1 ) % count( $eligible ) );
        $next = $eligible[ $next_index ];

        $settings['website_lead_last_assignee'] = $next;
        update_option( 'skelstem_settings', $settings );
        return $next;
    }

    private static function record_first_contact( $lead_id ) {
        if ( get_post_meta( $lead_id, 'skelstem_lead_first_contact_at', true ) ) return;
        update_post_meta( $lead_id, 'skelstem_lead_first_contact_at', current_time( 'mysql' ) );
        update_post_meta( $lead_id, 'skelstem_lead_first_contact_by', get_current_user_id() );
        if ( ( get_post_meta( $lead_id, 'skelstem_lead_status', true ) ?: 'new' ) === 'new' ) {
            update_post_meta( $lead_id, 'skelstem_lead_status', 'contacted' );
            Audit::log( $lead_id, 'status.changed', [ 'from' => 'new', 'to' => 'contacted', 'auto' => true ] );
        }
    }

    private static function bump_version( $lead_id ) {
        $v = max( 1, (int) get_post_meta( $lead_id, 'skelstem_lead_version', true ) ) + 1;
        update_post_meta( $lead_id, 'skelstem_lead_version', $v );
        update_post_meta( $lead_id, 'skelstem_lead_last_activity_at', current_time( 'mysql' ) );
        return $v;
    }
}

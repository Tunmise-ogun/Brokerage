<?php
namespace SKELSTEM\Leads;

use SKELSTEM\Core\Permission;

class Lead_Actions {

    public function register() {
        add_action( 'admin_post_skelstem_lead_action', [ $this, 'handle' ] );
    }

    public function handle() {
        $lead_id = isset( $_POST['lead_id'] ) ? absint( $_POST['lead_id'] ) : 0;
        $do      = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';

        check_admin_referer( 'skelstem_lead_action_' . $lead_id );

        $lead = get_post( $lead_id );
        if ( ! $lead || $lead->post_type !== 'skelstem_lead' ) {
            wp_die( esc_html__( 'Lead not found.', 'skelstem' ) );
        }
        if ( ! Permission::can( 'bos_edit_leads', $lead ) ) {
            wp_die( esc_html__( 'You do not have permission to update this lead.', 'skelstem' ) );
        }

        $note    = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
        $result  = true;
        $label   = $do;

        switch ( $do ) {
            case 'contacted':
                $result = Leads_Service::mark_contacted( $lead_id, sanitize_key( $_POST['channel'] ?? 'call' ), $note );
                $label  = 'Lead marked as contacted';
                break;

            case 'activity':
                $result = Leads_Service::log_activity(
                    $lead_id,
                    sanitize_key( $_POST['type'] ?? 'call' ),
                    sanitize_key( $_POST['outcome'] ?? '' ),
                    $note
                );
                $label = 'Activity logged';
                break;

            case 'follow_up':
                $result = Leads_Service::set_follow_up(
                    $lead_id,
                    sanitize_text_field( wp_unslash( $_POST['follow_up_at'] ?? '' ) ),
                    sanitize_text_field( wp_unslash( $_POST['next_action'] ?? '' ) )
                );
                $label = 'Follow-up set';
                break;

            case 'follow_up_done':
                $result = Leads_Service::complete_follow_up( $lead_id );
                $label  = 'Follow-up completed';
                break;

            case 'status':
                $result = Leads_Service::change_status(
                    $lead_id,
                    sanitize_key( $_POST['status'] ?? '' ),
                    sanitize_key( $_POST['lost_reason'] ?? '' )
                );
                $label = 'Stage updated';
                break;

            case 'assign':
                $result = Leads_Service::assign_owner( $lead_id, absint( $_POST['owner'] ?? 0 ) );
                $label  = 'Lead assigned';
                break;

            case 'referral':
                $agent = isset( $_POST['referral_agent'] ) ? sanitize_text_field( wp_unslash( $_POST['referral_agent'] ) ) : '';
                $brokerage = isset( $_POST['referral_brokerage'] ) ? sanitize_text_field( wp_unslash( $_POST['referral_brokerage'] ) ) : '';
                $agent = mb_substr( $agent, 0, 120 );
                $brokerage = mb_substr( $brokerage, 0, 120 );
                $previous = Leads_Meta::get_all( $lead_id );
                Leads_Meta::update( $lead_id, [
                    'skelstem_lead_referral_agent' => $agent,
                    'skelstem_lead_referral_brokerage' => $brokerage,
                ] );
                if ( $previous['referral_agent'] !== $agent || $previous['referral_brokerage'] !== $brokerage ) {
                    Activities::log( $lead_id, 'system', 'Referral attribution updated' );
                    \SKELSTEM\Core\Audit::log( $lead_id, 'lead.referral_updated', [ 'agent' => $agent, 'brokerage' => $brokerage ] );
                }
                $label = 'Referral details saved';
                break;

            case 'reopen':
                $result = Leads_Service::reopen( $lead_id, sanitize_key( $_POST['status'] ?? 'negotiation' ), $note );
                $label  = 'Lead reopened';
                break;    

            default:
                $result = new \WP_Error( 'skelstem_unknown_action', 'Unknown action.' );
        }

        $msg = is_wp_error( $result ) ? 'error:' . $result->get_error_message() : 'ok:' . $label;
        $return_to = sanitize_key( wp_unslash( $_POST['return_to'] ?? '' ) );
        if ( $return_to === 'follow-ups' && in_array( $do, [ 'follow_up', 'follow_up_done' ], true ) && current_user_can( 'bos_view_leads' ) ) {
            $bucket = sanitize_key( wp_unslash( $_POST['return_bucket'] ?? 'all' ) );
            if ( ! in_array( $bucket, [ 'all', 'overdue', 'today', 'upcoming' ], true ) ) $bucket = 'all';
            wp_safe_redirect( add_query_arg( [ 'page' => 'bos-follow-ups', 'bucket' => $bucket, 'bosmsg' => $msg ], admin_url( 'admin.php' ) ) );
            exit;
        }
        wp_safe_redirect( add_query_arg( 'skmsg', rawurlencode( $msg ), Lead_View_Page::url( $lead_id ) ) );
        exit;
    }
}

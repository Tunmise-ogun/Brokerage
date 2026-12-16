<?php
namespace SKELSTEM\Reports;

use SKELSTEM\Leads\Inspections;
use SKELSTEM\Leads\Leads_Service;

/** Role-scoped operational and marketing reports. */
class Reports_Page {
    const PAGE = 'skelstem-reports';

    private $owners = null;

    public function register() {
        add_action( 'admin_menu', [ $this, 'add_menu' ], 20 );
        add_action( 'admin_post_skelstem_reports_export', [ $this, 'export_csv' ] );
    }

    public function add_menu() {
        add_submenu_page( 'skelstem-dashboard', __( 'Reports & Insights', 'skelstem' ), __( 'Reports', 'skelstem' ), 'bos_view_reports', self::PAGE, [ $this, 'render' ] );
    }

    public function render() {
        if ( ! current_user_can( 'bos_view_reports' ) ) {
            wp_die( esc_html__( 'You cannot view reports.', 'skelstem' ), '', [ 'response' => 403 ] );
        }

        $filters = $this->filters();
        $report = $this->build_report( $filters );
        $marketing_only = ! current_user_can( 'bos_view_leads' );
        $export_args = [ 'action' => 'skelstem_reports_export', 'from' => $filters['from'], 'to' => $filters['to'], 'owner_id' => $filters['owner_id'] ];
        $export_url = wp_nonce_url( add_query_arg( $export_args, admin_url( 'admin-post.php' ) ), 'skelstem_reports_export' );
        ?>
        <div class="wrap bos-admin-screen bos-reports-page <?php echo $marketing_only ? 'is-marketing-report' : 'is-operations-report'; ?>">
            <header class="bos-page-hero">
                <div><p class="bos-eyebrow">BROKERAGE PERFORMANCE</p><h1><?php esc_html_e( 'Reports & Insights', 'skelstem' ); ?></h1>
                    <p><?php echo $marketing_only ? esc_html__( 'See which channels bring in qualified enquiries and successful deals.', 'skelstem' ) : esc_html__( 'Track lead response, follow-up workload, inspection outcomes, and enquiry sources.', 'skelstem' ); ?></p></div>
                <?php if ( current_user_can( 'bos_export_data' ) ) : ?><a class="button button-primary" href="<?php echo esc_url( $export_url ); ?>"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Download CSV', 'skelstem' ); ?></a><?php endif; ?>
            </header>

            <form class="bos-report-filters" method="get">
                <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
                <label><?php esc_html_e( 'From', 'skelstem' ); ?><input type="date" name="from" value="<?php echo esc_attr( $filters['from'] ); ?>"></label>
                <label><?php esc_html_e( 'To', 'skelstem' ); ?><input type="date" name="to" value="<?php echo esc_attr( $filters['to'] ); ?>"></label>
                <?php if ( current_user_can( 'bos_assign_leads' ) ) : ?>
                    <label><?php esc_html_e( 'Lead owner', 'skelstem' ); ?><select name="owner_id">
                        <option value="all" <?php selected( $filters['owner_id'], 'all' ); ?>><?php esc_html_e( 'All owners', 'skelstem' ); ?></option>
                        <option value="0" <?php selected( $filters['owner_id'], '0' ); ?>><?php esc_html_e( 'Unassigned', 'skelstem' ); ?></option>
                        <?php foreach ( $this->report_owners() as $owner ) : ?><option value="<?php echo (int) $owner->ID; ?>" <?php selected( $filters['owner_id'], (string) $owner->ID ); ?>><?php echo esc_html( $owner->display_name ); ?></option><?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
                <button class="button button-primary" type="submit"><?php esc_html_e( 'Apply filters', 'skelstem' ); ?></button>
            </form>

            <?php if ( $filters['notice'] ) : ?><div class="notice notice-warning"><p><?php echo esc_html( $filters['notice'] ); ?></p></div><?php endif; ?>

            <?php if ( $marketing_only ) : ?>
                <div class="bos-report-kpis bos-report-kpis-marketing">
                    <?php $this->render_kpi( __( 'Enquiries in range', 'skelstem' ), number_format_i18n( $report['total'] ), sprintf( __( '%1$s to %2$s', 'skelstem' ), wp_date( get_option( 'date_format' ), $this->day_timestamp( $filters['from'] ) ), wp_date( get_option( 'date_format' ), $this->day_timestamp( $filters['to'] ) ) ) ); ?>
                    <?php $this->render_kpi( __( 'Lead sources', 'skelstem' ), number_format_i18n( count( $report['sources'] ) ), __( 'Distinct source groups', 'skelstem' ) ); ?>
                    <?php $this->render_kpi( __( 'Wins attributed', 'skelstem' ), number_format_i18n( $report['won'] ), __( 'Won leads created in this period', 'skelstem' ) ); ?>
                </div>
                <?php $this->render_sources( $report['sources'], true ); ?>
            <?php else : ?>
                <div class="bos-report-kpis">
                    <?php $this->render_kpi( __( 'Leads captured', 'skelstem' ), number_format_i18n( $report['total'] ), sprintf( __( '%s in the selected period', 'skelstem' ), $filters['from'] . ' – ' . $filters['to'] ) ); ?>
                    <?php $this->render_kpi( __( 'Contacted', 'skelstem' ), number_format_i18n( $report['contacted'] ), $this->percentage( $report['contacted'], $report['total'] ) . ' ' . __( 'of leads', 'skelstem' ) ); ?>
                    <?php $this->render_kpi( __( 'Avg. first response', 'skelstem' ), esc_html( $this->duration( $report['average_response'] ) ), sprintf( __( 'Across %s timed responses', 'skelstem' ), number_format_i18n( $report['response_count'] ) ) ); ?>
                    <?php $this->render_kpi( sprintf( __( 'Within %s min SLA', 'skelstem' ), number_format_i18n( $report['sla_minutes'] ) ), number_format_i18n( $report['sla_met'] ), $this->percentage( $report['sla_met'], $report['response_count'] ) . ' ' . __( 'of timed responses', 'skelstem' ) ); ?>
                    <?php $this->render_kpi( __( 'Overdue follow-ups', 'skelstem' ), number_format_i18n( $report['overdue_followups'] ), __( 'Open commitments in this lead cohort', 'skelstem' ), $report['overdue_followups'] > 0 ? 'is-alert' : '' ); ?>
                    <?php $this->render_kpi( __( 'Won', 'skelstem' ), number_format_i18n( $report['won'] ), $this->percentage( $report['won'], $report['total'] ) . ' ' . __( 'of leads captured', 'skelstem' ), 'is-success' ); ?>
                </div>

                <div class="bos-report-grid">
                    <section class="bos-report-card"><header><div><p class="bos-eyebrow"><?php esc_html_e( 'SALES PIPELINE', 'skelstem' ); ?></p><h2><?php esc_html_e( 'Lead stages', 'skelstem' ); ?></h2></div><span><?php echo number_format_i18n( $report['total'] ); ?> <?php esc_html_e( 'leads', 'skelstem' ); ?></span></header>
                        <?php $this->render_pipeline( $report['stages'], $report['total'] ); ?>
                    </section>
                    <section class="bos-report-card"><header><div><p class="bos-eyebrow"><?php esc_html_e( 'FOLLOW-UP HEALTH', 'skelstem' ); ?></p><h2><?php esc_html_e( 'Current commitments', 'skelstem' ); ?></h2></div><span><?php esc_html_e( 'From selected leads', 'skelstem' ); ?></span></header>
                        <div class="bos-followup-summary"><div><strong><?php echo number_format_i18n( $report['overdue_followups'] ); ?></strong><span><?php esc_html_e( 'Overdue now', 'skelstem' ); ?></span></div><div><strong><?php echo number_format_i18n( $report['today_followups'] ); ?></strong><span><?php esc_html_e( 'Due later today', 'skelstem' ); ?></span></div></div>
                        <p class="description"><?php esc_html_e( 'This is the current follow-up workload for leads created in the selected period.', 'skelstem' ); ?></p>
                    </section>
                    <section class="bos-report-card bos-report-card-wide"><header><div><p class="bos-eyebrow"><?php esc_html_e( 'PROPERTY VIEWINGS', 'skelstem' ); ?></p><h2><?php esc_html_e( 'Inspection outcomes', 'skelstem' ); ?></h2></div><span><?php esc_html_e( 'Appointments in selected dates', 'skelstem' ); ?></span></header>
                        <div class="bos-report-columns"><div><?php $this->render_count_table( __( 'Appointment status', 'skelstem' ), $report['inspection_statuses'] ); ?></div><div><?php $this->render_count_table( __( 'Recorded outcome', 'skelstem' ), $report['inspection_outcomes'] ); ?></div></div>
                    </section>
                    <section class="bos-report-card bos-report-card-wide"><?php $this->render_sources( $report['sources'], false ); ?></section>
                    <section class="bos-report-card bos-report-card-wide"><?php $this->render_realtor_referrals( $report['realtors'], $report['referred_leads'] ); ?></section>
                </div>
            <?php endif; ?>
            <p class="bos-report-footnote"><?php printf( esc_html__( 'Times use the site timezone: %s. Reports include records created during the selected dates.', 'skelstem' ), esc_html( wp_timezone_string() ) ); ?></p>
        </div>
        <?php
    }

    public function export_csv() {
        if ( ! current_user_can( 'bos_view_reports' ) || ! current_user_can( 'bos_export_data' ) ) {
            wp_die( esc_html__( 'You cannot export these reports.', 'skelstem' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( 'skelstem_reports_export' );
        $filters = $this->filters();
        $report = $this->build_report( $filters );
        $marketing_only = ! current_user_can( 'bos_view_leads' );

        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="skelstem-report-' . $filters['from'] . '-to-' . $filters['to'] . '.csv"' );
        $output = fopen( 'php://output', 'w' );
        // Excel recognizes the BOM as UTF-8 and keeps names readable.
        fwrite( $output, "\xEF\xBB\xBF" );
        $this->csv_row( $output, [ 'Section', 'Metric', 'Count', 'Rate', 'Details' ] );
        if ( $marketing_only ) {
            foreach ( $report['sources'] as $source => $values ) {
                $this->csv_row( $output, [ 'Source performance', $source, $values['leads'], $this->percentage( $values['won'], $values['leads'] ), 'Won rate' ] );
                $this->csv_row( $output, [ 'Source performance', $source . ' — qualified', $values['qualified'], '', '' ] );
            }
        } else {
            $this->csv_row( $output, [ 'Overview', 'Leads captured', $report['total'], '', $filters['from'] . ' to ' . $filters['to'] ] );
            $this->csv_row( $output, [ 'Overview', 'Contacted', $report['contacted'], $this->percentage( $report['contacted'], $report['total'] ), '' ] );
            $this->csv_row( $output, [ 'Overview', 'Average first response (minutes)', $report['average_response'] === null ? '' : round( $report['average_response'], 1 ), '', '' ] );
            $this->csv_row( $output, [ 'Overview', 'Within response SLA', $report['sla_met'], $this->percentage( $report['sla_met'], $report['response_count'] ), $report['sla_minutes'] . ' minute target; timed responses only' ] );
            $this->csv_row( $output, [ 'Follow-ups', 'Overdue now', $report['overdue_followups'], '', 'Current open commitments in selected lead cohort' ] );
            $this->csv_row( $output, [ 'Follow-ups', 'Due later today', $report['today_followups'], '', 'Current open commitments in selected lead cohort' ] );
            foreach ( $report['stages'] as $stage => $count ) $this->csv_row( $output, [ 'Pipeline', $stage, $count, $this->percentage( $count, $report['total'] ), '' ] );
            foreach ( $report['inspection_statuses'] as $status => $count ) $this->csv_row( $output, [ 'Inspection status', $status, $count, '', '' ] );
            foreach ( $report['inspection_outcomes'] as $outcome => $count ) $this->csv_row( $output, [ 'Inspection outcome', $outcome, $count, '', '' ] );
            foreach ( $report['sources'] as $source => $values ) {
                $this->csv_row( $output, [ 'Source performance', $source, $values['leads'], $this->percentage( $values['won'], $values['leads'] ), 'Won rate' ] );
                $this->csv_row( $output, [ 'Source performance', $source . ' — contacted', $values['contacted'], '', '' ] );
                $this->csv_row( $output, [ 'Source performance', $source . ' — qualified', $values['qualified'], '', '' ] );
                $this->csv_row( $output, [ 'Source performance', $source . ' — average response (minutes)', $values['average_response'] === null ? '' : round( $values['average_response'], 1 ), '', '' ] );
            }
            foreach ( $report['realtors'] as $values ) {
                $this->csv_row( $output, [
                    'External realtor referral',
                    $values['name'],
                    $values['leads'],
                    $this->percentage( $values['won'], $values['leads'] ),
                    $values['brokerage'] . ' — qualified: ' . $values['qualified'] . '; won: ' . $values['won'],
                ] );
            }
        }
        fclose( $output );
        exit;
    }

    private function filters() {
        $today = current_datetime();
        $default_from = $today->modify( 'first day of this month' )->format( 'Y-m-d' );
        $default_to = $today->format( 'Y-m-d' );
        $from = sanitize_text_field( wp_unslash( $_GET['from'] ?? $default_from ) );
        $to = sanitize_text_field( wp_unslash( $_GET['to'] ?? $default_to ) );
        if ( ! $this->valid_date( $from ) ) $from = $default_from;
        if ( ! $this->valid_date( $to ) ) $to = $default_to;
        $notice = '';
        if ( $from > $to ) {
            $from = $to;
            $notice = __( 'The start date was after the end date, so the report now shows a single day.', 'skelstem' );
        }

        $owner_id = 'all';
        if ( current_user_can( 'bos_assign_leads' ) ) {
            $requested_owner = sanitize_text_field( wp_unslash( $_GET['owner_id'] ?? 'all' ) );
            if ( $requested_owner === '0' ) $owner_id = '0';
            elseif ( $requested_owner !== 'all' && ctype_digit( $requested_owner ) && $this->valid_report_owner( (int) $requested_owner ) ) $owner_id = (string) absint( $requested_owner );
        }
        return [ 'from' => $from, 'to' => $to, 'owner_id' => $owner_id, 'notice' => $notice ];
    }

    private function valid_date( $value ) {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) return false;
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
        $errors = \DateTimeImmutable::getLastErrors();
        return $date && $date->format( 'Y-m-d' ) === $value && ( ! is_array( $errors ) || ( ! $errors['warning_count'] && ! $errors['error_count'] ) );
    }

    private function report_owners() {
        if ( $this->owners !== null ) return $this->owners;
        $this->owners = [];
        foreach ( get_users( [ 'fields' => [ 'ID', 'display_name' ], 'number' => -1 ] ) as $user ) {
            if ( user_can( $user->ID, 'bos_view_leads' ) ) $this->owners[] = $user;
        }
        usort( $this->owners, static function ( $a, $b ) { return strcasecmp( $a->display_name, $b->display_name ); } );
        return $this->owners;
    }

    private function valid_report_owner( $owner_id ) {
        foreach ( $this->report_owners() as $owner ) if ( (int) $owner->ID === (int) $owner_id ) return true;
        return false;
    }

    private function build_report( $filters ) {
        $stage_labels = Leads_Service::stages();
        $stages = array_fill_keys( array_values( $stage_labels ), 0 );
        $source_groups = [];
        $realtor_groups = [];
        $referred_leads = 0;
        $total = $contacted = $qualified = $won = $lost = $response_total = $sla_met = $overdue = $due_today = 0;
        $response_count = 0;
        $marketing_only = ! current_user_can( 'bos_view_leads' );
        $sla_minutes = max( 1, (int) ( get_option( 'skelstem_settings', [] )['sla_first_response'] ?? 60 ) );
        $now = current_datetime();
        $today_end = $now->setTime( 23, 59, 59 );

        $page = 1;
        do {
            $meta_query = [ 'relation' => 'AND' ];
            if ( current_user_can( 'bos_assign_leads' ) && $filters['owner_id'] !== 'all' ) {
                if ( $filters['owner_id'] === '0' ) {
                    $meta_query[] = [ 'relation' => 'OR', [ 'key' => 'skelstem_lead_owner', 'value' => '0', 'compare' => '=' ], [ 'key' => 'skelstem_lead_owner', 'compare' => 'NOT EXISTS' ] ];
                } else {
                    $meta_query[] = [ 'key' => 'skelstem_lead_owner', 'value' => (int) $filters['owner_id'], 'compare' => '=' ];
                }
            } elseif ( current_user_can( 'bos_view_leads' ) && ! current_user_can( 'bos_assign_leads' ) ) {
                $meta_query[] = [ 'key' => 'skelstem_lead_owner', 'value' => get_current_user_id(), 'compare' => '=' ];
            }
            $query = new \WP_Query( [
                'post_type' => 'skelstem_lead', 'post_status' => 'publish', 'posts_per_page' => 250, 'paged' => $page,
                'fields' => 'ids', 'orderby' => 'date', 'order' => 'DESC', 'no_found_rows' => false,
                'date_query' => [ [ 'after' => $filters['from'], 'before' => $filters['to'], 'inclusive' => true ] ],
                'meta_query' => count( $meta_query ) > 1 ? $meta_query : [],
            ] );
            foreach ( $query->posts as $lead_id ) {
                $lead = get_post( $lead_id );
                if ( ! $lead ) continue;
                $total++;
                $status = get_post_meta( $lead_id, 'skelstem_lead_status', true ) ?: 'new';
                if ( ! isset( $stage_labels[ $status ] ) ) $status = 'new';
                $stages[ $stage_labels[ $status ] ]++;
                $qualified_lead = in_array( $status, [ 'qualified', 'inspection_scheduled', 'negotiation', 'won' ], true );
                if ( $qualified_lead ) $qualified++;
                if ( $status === 'won' ) $won++;
                if ( $status === 'lost' ) $lost++;

                $realtor_name = trim( sanitize_text_field( get_post_meta( $lead_id, 'skelstem_lead_referral_agent', true ) ) );
                $realtor_brokerage = trim( sanitize_text_field( get_post_meta( $lead_id, 'skelstem_lead_referral_brokerage', true ) ) );
                if ( $realtor_name !== '' || $realtor_brokerage !== '' ) {
                    $referred_leads++;
                    $group_key = md5( strtolower( remove_accents( $realtor_name ) ) . "\0" . strtolower( remove_accents( $realtor_brokerage ) ) );
                    if ( ! isset( $realtor_groups[ $group_key ] ) ) {
                        $realtor_groups[ $group_key ] = [
                            'name' => $realtor_name !== '' ? $realtor_name : __( 'Name not recorded', 'skelstem' ),
                            'brokerage' => $realtor_brokerage,
                            'leads' => 0,
                            'qualified' => 0,
                            'won' => 0,
                        ];
                    }
                    $realtor_groups[ $group_key ]['leads']++;
                    if ( $qualified_lead ) $realtor_groups[ $group_key ]['qualified']++;
                    if ( $status === 'won' ) $realtor_groups[ $group_key ]['won']++;
                }

                $source = trim( sanitize_text_field( get_post_meta( $lead_id, 'skelstem_lead_source', true ) ) );
                if ( $source === '' ) $source = __( 'Unspecified', 'skelstem' );
                $source = $this->source_label( $source, $marketing_only );
                if ( ! isset( $source_groups[ $source ] ) ) $source_groups[ $source ] = [ 'leads' => 0, 'contacted' => 0, 'qualified' => 0, 'won' => 0, 'response_total' => 0, 'response_count' => 0, 'average_response' => null ];
                $source_groups[ $source ]['leads']++;
                if ( $qualified_lead ) $source_groups[ $source ]['qualified']++;
                if ( $status === 'won' ) $source_groups[ $source ]['won']++;

                $created = get_post_meta( $lead_id, 'skelstem_lead_created_at', true ) ?: $lead->post_date;
                $created_ts = $this->mysql_timestamp( $created );
                $contact_ts = $this->mysql_timestamp( get_post_meta( $lead_id, 'skelstem_lead_first_contact_at', true ) );
                if ( $contact_ts ) {
                    $contacted++;
                    $source_groups[ $source ]['contacted']++;
                    if ( $created_ts && $contact_ts >= $created_ts ) {
                        $minutes = ( $contact_ts - $created_ts ) / MINUTE_IN_SECONDS;
                        $response_total += $minutes;
                        $response_count++;
                        $source_groups[ $source ]['response_total'] += $minutes;
                        $source_groups[ $source ]['response_count']++;
                        if ( $minutes <= $sla_minutes ) $sla_met++;
                    }
                }

                $followup_ts = $this->mysql_timestamp( get_post_meta( $lead_id, 'skelstem_lead_next_follow_up', true ) );
                if ( $followup_ts && ! in_array( $status, [ 'won', 'lost' ], true ) ) {
                    if ( $followup_ts < $now->getTimestamp() ) $overdue++;
                    elseif ( $followup_ts <= $today_end->getTimestamp() ) $due_today++;
                }
            }
            $max_pages = (int) $query->max_num_pages;
            $page++;
        } while ( $page <= $max_pages );

        foreach ( $source_groups as &$source ) {
            if ( $source['response_count'] ) $source['average_response'] = $source['response_total'] / $source['response_count'];
            unset( $source['response_total'], $source['response_count'] );
        }
        unset( $source );
        uasort( $source_groups, static function ( $a, $b ) { return $b['leads'] <=> $a['leads']; } );
        uasort( $realtor_groups, static function ( $a, $b ) { return $b['leads'] <=> $a['leads']; } );

        $inspections = current_user_can( 'bos_view_leads' ) ? $this->inspection_report( $filters ) : [ 'statuses' => [], 'outcomes' => [] ];
        return [
            'total' => $total, 'contacted' => $contacted, 'qualified' => $qualified, 'won' => $won, 'lost' => $lost,
            'stages' => $stages, 'sources' => $source_groups, 'realtors' => array_values( $realtor_groups ), 'referred_leads' => $referred_leads,
            'sla_minutes' => $sla_minutes, 'sla_met' => $sla_met,
            'average_response' => $response_count ? $response_total / $response_count : null, 'response_count' => $response_count,
            'overdue_followups' => $overdue, 'today_followups' => $due_today,
            'inspection_statuses' => $inspections['statuses'], 'inspection_outcomes' => $inspections['outcomes'],
        ];
    }

    private function inspection_report( $filters ) {
        $statuses = array_fill_keys( array_values( Inspections::statuses() ), 0 );
        $outcomes = array_fill_keys( array_values( Inspections::outcomes() ), 0 );
        $outcomes[ __( 'Not recorded', 'skelstem' ) ] = 0;
        $local_start = new \DateTimeImmutable( $filters['from'] . ' 00:00:00', wp_timezone() );
        $local_end = new \DateTimeImmutable( $filters['to'] . ' 23:59:59', wp_timezone() );
        $utc = new \DateTimeZone( 'UTC' );
        $start_utc = $local_start->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
        $end_utc = $local_end->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
        $page = 1;

        do {
            $meta_query = [ 'relation' => 'AND',
                [ 'key' => 'skelstem_ins_start_utc', 'value' => [ $start_utc, $end_utc ], 'compare' => 'BETWEEN', 'type' => 'DATETIME' ],
                [ 'key' => 'skelstem_ins_deleted_at', 'compare' => 'NOT EXISTS' ],
            ];
            if ( ! current_user_can( 'bos_view_all_inspections' ) ) {
                $meta_query[] = [ 'relation' => 'OR',
                    [ 'key' => 'skelstem_ins_agent_id', 'value' => get_current_user_id(), 'compare' => '=' ],
                    [ 'key' => 'skelstem_ins_staff_id', 'value' => get_current_user_id(), 'compare' => '=' ],
                ];
            }
            $query = new \WP_Query( [ 'post_type' => Inspections::CPT, 'post_status' => 'publish', 'posts_per_page' => 250, 'paged' => $page,
                'fields' => 'ids', 'orderby' => 'date', 'order' => 'ASC', 'no_found_rows' => false, 'meta_query' => $meta_query ] );
            foreach ( $query->posts as $inspection_id ) {
                if ( get_post_meta( $inspection_id, 'skelstem_ins_deleted_at', true ) ) continue;
                if ( ! current_user_can( 'bos_view_all_inspections' ) && ! Inspections::visible_to_current_user( $inspection_id ) ) continue;
                $lead_id = (int) get_post_meta( $inspection_id, 'skelstem_ins_lead_id', true );
                if ( $filters['owner_id'] !== 'all' && current_user_can( 'bos_assign_leads' ) ) {
                    $lead_owner = (int) get_post_meta( $lead_id, 'skelstem_lead_owner', true );
                    if ( $lead_owner !== (int) $filters['owner_id'] ) continue;
                }
                $status = get_post_meta( $inspection_id, 'skelstem_ins_status', true ) ?: 'requested';
                if ( $status === 'rescheduled' ) $status = 'scheduled';
                $status_label = Inspections::statuses()[ $status ] ?? $status;
                if ( ! isset( $statuses[ $status_label ] ) ) $statuses[ $status_label ] = 0;
                $statuses[ $status_label ]++;
                $outcome = get_post_meta( $inspection_id, 'skelstem_ins_outcome', true );
                $outcome_label = Inspections::outcomes()[ $outcome ] ?? __( 'Not recorded', 'skelstem' );
                $outcomes[ $outcome_label ]++;
            }
            $max_pages = (int) $query->max_num_pages;
            $page++;
        } while ( $page <= $max_pages );

        return [ 'statuses' => $statuses, 'outcomes' => $outcomes ];
    }

    private function mysql_timestamp( $value ) {
        if ( ! $value ) return 0;
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $value, wp_timezone() );
        return $date ? $date->getTimestamp() : 0;
    }

    /** Keep arbitrary source text from appearing as a marketing report label. */
    private function source_label( $source, $marketing_only ) {
        if ( ! $marketing_only ) return $source;

        $key = strtolower( trim( preg_replace( '/[^a-z0-9]+/i', ' ', $source ) ) );
        if ( $key === 'unspecified' ) return __( 'Unspecified', 'skelstem' );

        $groups = [
            'Website' => [ 'website', 'web', 'website form', 'online form' ],
            'WhatsApp' => [ 'website whatsapp', 'whatsapp' ],
            'Referral' => [ 'referral', 'referred', 'agent referral' ],
            'Social media' => [ 'social', 'social media', 'facebook', 'facebook ads', 'instagram', 'instagram ads', 'tiktok', 'linkedin', 'twitter', 'x' ],
            'Property portal' => [ 'portal', 'property portal', 'jiji', 'propertypro', 'property pro', 'nigeria property centre', 'property centre', 'propertycentre', 'propertyfinder' ],
            'Phone / walk-in' => [ 'phone', 'call', 'walk in', 'walkin', 'office visit' ],
            'Email / campaign' => [ 'email', 'campaign', 'advert', 'advertising', 'paid ads', 'marketing' ],
        ];
        foreach ( $groups as $label => $aliases ) {
            if ( in_array( $key, $aliases, true ) ) return __( $label, 'skelstem' );
        }
        return __( 'Other', 'skelstem' );
    }

    private function day_timestamp( $date ) {
        $day = new \DateTimeImmutable( $date . ' 00:00:00', wp_timezone() );
        return $day->getTimestamp();
    }

    private function render_kpi( $label, $value, $detail, $class = '' ) {
        ?>
        <article class="bos-report-kpi <?php echo esc_attr( $class ); ?>"><span><?php echo esc_html( $label ); ?></span><strong><?php echo wp_kses_post( $value ); ?></strong><small><?php echo esc_html( $detail ); ?></small></article>
        <?php
    }

    private function render_pipeline( $stages, $total ) {
        ?>
        <div class="bos-report-table-wrap"><table class="bos-report-table"><thead><tr><th><?php esc_html_e( 'Stage', 'skelstem' ); ?></th><th><?php esc_html_e( 'Leads', 'skelstem' ); ?></th><th><?php esc_html_e( 'Share', 'skelstem' ); ?></th></tr></thead><tbody>
        <?php foreach ( $stages as $stage => $count ) : ?><tr><td><?php echo esc_html( $stage ); ?></td><td><?php echo number_format_i18n( $count ); ?></td><td><span class="bos-report-bar"><i style="width:<?php echo esc_attr( $total ? min( 100, round( $count * 100 / $total ) ) : 0 ); ?>%"></i></span><span class="bos-report-percent"><?php echo esc_html( $this->percentage( $count, $total ) ); ?></span></td></tr><?php endforeach; ?>
        <?php if ( ! $total ) : ?><tr><td colspan="3" class="bos-report-empty"><?php esc_html_e( 'No leads in this date range.', 'skelstem' ); ?></td></tr><?php endif; ?>
        </tbody></table></div>
        <?php
    }

    private function render_count_table( $title, $rows ) {
        ?>
        <h3><?php echo esc_html( $title ); ?></h3><div class="bos-report-table-wrap"><table class="bos-report-table"><thead><tr><th><?php esc_html_e( 'Category', 'skelstem' ); ?></th><th><?php esc_html_e( 'Count', 'skelstem' ); ?></th></tr></thead><tbody>
        <?php foreach ( $rows as $label => $count ) : ?><tr><td><?php echo esc_html( $label ); ?></td><td><?php echo number_format_i18n( $count ); ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php
    }

    private function render_sources( $sources, $marketing_only ) {
        ?>
        <header class="bos-report-section-heading"><div><p class="bos-eyebrow"><?php esc_html_e( 'ENQUIRY ATTRIBUTION', 'skelstem' ); ?></p><h2><?php esc_html_e( 'Source performance', 'skelstem' ); ?></h2></div><span><?php esc_html_e( 'Grouped totals only', 'skelstem' ); ?></span></header>
        <div class="bos-report-table-wrap"><table class="bos-report-table"><thead><tr><th><?php esc_html_e( 'Source', 'skelstem' ); ?></th><th><?php esc_html_e( 'Leads', 'skelstem' ); ?></th><?php if ( ! $marketing_only ) : ?><th><?php esc_html_e( 'Contacted', 'skelstem' ); ?></th><?php endif; ?><th><?php esc_html_e( 'Qualified', 'skelstem' ); ?></th><th><?php esc_html_e( 'Won', 'skelstem' ); ?></th><th><?php esc_html_e( 'Win rate', 'skelstem' ); ?></th><?php if ( ! $marketing_only ) : ?><th><?php esc_html_e( 'Avg. response', 'skelstem' ); ?></th><?php endif; ?></tr></thead><tbody>
        <?php foreach ( $sources as $source => $values ) : ?><tr><td><?php echo esc_html( $source ); ?></td><td><?php echo number_format_i18n( $values['leads'] ); ?></td><?php if ( ! $marketing_only ) : ?><td><?php echo number_format_i18n( $values['contacted'] ); ?></td><?php endif; ?><td><?php echo number_format_i18n( $values['qualified'] ); ?></td><td><?php echo number_format_i18n( $values['won'] ); ?></td><td><?php echo esc_html( $this->percentage( $values['won'], $values['leads'] ) ); ?></td><?php if ( ! $marketing_only ) : ?><td><?php echo esc_html( $this->duration( $values['average_response'] ) ); ?></td><?php endif; ?></tr><?php endforeach; ?>
        <?php if ( ! $sources ) : ?><tr><td colspan="7" class="bos-report-empty"><?php esc_html_e( 'No lead sources in this date range.', 'skelstem' ); ?></td></tr><?php endif; ?>
        </tbody></table></div>
        <?php
    }

    /** Referral names are shown only on the operations report, never on the aggregate marketing view. */
    private function render_realtor_referrals( $realtors, $referred_leads ) {
        ?>
        <header class="bos-report-section-heading"><div><p class="bos-eyebrow"><?php esc_html_e( 'PARTNER ATTRIBUTION', 'skelstem' ); ?></p><h2><?php esc_html_e( 'External realtor referrals', 'skelstem' ); ?></h2></div><span><?php printf( esc_html( _n( '%s attributed lead', '%s attributed leads', $referred_leads, 'skelstem' ) ), number_format_i18n( $referred_leads ) ); ?></span></header>
        <div class="bos-report-table-wrap"><table class="bos-report-table"><thead><tr><th><?php esc_html_e( 'Realtor', 'skelstem' ); ?></th><th><?php esc_html_e( 'Brokerage', 'skelstem' ); ?></th><th><?php esc_html_e( 'Leads', 'skelstem' ); ?></th><th><?php esc_html_e( 'Qualified', 'skelstem' ); ?></th><th><?php esc_html_e( 'Won', 'skelstem' ); ?></th><th><?php esc_html_e( 'Win rate', 'skelstem' ); ?></th></tr></thead><tbody>
        <?php foreach ( $realtors as $values ) : ?><tr><td><?php echo esc_html( $values['name'] ); ?></td><td><?php echo esc_html( $values['brokerage'] !== '' ? $values['brokerage'] : '—' ); ?></td><td><?php echo number_format_i18n( $values['leads'] ); ?></td><td><?php echo number_format_i18n( $values['qualified'] ); ?></td><td><?php echo number_format_i18n( $values['won'] ); ?></td><td><?php echo esc_html( $this->percentage( $values['won'], $values['leads'] ) ); ?></td></tr><?php endforeach; ?>
        <?php if ( ! $realtors ) : ?><tr><td colspan="6" class="bos-report-empty"><?php esc_html_e( 'No external realtor referrals were recorded in this date range.', 'skelstem' ); ?></td></tr><?php endif; ?>
        </tbody></table></div>
        <p class="description"><?php esc_html_e( 'Only leads with a saved referring realtor or brokerage are included. Results follow the selected date range and the current user’s lead access.', 'skelstem' ); ?></p>
        <?php
    }

    private function percentage( $part, $whole ) {
        return $whole ? number_format_i18n( (int) round( $part * 100 / $whole ) ) . '%' : '—';
    }

    private function duration( $minutes ) {
        if ( $minutes === null || $minutes === '' ) return '—';
        $minutes = (int) round( $minutes );
        if ( $minutes < 60 ) return sprintf( _n( '%s min', '%s mins', $minutes, 'skelstem' ), number_format_i18n( $minutes ) );
        $hours = (int) floor( $minutes / 60 );
        $rest = $minutes % 60;
        return sprintf( __( '%1$sh %2$sm', 'skelstem' ), number_format_i18n( $hours ), number_format_i18n( $rest ) );
    }

    private function csv_row( $output, $values ) {
        $safe = [];
        foreach ( $values as $value ) {
            $value = (string) $value;
            if ( preg_match( '/^[\t\r\n ]*[=+\-@]/', $value ) ) $value = "'" . $value;
            $safe[] = $value;
        }
        fputcsv( $output, $safe, ',', '"', '\\' );
    }
}

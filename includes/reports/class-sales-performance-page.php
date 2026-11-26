<?php
namespace SKELSTEM\Reports;

use SKELSTEM\Core\Permission;
use SKELSTEM\Deals\Deal_Desk;
use SKELSTEM\Leads\Inspections;

/** Manager-facing view connecting lead progression, offers, and active deals. */
class Sales_Performance_Page {
    const PAGE = 'bos-sales-performance';

    public function register() {
        add_action( 'admin_menu', [ $this, 'add_menu' ], 19 );
    }

    public function add_menu() {
        add_submenu_page( 'skelstem-dashboard', __( 'Sales Performance', 'skelstem' ), __( 'Sales Performance', 'skelstem' ), 'bos_view_deals', self::PAGE, [ $this, 'render' ] );
    }

    public function render() {
        if ( ! current_user_can( 'bos_view_deals' ) ) {
            wp_die( esc_html__( 'You cannot view sales performance.', 'skelstem' ), '', [ 'response' => 403 ] );
        }

        $filters = $this->filters();
        $data = $this->build_report( $filters );
        ?>
        <div class="wrap bos-admin-screen bos-sales-performance">
            <header class="bos-page-hero bos-sales-hero">
                <div><p class="bos-eyebrow"><?php esc_html_e( 'SALES OPERATIONS', 'skelstem' ); ?></p><h1><?php esc_html_e( 'Sales performance', 'skelstem' ); ?></h1>
                    <p><?php esc_html_e( 'A clear view of the opportunities moving through your sales pipeline and the actions that will move them forward.', 'skelstem' ); ?></p></div>
                <div class="bos-hero-actions"><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=skelstem-reports' ) ); ?>"><?php esc_html_e( 'Lead & source reports', 'skelstem' ); ?></a><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-offers-deals&view=deals' ) ); ?>"><?php esc_html_e( 'Open deals', 'skelstem' ); ?></a></div>
            </header>

            <form class="bos-sales-filters" method="get">
                <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
                <div class="bos-sales-filter-intro"><span class="dashicons dashicons-filter" aria-hidden="true"></span><div><strong><?php esc_html_e( 'Refine your view', 'skelstem' ); ?></strong><small><?php esc_html_e( 'Filter by lead creation date and owner.', 'skelstem' ); ?></small></div></div>
                <label><?php esc_html_e( 'From', 'skelstem' ); ?><input type="date" name="from" value="<?php echo esc_attr( $filters['from'] ); ?>"></label>
                <label><?php esc_html_e( 'To', 'skelstem' ); ?><input type="date" name="to" value="<?php echo esc_attr( $filters['to'] ); ?>"></label>
                <?php if ( current_user_can( 'bos_assign_leads' ) ) : ?>
                    <label><?php esc_html_e( 'Lead owner', 'skelstem' ); ?><select name="owner_id">
                        <option value="all" <?php selected( $filters['owner_id'], 'all' ); ?>><?php esc_html_e( 'All owners', 'skelstem' ); ?></option>
                        <option value="0" <?php selected( $filters['owner_id'], '0' ); ?>><?php esc_html_e( 'Unassigned', 'skelstem' ); ?></option>
                        <?php foreach ( $this->owners() as $owner ) : ?><option value="<?php echo (int) $owner->ID; ?>" <?php selected( $filters['owner_id'], (string) $owner->ID ); ?>><?php echo esc_html( $owner->display_name ); ?></option><?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
                <button class="button button-primary" type="submit"><span class="dashicons dashicons-filter" aria-hidden="true"></span><?php esc_html_e( 'Apply filters', 'skelstem' ); ?></button>
            </form>

            <?php if ( $filters['notice'] ) : ?><div class="notice notice-warning"><p><?php echo esc_html( $filters['notice'] ); ?></p></div><?php endif; ?>
            <p class="bos-sales-period-note"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><?php printf( esc_html__( 'Lead cohort: %1$s to %2$s. Deal values and actions show their current state; currencies are kept separate.', 'skelstem' ), esc_html( $filters['from'] ), esc_html( $filters['to'] ) ); ?></p>

            <section class="bos-sales-kpis" aria-label="Sales overview">
                <?php $this->kpi( __( 'Leads captured', 'skelstem' ), number_format_i18n( $data['lead_count'] ), __( 'In the selected period', 'skelstem' ), 'is-teal', 'dashicons-groups' ); ?>
                <?php $this->kpi( __( 'Qualified', 'skelstem' ), number_format_i18n( $data['qualified'] ), $this->percentage( $data['qualified'], $data['lead_count'] ) . ' ' . __( 'of captured leads', 'skelstem' ), 'is-blue', 'dashicons-yes-alt' ); ?>
                <?php $this->kpi( __( 'Offers in negotiation', 'skelstem' ), number_format_i18n( $data['negotiating_offers'] ), __( 'Submitted or countered', 'skelstem' ), 'is-amber', 'dashicons-format-chat' ); ?>
                <?php $this->kpi( __( 'Active deals', 'skelstem' ), number_format_i18n( $data['active_deals'] ), __( 'Transactions in progress', 'skelstem' ), 'is-violet', 'dashicons-chart-line' ); ?>
                <?php $this->kpi( __( 'Completed deals', 'skelstem' ), number_format_i18n( $data['completed_deals'] ), __( 'Currently marked completed', 'skelstem' ), 'is-success', 'dashicons-awards' ); ?>
            </section>

            <div class="bos-sales-grid">
                <section class="bos-sales-card">
                    <header><div><p class="bos-eyebrow"><?php esc_html_e( 'OPPORTUNITY FLOW', 'skelstem' ); ?></p><h2><?php esc_html_e( 'Lead-to-deal progression', 'skelstem' ); ?></h2><p class="bos-sales-card-subtitle"><?php esc_html_e( 'Follow the selected leads from first enquiry through to a completed transaction.', 'skelstem' ); ?></p></div><span class="bos-sales-header-count"><?php echo number_format_i18n( $data['lead_count'] ); ?> <?php esc_html_e( 'leads', 'skelstem' ); ?></span></header>
                    <?php $this->render_funnel( $data['funnel'], $data['lead_count'] ); ?>
                    <p class="description"><?php esc_html_e( 'A cohort view based on current records. Inspection and offer history remain linked to each lead; completed deals do not automatically change the lead outcome.', 'skelstem' ); ?></p>
                </section>

                <section class="bos-sales-card">
                    <header><div><p class="bos-eyebrow"><?php esc_html_e( 'CURRENT PIPELINE', 'skelstem' ); ?></p><h2><?php esc_html_e( 'Deal value', 'skelstem' ); ?></h2><p class="bos-sales-card-subtitle"><?php esc_html_e( 'Agreed amounts for deals linked to this lead group.', 'skelstem' ); ?></p></div><span class="bos-sales-header-count"><?php printf( esc_html( _n( '%s active deal', '%s active deals', $data['active_deals'], 'skelstem' ) ), number_format_i18n( $data['active_deals'] ) ); ?></span></header>
                    <?php $this->render_currency_totals( $data['active_values'], __( 'No active deal value in this cohort yet.', 'skelstem' ) ); ?>
                    <div class="bos-sales-secondary-value"><span><?php esc_html_e( 'Completed deal value', 'skelstem' ); ?></span><?php $this->render_currency_totals( $data['completed_values'], __( 'No completed deal value recorded.', 'skelstem' ) ); ?></div>
                    <p class="description"><?php esc_html_e( 'Values come from accepted offer terms and are not a sales forecast. Separate currencies are never added together.', 'skelstem' ); ?></p>
                </section>

                <section class="bos-sales-card bos-sales-card-wide">
                    <header><div><p class="bos-eyebrow"><?php esc_html_e( 'NEXT ACTIONS', 'skelstem' ); ?></p><h2><?php esc_html_e( 'Deals needing attention', 'skelstem' ); ?></h2><p class="bos-sales-card-subtitle"><?php esc_html_e( 'The next deadlines across active transactions.', 'skelstem' ); ?></p></div><div class="bos-sales-attention-summary"><span class="is-overdue"><strong><?php echo number_format_i18n( $data['overdue_actions'] ); ?></strong><?php esc_html_e( 'Overdue', 'skelstem' ); ?></span><span class="is-soon"><strong><?php echo number_format_i18n( $data['due_soon_actions'] ); ?></strong><?php esc_html_e( 'Due in 7 days', 'skelstem' ); ?></span><span><strong><?php echo number_format_i18n( $data['missing_due_actions'] ); ?></strong><?php esc_html_e( 'No due date', 'skelstem' ); ?></span></div></header>
                    <?php if ( ! $data['next_actions'] ) : ?><div class="bos-sales-empty"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><strong><?php esc_html_e( 'No active deal actions in this cohort.', 'skelstem' ); ?></strong><p><?php esc_html_e( 'New active transactions and their next steps will appear here.', 'skelstem' ); ?></p></div>
                    <?php else : ?><div class="bos-sales-table-wrap"><table class="widefat striped bos-sales-table"><thead><tr><th><?php esc_html_e( 'Lead / property', 'skelstem' ); ?></th><th><?php esc_html_e( 'Milestone', 'skelstem' ); ?></th><th><?php esc_html_e( 'Next action', 'skelstem' ); ?></th><th><?php esc_html_e( 'Owner', 'skelstem' ); ?></th><th><?php esc_html_e( 'Due', 'skelstem' ); ?></th><th></th></tr></thead><tbody>
                        <?php foreach ( $data['next_actions'] as $item ) : $deal = $item['deal']; $due = $item['due']; $owner = get_userdata( (int) $deal['owner_id'] ); $due_class = $due && $due < current_time( 'Y-m-d' ) ? 'is-overdue' : ( $due && $due <= current_datetime()->modify( '+7 days' )->format( 'Y-m-d' ) ? 'is-due-soon' : '' ); ?>
                            <tr><td data-label="<?php esc_attr_e( 'Lead / property', 'skelstem' ); ?>"><strong><?php echo esc_html( $item['lead']->post_title ); ?></strong><small><?php echo esc_html( $item['property'] ? $item['property']->post_title : __( 'Property unavailable', 'skelstem' ) ); ?></small></td><td data-label="<?php esc_attr_e( 'Milestone', 'skelstem' ); ?>"><span class="bos-sales-milestone"><?php echo esc_html( Deal_Desk::milestones()[ $deal['milestone'] ] ?? ucfirst( (string) $deal['milestone'] ) ); ?></span></td><td data-label="<?php esc_attr_e( 'Next action', 'skelstem' ); ?>"><?php echo esc_html( $deal['next_action'] ?: __( 'Next action not recorded', 'skelstem' ) ); ?></td><td data-label="<?php esc_attr_e( 'Owner', 'skelstem' ); ?>"><?php echo esc_html( $owner ? $owner->display_name : __( 'Unassigned', 'skelstem' ) ); ?></td><td data-label="<?php esc_attr_e( 'Due', 'skelstem' ); ?>"><span class="bos-sales-due <?php echo esc_attr( $due_class ); ?>"><?php echo esc_html( $due ? mysql2date( get_option( 'date_format' ), $due ) : __( 'No due date', 'skelstem' ) ); ?></span></td><td data-label="<?php esc_attr_e( 'Action', 'skelstem' ); ?>"><a class="button button-small" href="<?php echo esc_url( Deal_Desk::page_url( [ 'deal_id' => $item['id'] ] ) ); ?>"><?php esc_html_e( 'View deal', 'skelstem' ); ?><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></a></td></tr>
                        <?php endforeach; ?>
                    </tbody></table></div><?php endif; ?>
                </section>
            </div>
        </div>
        <?php
    }

    private function filters() {
        $today = current_datetime();
        $from_default = $today->modify( 'first day of this month' )->format( 'Y-m-d' );
        $to_default = $today->format( 'Y-m-d' );
        $from = sanitize_text_field( wp_unslash( $_GET['from'] ?? $from_default ) );
        $to = sanitize_text_field( wp_unslash( $_GET['to'] ?? $to_default ) );
        if ( ! $this->valid_date( $from ) ) $from = $from_default;
        if ( ! $this->valid_date( $to ) ) $to = $to_default;
        $notice = '';
        if ( $from > $to ) { $from = $to; $notice = __( 'The start date was after the end date, so the view now shows one day.', 'skelstem' ); }

        $owner_id = 'all';
        if ( current_user_can( 'bos_assign_leads' ) ) {
            $requested = sanitize_text_field( wp_unslash( $_GET['owner_id'] ?? 'all' ) );
            if ( $requested === '0' ) $owner_id = '0';
            elseif ( ctype_digit( $requested ) && $requested !== '0' && $this->valid_owner( (int) $requested ) ) $owner_id = (string) absint( $requested );
        }
        return [ 'from' => $from, 'to' => $to, 'owner_id' => $owner_id, 'notice' => $notice ];
    }

    private function valid_date( $value ) {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) return false;
        $date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
        $errors = \DateTimeImmutable::getLastErrors();
        return $date && $date->format( 'Y-m-d' ) === $value && ( ! is_array( $errors ) || ( ! $errors['warning_count'] && ! $errors['error_count'] ) );
    }

    private function owners() {
        $owners = [];
        foreach ( get_users( [ 'fields' => [ 'ID', 'display_name' ], 'number' => -1 ] ) as $user ) if ( user_can( $user->ID, 'bos_view_leads' ) ) $owners[] = $user;
        usort( $owners, static function ( $a, $b ) { return strcasecmp( $a->display_name, $b->display_name ); } );
        return $owners;
    }

    private function valid_owner( $owner_id ) {
        foreach ( $this->owners() as $owner ) if ( (int) $owner->ID === (int) $owner_id ) return true;
        return false;
    }

    private function build_report( $filters ) {
        $meta_query = [ 'relation' => 'AND' ];
        if ( current_user_can( 'bos_assign_leads' ) && $filters['owner_id'] !== 'all' ) {
            if ( $filters['owner_id'] === '0' ) $meta_query[] = [ 'relation' => 'OR', [ 'key' => 'skelstem_lead_owner', 'value' => '0', 'compare' => '=' ], [ 'key' => 'skelstem_lead_owner', 'compare' => 'NOT EXISTS' ] ];
            else $meta_query[] = [ 'key' => 'skelstem_lead_owner', 'value' => (int) $filters['owner_id'], 'compare' => '=' ];
        } elseif ( ! current_user_can( 'bos_assign_leads' ) ) {
            $meta_query[] = [ 'key' => 'skelstem_lead_owner', 'value' => get_current_user_id(), 'compare' => '=' ];
        }

        $lead_ids = [];
        $stages = [];
        $qualified = 0;
        $page = 1;
        do {
            $query = new \WP_Query( [
                'post_type' => 'skelstem_lead', 'post_status' => 'publish', 'posts_per_page' => 250, 'paged' => $page,
                'fields' => 'ids', 'orderby' => 'date', 'order' => 'DESC', 'no_found_rows' => false,
                'date_query' => [ [ 'after' => $filters['from'], 'before' => $filters['to'], 'inclusive' => true ] ],
                'meta_query' => count( $meta_query ) > 1 ? $meta_query : [],
            ] );
            foreach ( $query->posts as $lead_id ) {
                $lead_id = (int) $lead_id;
                $lead_ids[ $lead_id ] = true;
                $stage = get_post_meta( $lead_id, 'skelstem_lead_status', true ) ?: 'new';
                $stages[ $stage ] = ( $stages[ $stage ] ?? 0 ) + 1;
                if ( in_array( $stage, [ 'qualified', 'inspection_scheduled', 'negotiation', 'won' ], true ) ) $qualified++;
            }
            $max_pages = (int) $query->max_num_pages;
            $page++;
        } while ( $page <= $max_pages );

        $out = [ 'lead_count' => count( $lead_ids ), 'qualified' => $qualified, 'funnel' => [], 'negotiating_offers' => 0, 'accepted_leads' => [], 'completed_leads' => [], 'active_deals' => 0, 'completed_deals' => 0, 'cancelled_deals' => 0, 'active_values' => [], 'completed_values' => [], 'milestones' => [], 'overdue_actions' => 0, 'due_soon_actions' => 0, 'missing_due_actions' => 0, 'next_actions' => [] ];
        if ( ! $lead_ids ) return $out;

        $with_inspection = [];
        foreach ( get_posts( [ 'post_type' => Inspections::CPT, 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => true ] ) as $inspection_id ) {
            if ( get_post_meta( $inspection_id, 'skelstem_ins_deleted_at', true ) ) continue;
            $status = get_post_meta( $inspection_id, 'skelstem_ins_status', true );
            if ( ! in_array( $status, [ 'requested', 'scheduled', 'confirmed', 'completed' ], true ) ) continue;
            $lead_id = (int) get_post_meta( $inspection_id, 'skelstem_ins_lead_id', true );
            if ( isset( $lead_ids[ $lead_id ] ) ) $with_inspection[ $lead_id ] = true;
        }

        $accepted = [];
        foreach ( get_posts( [ 'post_type' => Deal_Desk::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1, 'no_found_rows' => true ] ) as $offer ) {
            $lead_id = (int) get_post_meta( $offer->ID, 'bos_offer_lead_id', true );
            if ( ! isset( $lead_ids[ $lead_id ] ) ) continue;
            $status = get_post_meta( $offer->ID, 'bos_offer_status', true );
            if ( in_array( $status, [ 'submitted', 'counter_received', 'counter_sent' ], true ) ) $out['negotiating_offers']++;
            if ( $status === 'accepted' ) $accepted[ $lead_id ] = true;
        }

        $today = current_datetime()->format( 'Y-m-d' );
        $soon = current_datetime()->modify( '+7 days' )->format( 'Y-m-d' );
        $deals = get_posts( [ 'post_type' => Deal_Desk::DEAL_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1, 'no_found_rows' => true ] );
        foreach ( $deals as $deal_post ) {
            $lead_id = (int) get_post_meta( $deal_post->ID, 'bos_deal_lead_id', true );
            if ( ! isset( $lead_ids[ $lead_id ] ) ) continue;
            $lead = get_post( $lead_id );
            if ( ! $lead || ! Permission::can( 'bos_view_leads', $lead ) || ! Permission::can( 'bos_view_deals', $lead ) ) continue;
            $status = get_post_meta( $deal_post->ID, 'bos_deal_status', true ) ?: 'active';
            $amount = (float) get_post_meta( $deal_post->ID, 'bos_deal_agreed_amount', true );
            $currency = strtoupper( sanitize_text_field( get_post_meta( $deal_post->ID, 'bos_deal_currency', true ) ?: 'NGN' ) );
            if ( $status === 'active' ) {
                $out['active_deals']++;
                $out['active_values'][ $currency ] = ( $out['active_values'][ $currency ] ?? 0 ) + $amount;
                $milestone = get_post_meta( $deal_post->ID, 'bos_deal_milestone', true ) ?: 'accepted';
                $out['milestones'][ $milestone ] = ( $out['milestones'][ $milestone ] ?? 0 ) + 1;
                $due = sanitize_text_field( get_post_meta( $deal_post->ID, 'bos_deal_next_action_due', true ) );
                if ( $due && $due < $today ) $out['overdue_actions']++;
                elseif ( $due && $due <= $soon ) $out['due_soon_actions']++;
                elseif ( ! $due ) $out['missing_due_actions']++;
                $out['next_actions'][] = [
                    'id' => (int) $deal_post->ID, 'lead' => $lead, 'property' => get_post( (int) get_post_meta( $deal_post->ID, 'bos_deal_property_id', true ) ),
                    'deal' => [ 'owner_id' => (int) get_post_meta( $deal_post->ID, 'bos_deal_owner_id', true ), 'milestone' => $milestone, 'next_action' => sanitize_text_field( get_post_meta( $deal_post->ID, 'bos_deal_next_action', true ) ) ],
                    'due' => $due,
                ];
            } elseif ( $status === 'completed' ) {
                $out['completed_deals']++;
                $out['completed_leads'][ $lead_id ] = true;
                $out['completed_values'][ $currency ] = ( $out['completed_values'][ $currency ] ?? 0 ) + $amount;
            } elseif ( $status === 'cancelled' ) {
                $out['cancelled_deals']++;
            }
        }

        $out['accepted_leads'] = $accepted;
        $out['funnel'] = [
            [ 'label' => __( 'Leads captured', 'skelstem' ), 'count' => count( $lead_ids ) ],
            [ 'label' => __( 'Qualified', 'skelstem' ), 'count' => $qualified ],
            [ 'label' => __( 'Leads with an inspection', 'skelstem' ), 'count' => count( $with_inspection ) ],
            [ 'label' => __( 'Leads with an accepted offer', 'skelstem' ), 'count' => count( $accepted ) ],
            [ 'label' => __( 'Leads with a completed deal', 'skelstem' ), 'count' => count( $out['completed_leads'] ) ],
        ];
        usort( $out['next_actions'], static function ( $a, $b ) { return strcmp( $a['due'] ?: '9999-12-31', $b['due'] ?: '9999-12-31' ); } );
        $out['next_actions'] = array_slice( $out['next_actions'], 0, 10 );
        return $out;
    }

    private function percentage( $part, $total ) {
        return $total ? number_format_i18n( ( $part / $total ) * 100, 1 ) . '%' : '—';
    }

    private function kpi( $label, $value, $hint, $class = '', $icon = 'dashicons-chart-bar' ) {
        ?><article class="bos-sales-kpi <?php echo esc_attr( $class ); ?>"><div class="bos-sales-kpi-heading"><span><?php echo esc_html( $label ); ?></span><i class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></i></div><strong><?php echo esc_html( $value ); ?></strong><small><?php echo esc_html( $hint ); ?></small></article><?php
    }

    private function render_funnel( $steps, $total ) {
        if ( ! $steps || ! $total ) { ?><div class="bos-sales-empty"><strong><?php esc_html_e( 'No leads in this date range.', 'skelstem' ); ?></strong><p><?php esc_html_e( 'Try a wider period or a different lead owner.', 'skelstem' ); ?></p></div><?php return; }
        ?><ol class="bos-sales-funnel"><?php foreach ( $steps as $index => $step ) : $width = $total ? max( 0, min( 100, ( $step['count'] / $total ) * 100 ) ) : 0; ?><li><span class="bos-sales-stage-number"><?php echo (int) $index + 1; ?></span><div class="bos-sales-stage-content"><div class="bos-sales-funnel-label"><span><?php echo esc_html( $step['label'] ); ?></span><strong><?php echo number_format_i18n( $step['count'] ); ?><small><?php echo esc_html( $this->percentage( $step['count'], $total ) ); ?></small></strong></div><div class="bos-sales-funnel-track"><span style="width:<?php echo esc_attr( number_format( $width, 1, '.', '' ) ); ?>%"></span></div></div></li><?php endforeach; ?></ol><?php
    }

    private function render_currency_totals( $totals, $empty ) {
        if ( ! $totals ) { ?><p class="bos-sales-no-value"><?php echo esc_html( $empty ); ?></p><?php return; }
        ?><ul class="bos-sales-currency-list"><?php foreach ( $totals as $currency => $amount ) : ?><li><span><?php echo esc_html( $currency ); ?></span><strong><?php echo esc_html( $this->money( $amount, $currency ) ); ?></strong></li><?php endforeach; ?></ul><?php
    }

    private function money( $amount, $currency ) {
        $symbols = [ 'NGN' => '₦', 'USD' => '$', 'GBP' => '£', 'EUR' => '€' ];
        return ( $symbols[ $currency ] ?? $currency . ' ' ) . number_format_i18n( (float) $amount, 2 );
    }
}

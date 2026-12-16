<?php
namespace SKELSTEM\Dashboard;

use SKELSTEM\Leads\Lead_View_Page;
use SKELSTEM\Leads\Leads_Service;
use SKELSTEM\Leads\Inspections;
use SKELSTEM\Core\Permission;

class Dashboard_Page {

    public function register() {
        // Register the parent and Overview before other classes add child pages.
        add_action( 'admin_menu', [ $this, 'add_menu' ], 5 );
    }

    public function add_menu() {
        add_menu_page( __( 'SKELSTEM Dashboard', 'skelstem' ), __( 'Dashboard', 'skelstem' ), 'bos_view_dashboard', 'skelstem-dashboard', [ $this, 'render' ], 'dashicons-building', 25 );
        add_submenu_page( 'skelstem-dashboard', __( 'Overview', 'skelstem' ), __( 'Overview', 'skelstem' ), 'bos_view_dashboard', 'skelstem-dashboard', [ $this, 'render' ] );
        add_submenu_page( 'skelstem-dashboard', __( 'Leads', 'skelstem' ), __( 'Leads', 'skelstem' ), 'bos_view_leads', 'edit.php?post_type=skelstem_lead' );
    }

    public function render() {
        $s      = $this->get_stats();
        $stages = Leads_Service::stages();
        $sla    = (int) ( get_option( 'skelstem_settings' )['sla_first_response'] ?? 60 );
        $today = wp_date( 'Y-m-d' );
        $todays_inspections = current_user_can( 'bos_view_inspections' ) ? Inspections::list_for_current_user( [ 'from' => $today, 'to' => $today ] ) : [];
        $inspection_attention = current_user_can( 'bos_view_inspections' ) ? Inspections::list_for_current_user( [ 'attention' => true ] ) : [];
        $recent_inspection_outcomes = current_user_can( 'bos_view_inspections' )
            ? array_slice( array_reverse( Inspections::list_for_current_user( [ 'status' => 'completed' ] ) ), 0, 5 )
            : [];
        ?>
        <div class="wrap bos-admin-screen bos-dashboard-page">
            <header class="bos-page-hero">
                <div><p class="bos-eyebrow">BROKERAGE OPERATIONS</p><h1><?php esc_html_e( 'Overview', 'skelstem' ); ?></h1><p><?php esc_html_e( 'A clear view of your team’s leads, follow-ups, and property inspections.', 'skelstem' ); ?></p></div>
                <div class="bos-hero-actions">
                    <?php if ( current_user_can( 'bos_view_leads' ) ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=skelstem_lead' ) ); ?>"><?php esc_html_e( 'View leads', 'skelstem' ); ?></a><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-follow-ups' ) ); ?>"><?php esc_html_e( 'Open follow-up queue', 'skelstem' ); ?></a><?php endif; ?>
                    <?php if ( current_user_can( 'bos_view_deals' ) ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-offers-deals' ) ); ?>"><?php esc_html_e( 'Offers & deals', 'skelstem' ); ?></a><?php endif; ?>
                    <?php if ( ! current_user_can( 'bos_view_leads' ) && current_user_can( 'bos_view_inspections' ) ) : ?><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-inspections' ) ); ?>"><?php esc_html_e( 'Open inspections', 'skelstem' ); ?></a><?php endif; ?>
                </div>
            </header>

            <?php if ( current_user_can( 'bos_view_leads' ) ) : ?>

            <div class="sk-kpis">
                <div class="sk-kpi"><span>New leads (7d)</span><b><?php echo (int) $s['new_7d']; ?></b></div>
                <div class="sk-kpi <?php echo $s['uncontacted'] ? 'alert' : ''; ?>"><span>Uncontacted</span><b><?php echo (int) $s['uncontacted']; ?></b></div>
                <div class="sk-kpi <?php echo $s['overdue'] ? 'alert' : ''; ?>"><span>Overdue follow-ups</span><b><?php echo (int) $s['overdue']; ?></b></div>
                <div class="sk-kpi"><span>Open leads</span><b><?php echo (int) $s['open']; ?></b></div>
                <div class="sk-kpi"><span>Won / Lost</span><b><?php echo (int) $s['won']; ?> / <?php echo (int) $s['lost']; ?></b></div>
            </div>

            <div class="sk-queue">
                <h2>Uncontacted leads <span class="description">(first-response target: <?php echo $sla; ?> min)</span></h2>
                <?php $this->table( $s['uncontacted_list'], 'uncontacted', $stages, $sla ); ?>
            </div>

            <div class="sk-queue">
                <h2>Overdue follow-ups</h2>
                <?php $this->table( $s['overdue_list'], 'overdue', $stages, $sla ); ?>
            </div>
            <?php endif; ?>

            <?php if ( current_user_can( 'bos_view_inspections' ) ) : ?>
            <div class="sk-queue">
                <h2>Inspection operations</h2>
                <p><strong><?php echo esc_html( Inspections::DISCLOSURE ); ?></strong></p>
                <p><strong>Today:</strong> <?php echo count( $todays_inspections ); ?> · <strong>Needs attention:</strong> <?php echo count( $inspection_attention ); ?></p>
                <?php foreach ( $todays_inspections as $inspection ) :
                    $lead = get_post( (int) $inspection->lead_id );
                    $property = get_post( (int) $inspection->property_id );
                    if ( ! $lead ) continue; ?>
                    <p><?php echo esc_html( $lead->post_title ); ?> — <?php echo esc_html( $property ? $property->post_title : 'Property unavailable' ); ?> — <?php echo esc_html( Inspections::display_time( $inspection ) ); ?> (<?php echo esc_html( Inspections::statuses()[ $inspection->status ] ?? '' ); ?>)</p>
                <?php endforeach; ?>
                <h3>Upcoming inspections</h3>
                <?php foreach ( Inspections::upcoming( 10, get_current_user_id(), current_user_can( 'bos_view_all_inspections' ) ) as $inspection ) :
                    $lead = get_post( (int) $inspection->lead_id );
                    if ( ! $lead ) continue; ?>
                    <p><?php if ( Permission::can( 'bos_view_leads', $lead ) ) : ?><a href="<?php echo esc_url( Lead_View_Page::url( $lead->ID ) ); ?>"><?php endif; ?><?php echo esc_html( $lead->post_title ); ?><?php if ( Permission::can( 'bos_view_leads', $lead ) ) : ?></a><?php endif; ?> — <?php echo esc_html( Inspections::display_time( $inspection ) ); ?> (<?php echo esc_html( Inspections::statuses()[ $inspection->status ] ?? '' ); ?>)</p>
                <?php endforeach; ?>
                <h3>Recent completed inspections</h3>
                <?php if ( ! $recent_inspection_outcomes ) : ?><p class="description">No completed inspections yet.</p><?php endif; ?>
                <?php foreach ( $recent_inspection_outcomes as $inspection ) :
                    $lead = get_post( (int) $inspection->lead_id );
                    $property = get_post( (int) $inspection->property_id );
                    if ( ! $lead ) continue; ?>
                    <p><strong><?php echo esc_html( $lead->post_title ); ?></strong> — <?php echo esc_html( $property ? $property->post_title : 'Property unavailable' ); ?> · <?php echo esc_html( Inspections::display_time( $inspection ) ); ?><br>
                    Outcome: <?php echo esc_html( Inspections::outcomes()[ $inspection->outcome ] ?? 'Not recorded' ); ?> · Next: <?php echo esc_html( Inspections::next_actions()[ $inspection->next_action ] ?? 'Not recorded' ); ?><?php if ( $inspection->feedback ) : ?><br><?php echo esc_html( $inspection->feedback ); ?><?php endif; ?></p>
                <?php endforeach; ?>
                <p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-inspections' ) ); ?>">Open inspection schedule</a></p>
            </div>
            <?php endif; ?>

            <?php if ( current_user_can( 'bos_view_leads' ) ) : ?>
            <div class="sk-queue">
                <h2>Recent leads</h2>
                <?php $this->table( $s['recent'], 'recent', $stages, $sla ); ?>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function table( $posts, $mode, $stages, $sla ) {
        if ( empty( $posts ) ) {
            echo '<p class="description">' . ( $mode === 'recent' ? 'No leads yet.' : 'Nothing here — good.' ) . '</p>';
            return;
        }
        $now = current_time( 'timestamp' );
        echo '<table class="widefat striped bos-dashboard-table"><thead><tr><th>Name</th><th>Stage</th><th>Owner</th><th>Source</th><th>' . ( $mode === 'overdue' ? 'Was due' : 'Waiting' ) . '</th><th></th></tr></thead><tbody>';
        foreach ( $posts as $p ) {
            $status  = get_post_meta( $p->ID, 'skelstem_lead_status', true ) ?: 'new';
            $owner   = (int) get_post_meta( $p->ID, 'skelstem_lead_owner', true );
            $created = get_post_meta( $p->ID, 'skelstem_lead_created_at', true ) ?: $p->post_date;
            if ( $mode === 'overdue' ) {
                $due  = strtotime( get_post_meta( $p->ID, 'skelstem_lead_next_follow_up', true ) );
                $wait = '<span class="sk-overdue">' . esc_html( human_time_diff( $due, $now ) ) . ' ago</span>';
            } else {
                $mins = (int) floor( ( $now - strtotime( $created ) ) / 60 );
                $wait = esc_html( human_time_diff( strtotime( $created ), $now ) );
                if ( $mode === 'uncontacted' && $mins > $sla ) $wait = '<span class="sk-overdue">' . $wait . ' (SLA breached)</span>';
            }
            echo '<tr>';
            echo '<td><a href="' . esc_url( Lead_View_Page::url( $p->ID ) ) . '"><strong>' . esc_html( $p->post_title ) . '</strong></a></td>';
            echo '<td>' . esc_html( $stages[ $status ] ?? $status ) . '</td>';
            echo '<td>' . ( $owner ? esc_html( get_userdata( $owner )->display_name ?? '' ) : '<span class="sk-overdue">Unassigned</span>' ) . '</td>';
            echo '<td>' . esc_html( \SKELSTEM\Leads\Leads_Service::source_label( get_post_meta( $p->ID, 'skelstem_lead_source', true ) ) ) . '</td>';
            echo '<td>' . $wait . '</td>';
            echo '<td><a class="button button-small" href="' . esc_url( Lead_View_Page::url( $p->ID ) ) . '">Open</a></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    private function query( $args ) {
        $base = [
            'post_type'      => 'skelstem_lead',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'date',
            'order'          => 'ASC',
            'no_found_rows'  => false,
        ];
        if ( ! current_user_can( 'bos_assign_leads' ) ) {
            $args['meta_query'] = array_merge( [ 'relation' => 'AND', [ 'key' => 'skelstem_lead_owner', 'value' => get_current_user_id(), 'compare' => '=' ] ], (array) ( $args['meta_query'] ?? [] ) );
        }
        return new \WP_Query( array_merge( $base, $args ) );
    }

    private function get_stats() {
        $now  = current_time( 'mysql' );
        $open = [ 'key' => 'skelstem_lead_status', 'value' => [ 'won', 'lost' ], 'compare' => 'NOT IN' ];

        $new_7d = $this->query( [ 'fields' => 'ids', 'date_query' => [ [ 'after' => '7 days ago' ] ] ] );

        $uncontacted = $this->query( [ 'posts_per_page' => 15, 'meta_query' => [
            'relation' => 'AND',
            [ 'key' => 'skelstem_lead_first_contact_at', 'compare' => 'NOT EXISTS' ],
            $open,
        ] ] );

        $overdue = $this->query( [ 'posts_per_page' => 15, 'meta_key' => 'skelstem_lead_next_follow_up', 'orderby' => 'meta_value', 'meta_query' => [
            'relation' => 'AND',
            [ 'key' => 'skelstem_lead_next_follow_up', 'value' => $now, 'compare' => '<', 'type' => 'DATETIME' ],
            $open,
        ] ] );

        $open_q = $this->query( [ 'fields' => 'ids', 'meta_query' => [ $open ] ] );
        $won    = $this->query( [ 'fields' => 'ids', 'meta_query' => [ [ 'key' => 'skelstem_lead_status', 'value' => 'won' ] ] ] );
        $lost   = $this->query( [ 'fields' => 'ids', 'meta_query' => [ [ 'key' => 'skelstem_lead_status', 'value' => 'lost' ] ] ] );
        $recent = $this->query( [ 'posts_per_page' => 10, 'order' => 'DESC' ] );

        return [
            'new_7d'           => $new_7d->found_posts,
            'uncontacted'      => $uncontacted->found_posts,
            'uncontacted_list' => $uncontacted->posts,
            'overdue'          => $overdue->found_posts,
            'overdue_list'     => $overdue->posts,
            'open'             => $open_q->found_posts,
            'won'              => $won->found_posts,
            'lost'             => $lost->found_posts,
            'recent'           => $recent->posts,
        ];
    }
}

<?php
namespace SKELSTEM\Leads;

use SKELSTEM\Core\Permission;

/** A personal and manager-scoped queue for lead follow-up commitments. */
class Follow_Up_Page {
    const PAGE = 'bos-follow-ups';

    public function register() {
        add_action( 'admin_menu', [ $this, 'add_menu' ], 15 );
    }

    public function add_menu() {
        add_submenu_page( 'skelstem-dashboard', __( 'Follow-ups', 'skelstem' ), __( 'Follow-ups', 'skelstem' ), 'bos_view_leads', self::PAGE, [ $this, 'render' ] );
    }

    public function render() {
        if ( ! current_user_can( 'bos_view_leads' ) ) wp_die( esc_html__( 'You cannot view follow-ups.', 'skelstem' ), '', [ 'response' => 403 ] );
        $bucket = sanitize_key( wp_unslash( $_GET['bucket'] ?? 'all' ) );
        if ( ! in_array( $bucket, [ 'all', 'overdue', 'today', 'upcoming' ], true ) ) $bucket = 'all';
        $search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
        $page = max( 1, absint( $_GET['paged'] ?? 1 ) );
        $query = $this->query( $bucket, $page, $search );
        $counts = [];
        foreach ( [ 'all', 'overdue', 'today', 'upcoming' ] as $key ) $counts[ $key ] = $this->query( $key, 1, $search, true )->found_posts;
        $labels = [ 'all' => __( 'All open follow-ups', 'skelstem' ), 'overdue' => __( 'Overdue', 'skelstem' ), 'today' => __( 'Due today', 'skelstem' ), 'upcoming' => __( 'Upcoming', 'skelstem' ) ];
        $message = sanitize_text_field( wp_unslash( $_GET['bosmsg'] ?? '' ) );
        $is_error = strpos( $message, 'error:' ) === 0;
        if ( strpos( $message, 'ok:' ) === 0 || $is_error ) $message = substr( $message, strpos( $message, ':' ) + 1 );
        ?>
        <div class="wrap bos-admin-screen bos-follow-up-page">
            <header class="bos-page-hero">
                <div><p class="bos-eyebrow">LEAD OPERATIONS</p><h1><?php esc_html_e( 'Follow-up workbench', 'skelstem' ); ?></h1>
                    <p><?php esc_html_e( 'Keep every promise to call, message, or send information visible until it is done.', 'skelstem' ); ?></p></div>
                <a class="button button-primary" href="<?php echo esc_url( admin_url( 'edit.php?post_type=skelstem_lead' ) ); ?>"><?php esc_html_e( 'Open leads', 'skelstem' ); ?></a>
            </header>

            <?php if ( $message ) : ?><div class="notice notice-<?php echo $is_error ? 'error' : 'success'; ?> is-dismissible"><p><?php echo esc_html( $message ); ?></p></div><?php endif; ?>

            <nav class="bos-queue-tabs" aria-label="Follow-up time range">
                <?php foreach ( $labels as $key => $label ) : $url = add_query_arg( [ 'page' => self::PAGE, 'bucket' => $key, 's' => $search ], admin_url( 'admin.php' ) ); ?>
                    <a class="<?php echo $bucket === $key ? 'is-active' : ''; ?>" href="<?php echo esc_url( $url ); ?>" <?php echo $bucket === $key ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?><span><?php echo number_format_i18n( $counts[ $key ] ); ?></span></a>
                <?php endforeach; ?>
            </nav>

            <form class="bos-queue-search" method="get"><input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>"><input type="hidden" name="bucket" value="<?php echo esc_attr( $bucket ); ?>">
                <label class="screen-reader-text" for="bos-follow-up-search"><?php esc_html_e( 'Search leads', 'skelstem' ); ?></label><input id="bos-follow-up-search" type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search lead name', 'skelstem' ); ?>">
                <button class="button" type="submit"><?php esc_html_e( 'Search', 'skelstem' ); ?></button>
            </form>

            <div class="bos-queue-heading"><h2><?php echo esc_html( $labels[ $bucket ] ); ?></h2><span><?php printf( esc_html( _n( '%s lead', '%s leads', $query->found_posts, 'skelstem' ) ), number_format_i18n( $query->found_posts ) ); ?></span></div>

            <?php if ( ! $query->posts ) : ?>
                <section class="bos-empty-state"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><h2><?php esc_html_e( 'You’re all caught up', 'skelstem' ); ?></h2><p><?php esc_html_e( 'There are no follow-ups in this view. New commitments will appear here automatically.', 'skelstem' ); ?></p></section>
            <?php else : ?>
                <div class="bos-follow-up-list">
                    <?php foreach ( $query->posts as $lead ) $this->render_item( $lead ); ?>
                </div>
                <?php if ( $query->max_num_pages > 1 ) : ?><div class="tablenav bottom"><div class="tablenav-pages"><?php echo wp_kses_post( paginate_links( [
                    'base' => add_query_arg( [ 'page' => self::PAGE, 'bucket' => $bucket, 's' => $search, 'paged' => '%#%' ], admin_url( 'admin.php' ) ),
                    'format' => '', 'current' => $page, 'total' => (int) $query->max_num_pages,
                    'prev_text' => __( '‹ Previous', 'skelstem' ), 'next_text' => __( 'Next ›', 'skelstem' ),
                ] ) ); ?></div></div><?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private function query( $bucket, $page, $search = '', $count_only = false ) {
        $today = current_datetime();
        $today_start = $today->format( 'Y-m-d' ) . ' 00:00:00';
        $today_end = $today->format( 'Y-m-d' ) . ' 23:59:59';
        $now = $today->format( 'Y-m-d H:i:s' );
        $meta = [ 'relation' => 'AND',
            [ 'key' => 'skelstem_lead_next_follow_up', 'value' => '', 'compare' => '!=' ],
            [ 'key' => 'skelstem_lead_status', 'value' => [ 'won', 'lost' ], 'compare' => 'NOT IN' ],
        ];
        if ( $bucket === 'overdue' ) $meta[] = [ 'key' => 'skelstem_lead_next_follow_up', 'value' => $now, 'compare' => '<', 'type' => 'DATETIME' ];
        elseif ( $bucket === 'today' ) $meta[] = [ 'key' => 'skelstem_lead_next_follow_up', 'value' => [ $now, $today_end ], 'compare' => 'BETWEEN', 'type' => 'DATETIME' ];
        elseif ( $bucket === 'upcoming' ) $meta[] = [ 'key' => 'skelstem_lead_next_follow_up', 'value' => $today_end, 'compare' => '>', 'type' => 'DATETIME' ];

        if ( ! current_user_can( 'bos_assign_leads' ) ) $meta[] = [ 'key' => 'skelstem_lead_owner', 'value' => get_current_user_id(), 'compare' => '=' ];
        return new \WP_Query( [
            'post_type' => 'skelstem_lead', 'post_status' => 'publish',
            'posts_per_page' => $count_only ? 1 : 30, 'paged' => max( 1, (int) $page ),
            'orderby' => 'meta_value', 'meta_key' => 'skelstem_lead_next_follow_up', 'order' => 'ASC',
            'meta_query' => $meta, 's' => $search, 'no_found_rows' => false,
        ] );
    }

    private function render_item( $lead ) {
        if ( ! Permission::can( 'bos_view_leads', $lead ) ) return;
        $can_edit = Permission::can( 'bos_edit_leads', $lead );
        $id = (int) $lead->ID;
        $due_value = get_post_meta( $id, 'skelstem_lead_next_follow_up', true );
        $due = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $due_value, wp_timezone() );
        if ( ! $due ) return;
        $due_ts = $due->getTimestamp();
        $now = current_datetime()->getTimestamp();
        $overdue = $due_ts < $now;
        $today = wp_date( 'Y-m-d', $due_ts ) === current_datetime()->format( 'Y-m-d' );
        $owner = (int) get_post_meta( $id, 'skelstem_lead_owner', true );
        $action = get_post_meta( $id, 'skelstem_lead_next_action', true );
        $stage = get_post_meta( $id, 'skelstem_lead_status', true ) ?: 'new';
        $stage_label = Leads_Service::stages()[ $stage ] ?? $stage;
        $class = $overdue ? 'is-overdue' : ( $today ? 'is-today' : '' );
        ?>
        <article class="bos-follow-up-item <?php echo esc_attr( $class ); ?>">
            <div class="bos-follow-up-date"><strong><?php echo esc_html( wp_date( 'j', $due_ts ) ); ?></strong><span><?php echo esc_html( wp_date( 'M', $due_ts ) ); ?></span></div>
            <div class="bos-follow-up-main"><div class="bos-follow-up-topline"><h3><a href="<?php echo esc_url( Lead_View_Page::url( $id ) ); ?>"><?php echo esc_html( $lead->post_title ); ?></a></h3><span class="bos-lead-stage stage-<?php echo esc_attr( sanitize_html_class( $stage ) ); ?>"><?php echo esc_html( $stage_label ); ?></span></div>
                <p class="bos-follow-up-details"><strong class="<?php echo $overdue ? 'bos-overdue-text' : ''; ?>"><?php echo esc_html( wp_date( 'D j M, g:i A', $due_ts ) ); ?></strong><?php if ( $overdue ) : ?> <span class="bos-overdue-text">· <?php echo esc_html( human_time_diff( $due_ts, $now ) . ' overdue' ); ?></span><?php elseif ( $today ) : ?> <span class="bos-due-today">· <?php esc_html_e( 'Due today', 'skelstem' ); ?></span><?php endif; ?><?php if ( $action ) : ?><span class="bos-action-label">· <?php echo esc_html( $action ); ?></span><?php endif; ?><?php if ( $owner ) : ?><span class="bos-owner-label">· <?php echo esc_html( get_the_author_meta( 'display_name', $owner ) ); ?></span><?php endif; ?></p>
            </div>
            <div class="bos-follow-up-actions">
                <?php if ( $can_edit ) : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="skelstem_lead_action"><input type="hidden" name="lead_id" value="<?php echo $id; ?>"><input type="hidden" name="do" value="follow_up_done"><input type="hidden" name="return_to" value="follow-ups"><input type="hidden" name="return_bucket" value="<?php echo esc_attr( sanitize_key( wp_unslash( $_GET['bucket'] ?? 'all' ) ) ); ?>">
                    <?php wp_nonce_field( 'skelstem_lead_action_' . $id ); ?>
                    <button type="submit" class="button button-primary"><?php esc_html_e( 'Mark done', 'skelstem' ); ?></button>
                </form>
                <details class="bos-follow-up-reschedule">
                    <summary class="button"><?php esc_html_e( 'Reschedule', 'skelstem' ); ?></summary>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <input type="hidden" name="action" value="skelstem_lead_action"><input type="hidden" name="lead_id" value="<?php echo $id; ?>"><input type="hidden" name="do" value="follow_up"><input type="hidden" name="return_to" value="follow-ups"><input type="hidden" name="return_bucket" value="<?php echo esc_attr( sanitize_key( wp_unslash( $_GET['bucket'] ?? 'all' ) ) ); ?>">
                        <?php wp_nonce_field( 'skelstem_lead_action_' . $id ); ?>
                        <label><?php esc_html_e( 'New date and time', 'skelstem' ); ?><input type="datetime-local" name="follow_up_at" value="<?php echo esc_attr( $due->format( 'Y-m-d\\TH:i' ) ); ?>" required></label>
                        <label><?php esc_html_e( 'Next action', 'skelstem' ); ?><input type="text" name="next_action" value="<?php echo esc_attr( $action ); ?>" maxlength="250" required></label>
                        <button type="submit" class="button button-primary"><?php esc_html_e( 'Save new time', 'skelstem' ); ?></button>
                    </form>
                </details>
                <?php endif; ?>
                <a class="button" href="<?php echo esc_url( Lead_View_Page::url( $id ) ); ?>"><?php esc_html_e( 'Open lead', 'skelstem' ); ?></a>
            </div>
        </article>
        <?php
    }
}

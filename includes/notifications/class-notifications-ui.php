<?php
namespace SKELSTEM\Notifications;

class Notifications_UI {

    public function register() {
        add_action( 'admin_menu', [ $this, 'menu' ], 999 );
        add_action( 'admin_bar_menu', [ $this, 'admin_bar' ], 80 );
        add_action( 'admin_notices', [ $this, 'notice' ] );
        add_action( 'admin_post_skelstem_notif_open', [ $this, 'open' ] );
        add_action( 'admin_post_skelstem_notif_read_all', [ $this, 'read_all' ] );
        add_action( 'show_user_profile', [ $this, 'profile_field' ] );
        add_action( 'edit_user_profile', [ $this, 'profile_field' ] );
        add_action( 'personal_options_update', [ $this, 'profile_save' ] );
        add_action( 'edit_user_profile_update', [ $this, 'profile_save' ] );
    }

    public static function url() { return admin_url( 'admin.php?page=skelstem-notifications' ); }

    public function menu() {
        add_submenu_page( 'skelstem-dashboard', __( 'Notifications', 'skelstem' ), __( 'Notifications', 'skelstem' ), 'bos_view_dashboard', 'skelstem-notifications', [ $this, 'render' ] );
    }

    public function admin_bar( $bar ) {
        if ( ! current_user_can( 'bos_view_dashboard' ) ) return;
        $n = Notifications::unread_count( get_current_user_id() );
        $bar->add_node( [
            'id'    => 'skelstem-bell',
            'title' => '<span class="ab-icon dashicons dashicons-bell" style="top:2px"></span><span class="ab-label">' . ( $n ? '<span style="background:#d63638;color:#fff;border-radius:9px;padding:0 6px;font-size:11px;font-weight:600;margin-left:2px">' . $n . '</span>' : '' ) . '</span>',
            'href'  => self::url(),
            'meta'  => [ 'title' => $n ? $n . ' unread notification(s)' : 'Notifications' ],
        ] );
    }

    public function notice() {
        $screen = get_current_screen();
        if ( ! $screen || strpos( $screen->id, 'skelstem' ) === false || strpos( $screen->id, 'skelstem-notifications' ) !== false ) return;
        if ( ! current_user_can( 'bos_view_dashboard' ) ) return;
        $n = Notifications::unread_count( get_current_user_id() );
        if ( ! $n ) return;
        echo '<div class="notice notice-info"><p>You have <strong>' . (int) $n . '</strong> unread notification' . ( $n > 1 ? 's' : '' ) . '. <a href="' . esc_url( self::url() ) . '">View</a></p></div>';
    }

    public function open() {
        $id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
        check_admin_referer( 'skelstem_notif_' . $id );
        if ( ! Notifications::mark_read( $id, get_current_user_id() ) ) {
            wp_die( esc_html__( 'This notification is not available to your account.', 'skelstem' ), '', [ 'response' => 403 ] );
        }
        $url = Notifications::link_for(
            get_post_meta( $id, 'skelstem_notif_ref_type', true ),
            (int) get_post_meta( $id, 'skelstem_notif_ref_id', true ),
            get_post_meta( $id, 'skelstem_notif_type', true ),
            get_current_user_id()
        );
        wp_safe_redirect( $url );
        exit;
    }

    public function read_all() {
        check_admin_referer( 'skelstem_notif_read_all' );
        Notifications::mark_all_read( get_current_user_id() );
        wp_safe_redirect( self::url() );
        exit;
    }

    public function render() {
        $items = Notifications::for_user( get_current_user_id() );
        $unread = Notifications::unread_count( get_current_user_id() );
        ?>
        <div class="wrap bos-admin-screen bos-notifications-page">
            <header class="bos-page-hero">
                <div><p class="bos-eyebrow">YOUR INBOX</p><h1><?php esc_html_e( 'Notifications', 'skelstem' ); ?></h1>
                    <p><?php esc_html_e( 'Stay up to date on new leads, assigned work, and appointment changes.', 'skelstem' ); ?></p></div>
                <?php if ( $unread ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="skelstem_notif_read_all">
                    <?php wp_nonce_field( 'skelstem_notif_read_all' ); ?>
                    <button class="button"><?php esc_html_e( 'Mark all as read', 'skelstem' ); ?></button>
                </form><?php endif; ?>
            </header>
            <?php if ( ! $items ) : ?>
                <section class="bos-empty-state"><span class="dashicons dashicons-bell" aria-hidden="true"></span><h2><?php esc_html_e( 'You’re all caught up', 'skelstem' ); ?></h2><p><?php esc_html_e( 'New activity for your team will appear here.', 'skelstem' ); ?></p></section>
            <?php else : ?>
            <div class="bos-notification-list">
                <?php foreach ( $items as $n ) :
                    $open = wp_nonce_url( admin_url( 'admin-post.php?action=skelstem_notif_open&id=' . $n['id'] ), 'skelstem_notif_' . $n['id'] ); ?>
                    <article class="bos-notification-item <?php echo $n['read_at'] ? 'is-read' : 'is-unread'; ?>">
                        <span class="bos-notification-icon dashicons <?php echo strpos( $n['type'], 'inspection' ) === 0 ? 'dashicons-calendar-alt' : ( strpos( $n['type'], 'deal' ) === 0 || strpos( $n['type'], 'offer' ) === 0 ? 'dashicons-money-alt' : 'dashicons-admin-users' ); ?>" aria-hidden="true"></span>
                        <div class="bos-notification-copy"><span class="bos-notification-kind"><?php echo strpos( $n['type'], 'inspection' ) === 0 ? esc_html__( 'Inspection update', 'skelstem' ) : ( strpos( $n['type'], 'deal' ) === 0 || strpos( $n['type'], 'offer' ) === 0 ? esc_html__( 'Offer & deal update', 'skelstem' ) : esc_html__( 'Lead update', 'skelstem' ) ); ?></span><p><a href="<?php echo esc_url( $open ); ?>"><?php echo esc_html( $n['message'] ); ?></a></p></div>
                        <time class="bos-notification-time" datetime="<?php echo esc_attr( mysql2date( DATE_W3C, $n['created_at'] ) ); ?>"><?php echo esc_html( human_time_diff( strtotime( $n['created_at'] ), current_time( 'timestamp' ) ) ); ?> <?php esc_html_e( 'ago', 'skelstem' ); ?></time>
                        <?php if ( ! $n['read_at'] ) : ?><span class="bos-unread-dot" aria-label="<?php esc_attr_e( 'Unread', 'skelstem' ); ?>"></span><?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /* ---------- Profile: notification preferences ---------- */

    public function profile_field( $user ) {
        $can_receive_alerts = user_can( $user->ID, 'bos_view_dashboard' ) || user_can( $user->ID, 'bos_view_inspections' );
        $can_receive_digest = Digest::user_is_eligible( $user->ID );
        if ( ! $can_receive_alerts && ! $can_receive_digest ) return;
        $preferences = User_Preferences::for_user( $user->ID );
        $out = (bool) get_user_meta( $user->ID, 'skelstem_digest_opt_out', true );
        ?>
        <h2>Brokerage OS notifications</h2>
        <?php if ( $can_receive_alerts ) : ?><input type="hidden" name="bos_notification_preferences_form" value="1"><?php endif; ?>
        <table class="form-table">
            <?php if ( $can_receive_alerts ) : ?>
                <tr><th>In-app alerts</th><td><label><input type="checkbox" name="bos_notification_preferences[in_app_alerts]" value="1" <?php checked( $preferences['in_app_alerts'] ); ?>> Show new Brokerage OS alerts in my dashboard inbox</label></td></tr>
                <tr><th>Inspection updates</th><td><label><input type="checkbox" name="bos_notification_preferences[inspection_update_emails]" value="1" <?php checked( $preferences['inspection_update_emails'] ); ?>> Email me when an assigned inspection is scheduled or changed</label></td></tr>
                <tr><th>Inspection reminders</th><td><label><input type="checkbox" name="bos_notification_preferences[inspection_reminder_emails]" value="1" <?php checked( $preferences['inspection_reminder_emails'] ); ?>> Email me before my scheduled inspections</label></td></tr>
                <tr><th>Lead assignment emails</th><td><label><input type="checkbox" name="bos_notification_preferences[lead_assignment_emails]" value="1" <?php checked( $preferences['lead_assignment_emails'] ); ?>> Email me when a lead is assigned, reassigned, or moved away</label></td></tr>
            <?php endif; ?>
            <?php if ( $can_receive_digest ) : ?>
                <tr><th>Daily management digest</th><td>
                    <label><input type="checkbox" name="skelstem_digest_opt_in" value="1" <?php checked( ! $out ); ?>> Receive the daily operations digest (sent at <?php echo esc_html( Digest::settings()['send_time'] ); ?>, site time)</label>
                    <p class="description">These choices affect staff notifications. Appointment confirmations and updates sent to prospects are unchanged.</p>
                </td></tr>
            <?php endif; ?>
        </table>
        <?php
    }

    public function profile_save( $user_id ) {
        if ( ! current_user_can( 'edit_user', $user_id ) ) return;
        if ( ! empty( $_POST['bos_notification_preferences_form'] ) ) {
            $input = isset( $_POST['bos_notification_preferences'] ) ? wp_unslash( $_POST['bos_notification_preferences'] ) : [];
            User_Preferences::save( $user_id, $input );
        }
        if ( Digest::user_is_eligible( $user_id ) ) {
            update_user_meta( $user_id, 'skelstem_digest_opt_out', empty( $_POST['skelstem_digest_opt_in'] ) ? 1 : 0 );
        }
    }
}

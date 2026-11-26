<?php
namespace SKELSTEM\Notifications;

use SKELSTEM\Leads\Inspections;

/** Manager-facing queue for inspection reminders that need delivery attention. */
class Reminder_Monitor {
    const PAGE = 'skelstem-delivery-monitor';
    const RETRY_ACTION = 'bos_retry_inspection_reminder';
    const ALLOWED_HOURS = [ 48, 24, 12, 2, 1 ];

    public function register() {
        add_action( 'admin_menu', [ $this, 'menu' ], 999 );
        add_action( 'admin_post_' . self::RETRY_ACTION, [ $this, 'retry' ] );
    }

    public function menu() {
        add_submenu_page(
            'skelstem-dashboard',
            __( 'Reminder delivery monitor', 'skelstem' ),
            __( 'Delivery monitor', 'skelstem' ),
            'bos_view_all_inspections',
            self::PAGE,
            [ $this, 'render' ]
        );
    }

    private static function configured_hours() {
        $settings = get_option( 'skelstem_settings', [] );
        $hours = isset( $settings['inspection_reminders'] ) && is_array( $settings['inspection_reminders'] )
            ? $settings['inspection_reminders']
            : [ 24, 2 ];
        return array_values( array_unique( array_filter( array_map( 'absint', $hours ), static function ( $value ) {
            return in_array( $value, self::ALLOWED_HOURS, true );
        } ) ) );
    }

    /** Return failed deliveries for active appointments, with their queued retry state. */
    public static function failed_events() {
        $hours = self::configured_hours();
        if ( ! $hours ) return [];

        $reminders = [ 'relation' => 'OR' ];
        foreach ( $hours as $offset ) {
            $reminders[] = [
                'key'     => 'skelstem_ins_reminder_' . (int) $offset,
                'value'   => '"status";s:6:"failed"',
                'compare' => 'LIKE',
            ];
        }
        $ids = get_posts( [
            'post_type'      => Inspections::CPT,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'meta_query'     => [
                'relation' => 'AND',
                [ 'key' => 'skelstem_ins_status', 'value' => [ 'scheduled', 'confirmed', 'rescheduled' ], 'compare' => 'IN' ],
                [ 'key' => 'skelstem_ins_deleted_at', 'compare' => 'NOT EXISTS' ],
                $reminders,
            ],
        ] );

        $events = [];
        foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
            $status = get_post_meta( $id, 'skelstem_ins_status', true );
            if ( $status === 'rescheduled' ) $status = 'scheduled';
            if ( ! in_array( $status, [ 'scheduled', 'confirmed' ], true ) ) continue;

            $lead_id = absint( get_post_meta( $id, 'skelstem_ins_lead_id', true ) );
            $property_id = absint( get_post_meta( $id, 'skelstem_ins_property_id', true ) );
            $start = get_post_meta( $id, 'skelstem_ins_start_utc', true );
            $row = (object) [
                'start_utc' => $start,
                'timezone'  => get_post_meta( $id, 'skelstem_ins_timezone', true ) ?: wp_timezone_string(),
            ];
            $lead_email = $lead_id ? sanitize_email( get_post_meta( $lead_id, 'skelstem_lead_email', true ) ) : '';
            $recipients = [];
            foreach ( [
                'Agent'              => absint( get_post_meta( $id, 'skelstem_ins_agent_id', true ) ),
                'Inspection officer' => absint( get_post_meta( $id, 'skelstem_ins_staff_id', true ) ),
            ] as $role => $user_id ) {
                if ( ! $user_id ) continue;
                $key = 'user_' . $user_id;
                $user = get_userdata( $user_id );
                $recipients[ $key ] = [
                    'label'  => $role,
                    'name'   => $user ? $user->display_name : 'Removed user',
                    'status' => '',
                ];
            }

            foreach ( $hours as $offset ) {
                $meta_key = 'skelstem_ins_reminder_' . (int) $offset;
                $delivery = get_post_meta( $id, $meta_key, true );
                if ( ! is_array( $delivery ) || ( $delivery['status'] ?? '' ) !== 'failed' ) continue;
                $recipients_for_event = $recipients;
                foreach ( $recipients_for_event as $key => $recipient ) {
                    $recipients_for_event[ $key ]['status'] = $delivery['delivery'][ $key ] ?? 'pending';
                }
                $prospect_status = '';
                if ( $status === 'confirmed' && $lead_email ) {
                    $prospect_status = $delivery['delivery']['prospect'] ?? 'pending';
                }
                $events[] = [
                    'inspection_id'      => (int) $id,
                    'property'           => $property_id ? get_the_title( $property_id ) : '',
                    'appointment'        => $start ? Inspections::display_time( $row ) : '',
                    'hours'              => (int) $offset,
                    'attempts'           => (int) ( $delivery['attempt'] ?? 0 ),
                    'at'                 => sanitize_text_field( $delivery['at'] ?? '' ),
                    'recipients'         => $recipients_for_event,
                    'prospect_status'    => $prospect_status,
                    'retry_at'           => wp_next_scheduled( 'bos_inspection_reminder', [ (int) $id, (int) $offset ] ),
                ];
            }
        }
        usort( $events, static function ( $a, $b ) {
            return strcmp( $b['at'], $a['at'] );
        } );
        return $events;
    }

    public function retry() {
        if ( ! current_user_can( 'bos_view_all_inspections' ) || ! current_user_can( 'bos_manage_inspections' ) ) {
            wp_die( esc_html__( 'You are not allowed to retry inspection reminders.', 'skelstem' ), '', [ 'response' => 403 ] );
        }
        $id = absint( $_POST['inspection_id'] ?? 0 );
        $hours = absint( $_POST['hours'] ?? 0 );
        check_admin_referer( 'bos_retry_inspection_reminder_' . $id . '_' . $hours );

        $key = 'skelstem_ins_reminder_' . $hours;
        $delivery = get_post_meta( $id, $key, true );
        $status = get_post_meta( $id, 'skelstem_ins_status', true );
        $valid = in_array( $hours, self::configured_hours(), true )
            && get_post_type( $id ) === Inspections::CPT
            && in_array( $status, [ 'scheduled', 'confirmed', 'rescheduled' ], true )
            && ! get_post_meta( $id, 'skelstem_ins_deleted_at', true )
            && is_array( $delivery )
            && ( $delivery['status'] ?? '' ) === 'failed';

        if ( ! $valid ) {
            $result = 'invalid';
        } elseif ( wp_next_scheduled( 'bos_inspection_reminder', [ $id, $hours ] ) ) {
            $result = 'queued';
        } else {
            ( new Inspections() )->send_reminder( $id, $hours );
            $after = get_post_meta( $id, $key, true );
            $result = ( $after['status'] ?? '' ) === 'sent' ? 'sent'
                : ( wp_next_scheduled( 'bos_inspection_reminder', [ $id, $hours ] ) ? 'queued' : 'failed' );
        }

        wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'delivery_notice' => $result ], admin_url( 'admin.php' ) ) );
        exit;
    }

    public function render() {
        if ( ! current_user_can( 'bos_view_all_inspections' ) ) {
            wp_die( esc_html__( 'You are not allowed to view reminder deliveries.', 'skelstem' ), '', [ 'response' => 403 ] );
        }
        $events = self::failed_events();
        $queued = count( array_filter( $events, static function ( $event ) { return ! empty( $event['retry_at'] ); } ) );
        $attention = count( $events ) - $queued;
        $notices = [
            'sent'    => [ 'success', 'Retry completed. The reminder was accepted by WordPress mail.' ],
            'queued'  => [ 'info', 'An automatic retry is already queued. Check back after its next run.' ],
            'failed'  => [ 'error', 'The retry failed again. Review the recipient settings and mail delivery setup.' ],
            'invalid' => [ 'warning', 'This reminder is no longer eligible for manual retry.' ],
        ];
        $notice = sanitize_key( $_GET['delivery_notice'] ?? '' );
        ?>
        <div class="wrap bos-admin-screen bos-delivery-monitor">
            <header class="bos-page-hero">
                <div><p class="bos-eyebrow">INSPECTION OPERATIONS</p><h1><?php esc_html_e( 'Reminder delivery monitor', 'skelstem' ); ?></h1>
                    <p><?php esc_html_e( 'Track failed inspection reminders, see whether an automatic retry is queued, and retry exhausted deliveries when the email issue is resolved.', 'skelstem' ); ?></p></div>
                <a class="button" href="<?php echo esc_url( Inspections::admin_url() ); ?>"><?php esc_html_e( 'View inspections', 'skelstem' ); ?></a>
            </header>

            <?php if ( isset( $notices[ $notice ] ) ) : ?>
                <div class="notice notice-<?php echo esc_attr( $notices[ $notice ][0] ); ?> is-dismissible"><p><?php echo esc_html( $notices[ $notice ][1] ); ?></p></div>
            <?php endif; ?>

            <div class="bos-report-kpis bos-delivery-kpis">
                <article class="bos-report-kpi <?php echo $events ? 'is-alert' : 'is-success'; ?>"><span>Failed reminders</span><strong><?php echo (int) count( $events ); ?></strong><small>Active scheduled or confirmed inspections</small></article>
                <article class="bos-report-kpi"><span>Automatic retry queued</span><strong><?php echo (int) $queued; ?></strong><small>WordPress will retry after the scheduled time</small></article>
                <article class="bos-report-kpi"><span>Needs attention</span><strong><?php echo (int) $attention; ?></strong><small>No automatic retry is currently queued</small></article>
            </div>

            <?php if ( ! $events ) : ?>
                <section class="bos-empty-state"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><h2><?php esc_html_e( 'No failed inspection reminders', 'skelstem' ); ?></h2><p><?php esc_html_e( 'When a scheduled reminder cannot be delivered after its automatic retries, it will appear here.', 'skelstem' ); ?></p></section>
            <?php else : ?>
                <section class="bos-report-card bos-delivery-card">
                    <header><div><p class="bos-eyebrow">DELIVERY QUEUE</p><h2><?php esc_html_e( 'Reminder attempts requiring review', 'skelstem' ); ?></h2></div><span><?php echo esc_html( count( $events ) . ' item' . ( count( $events ) === 1 ? '' : 's' ) ); ?></span></header>
                    <div class="bos-report-table-wrap">
                        <table class="bos-report-table bos-delivery-table">
                            <thead><tr><th>Inspection</th><th>Reminder</th><th>Recipients</th><th>Attempts</th><th>Status and action</th></tr></thead>
                            <tbody>
                                <?php foreach ( $events as $event ) : ?>
                                    <tr>
                                        <td>
                                            <a href="<?php echo esc_url( Inspections::admin_url( $event['inspection_id'] ) ); ?>"><strong>Inspection #<?php echo (int) $event['inspection_id']; ?></strong></a>
                                            <span class="bos-delivery-property"><?php echo esc_html( $event['property'] ?: 'Property record unavailable' ); ?></span>
                                            <span class="bos-delivery-time"><?php echo esc_html( $event['appointment'] ?: 'Appointment time unavailable' ); ?></span>
                                        </td>
                                        <td><?php echo esc_html( $event['hours'] . ( $event['hours'] === 1 ? ' hour' : ' hours' ) . ' before' ); ?></td>
                                        <td>
                                            <ul class="bos-delivery-recipients">
                                                <?php if ( $event['prospect_status'] ) : ?><li><span>Prospect</span><b class="is-<?php echo esc_attr( sanitize_html_class( $event['prospect_status'] ) ); ?>"><?php echo esc_html( ucfirst( $event['prospect_status'] ) ); ?></b></li><?php endif; ?>
                                                <?php foreach ( $event['recipients'] as $recipient ) : ?>
                                                    <?php $recipient_status = $recipient['status'] ?: 'pending'; ?>
                                                    <li><span><?php echo esc_html( $recipient['label'] . ': ' . $recipient['name'] ); ?></span><b class="is-<?php echo esc_attr( sanitize_html_class( $recipient_status ) ); ?>"><?php echo esc_html( $recipient_status === 'skipped' ? 'Opted out / unavailable' : ucfirst( $recipient_status ) ); ?></b></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </td>
                                        <td><?php echo (int) $event['attempts']; ?><span class="bos-delivery-time">attempt<?php echo $event['attempts'] === 1 ? '' : 's'; ?></span><?php if ( $event['at'] ) : ?><span class="bos-delivery-time">Last: <?php echo esc_html( mysql2date( 'M j, g:i a', $event['at'] ) ); ?></span><?php endif; ?></td>
                                        <td>
                                            <?php if ( $event['retry_at'] ) : ?>
                                                <span class="bos-delivery-status is-queued">Retry queued</span><span class="bos-delivery-time"><?php echo esc_html( wp_date( 'M j, g:i a', $event['retry_at'] ) ); ?></span>
                                            <?php else : ?>
                                                <span class="bos-delivery-status is-attention">Needs attention</span>
                                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                                    <input type="hidden" name="action" value="<?php echo esc_attr( self::RETRY_ACTION ); ?>">
                                                    <input type="hidden" name="inspection_id" value="<?php echo (int) $event['inspection_id']; ?>">
                                                    <input type="hidden" name="hours" value="<?php echo (int) $event['hours']; ?>">
                                                    <?php wp_nonce_field( 'bos_retry_inspection_reminder_' . $event['inspection_id'] . '_' . $event['hours'] ); ?>
                                                    <button class="button button-secondary"><?php esc_html_e( 'Retry now', 'skelstem' ); ?></button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="bos-report-footnote"><?php esc_html_e( 'Delivery status reflects WordPress mail acceptance. Ask the recipient to confirm receipt if your mail provider delivers asynchronously.', 'skelstem' ); ?></p>
                </section>
            <?php endif; ?>
        </div>
        <?php
    }
}

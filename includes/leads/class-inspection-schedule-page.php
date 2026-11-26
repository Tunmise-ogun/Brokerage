<?php
namespace SKELSTEM\Leads;

use SKELSTEM\Core\Permission;

/** Assigned inspection worklist for agents, coordinators and managers. */
class Inspection_Schedule_Page {
    private $hook = '';

    public function register() {
        add_action( 'admin_menu', [ $this, 'add_menu' ], 10 );
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
        add_action( 'admin_post_skelstem_inspection_calendar_export', [ $this, 'export_ics' ] );
    }

    public function add_menu() {
        $this->hook = add_submenu_page( 'skelstem-dashboard', __( 'Inspections', 'skelstem' ), __( 'Inspections', 'skelstem' ),
            'bos_view_inspections', 'bos-inspections', [ $this, 'render' ] );
    }

    public function assets( $hook ) {
        if ( ! $this->hook || $hook !== $this->hook ) return;
        wp_enqueue_style( 'bos-inspection-admin', SKELSTEM_PLUGIN_URL . 'assets/css/inspection-admin.css', [], SKELSTEM_VERSION );
    }

    public function render() {
        if ( ! current_user_can( 'bos_view_inspections' ) ) wp_die( esc_html__( 'You cannot view inspections.', 'skelstem' ), '', [ 'response' => 403 ] );

        $section = sanitize_key( wp_unslash( $_GET['view'] ?? 'active' ) );
        $view = $section === 'trash' ? 'trash' : 'active';
        $calendar_mode = $view === 'active' && ! absint( $_GET['inspection_id'] ?? 0 ) && $section === 'calendar';
        $can_delete = current_user_can( 'bos_delete_inspections' );
        if ( $view === 'trash' && ! $can_delete ) wp_die( esc_html__( 'You cannot view recently deleted inspections.', 'skelstem' ), '', [ 'response' => 403 ] );
        $filters = [
            'status' => sanitize_key( wp_unslash( $_GET['status'] ?? '' ) ),
            'from' => sanitize_text_field( wp_unslash( $_GET['from'] ?? '' ) ),
            'to' => sanitize_text_field( wp_unslash( $_GET['to'] ?? '' ) ),
            'property' => absint( $_GET['property'] ?? 0 ),
            'agent' => absint( $_GET['agent'] ?? 0 ),
            'search' => sanitize_text_field( wp_unslash( $_GET['search'] ?? '' ) ),
            'attention' => ! empty( $_GET['attention'] ),
            'deleted' => $view === 'trash',
        ];
        $month = $this->calendar_month( $calendar_mode ? ( $_GET['month'] ?? '' ) : ( $filters['from'] ?: '' ) );
        $month_value = $month->format( 'Y-m' );
        if ( $calendar_mode ) {
            $filters['from'] = $month->format( 'Y-m-01' );
            $filters['to'] = $month->modify( 'last day of this month' )->format( 'Y-m-d' );
        }
        $focus_id = $view === 'active' ? absint( $_GET['inspection_id'] ?? 0 ) : 0;
        $rows = Inspections::list_for_current_user( $focus_id ? [ 'deleted' => false ] : $filters );
        if ( $focus_id ) {
            $focused = null;
            foreach ( $rows as $row ) if ( (int) $row->ID === $focus_id ) { $focused = $row; break; }
            if ( ! $focused ) wp_die( esc_html__( 'This inspection is no longer available to your account.', 'skelstem' ), '', [ 'response' => 404 ] );
            $rows = [ $focused ];
        }

        $msg = sanitize_text_field( wp_unslash( $_GET['bosmsg'] ?? $_GET['skmsg'] ?? '' ) );
        $is_error = strpos( $msg, 'error:' ) === 0;
        if ( strpos( $msg, 'ok:' ) === 0 || strpos( $msg, 'error:' ) === 0 ) $msg = substr( $msg, strpos( $msg, ':' ) + 1 );
        $active_url = add_query_arg( [ 'page' => 'bos-inspections' ], admin_url( 'admin.php' ) );
        $trash_url = add_query_arg( [ 'page' => 'bos-inspections', 'view' => 'trash' ], admin_url( 'admin.php' ) );
        $now = gmdate( 'Y-m-d H:i:s' );
        $upcoming = count( array_filter( $rows, static function ( $row ) use ( $now ) {
            return $row->start_utc >= $now && in_array( $row->status, [ 'requested', 'scheduled', 'confirmed' ], true );
        } ) );
        $attention_count = count( array_filter( $rows, static function ( $row ) {
            $followup_due = $row->next_follow_up && $row->next_follow_up <= current_time( 'mysql' );
            return ( in_array( $row->status, [ 'requested', 'scheduled', 'confirmed' ], true ) && $row->access_status !== 'confirmed' )
                || ( $row->status === 'no_show' && ! $row->follow_up_done && ( ! $row->next_follow_up || $followup_due ) )
                || ( $row->status === 'completed' && ! $row->follow_up_done && $followup_due );
        } ) );
        ?>
        <div class="wrap bos-inspection-page">
            <header class="bos-inspection-hero">
                <div>
                    <p class="bos-inspection-eyebrow">BROKERAGE OPERATIONS</p>
                    <h1><?php echo $view === 'trash' ? esc_html__( 'Recently deleted', 'skelstem' ) : esc_html__( 'Inspection schedule', 'skelstem' ); ?></h1>
                    <p class="bos-inspection-intro"><?php echo $view === 'trash'
                        ? esc_html__( 'Recover appointments moved here by you or your team. Their notes and change history are preserved.', 'skelstem' )
                        : esc_html__( 'Coordinate property viewings, confirm access, and keep every assigned appointment moving.', 'skelstem' ); ?></p>
                </div>
                <?php if ( $can_delete ) : ?><a class="button bos-inspection-trash-link" href="<?php echo esc_url( $view === 'trash' ? $active_url : $trash_url ); ?>"><?php echo $view === 'trash' ? esc_html__( 'Back to schedule', 'skelstem' ) : esc_html__( 'Recently deleted', 'skelstem' ); ?></a><?php endif; ?>
            </header>

            <?php if ( $msg ) : ?><div class="notice <?php echo $is_error ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>

            <?php if ( $focus_id ) : ?>
                <p class="bos-inspection-back"><a href="<?php echo esc_url( $active_url ); ?>">← <?php esc_html_e( 'Back to all inspections', 'skelstem' ); ?></a></p>
            <?php endif; ?>

            <?php if ( $view === 'active' && ! $focus_id ) : ?>
                <section class="bos-inspection-guide" aria-label="Appointment status guide">
                    <div class="bos-guide-icon" aria-hidden="true">i</div>
                    <div><h2><?php esc_html_e( 'Appointment status', 'skelstem' ); ?></h2>
                        <p><strong><?php esc_html_e( 'Scheduled', 'skelstem' ); ?></strong> <?php esc_html_e( 'means the team has selected a date and time; confirmation is still pending.', 'skelstem' ); ?>
                        <strong><?php esc_html_e( 'Confirmed by prospect and staff', 'skelstem' ); ?></strong> <?php esc_html_e( 'means both sides have explicitly agreed to that appointment. Property access is tracked separately below.', 'skelstem' ); ?></p>
                    </div>
                </section>
                <section class="bos-inspection-metrics" aria-label="Inspection summary">
                    <div class="bos-metric"><span><?php esc_html_e( 'Appointments shown', 'skelstem' ); ?></span><strong><?php echo number_format_i18n( count( $rows ) ); ?></strong></div>
                    <div class="bos-metric"><span><?php esc_html_e( 'Upcoming', 'skelstem' ); ?></span><strong><?php echo number_format_i18n( $upcoming ); ?></strong></div>
                    <div class="bos-metric"><span><?php esc_html_e( 'Needs attention', 'skelstem' ); ?></span><strong><?php echo number_format_i18n( $attention_count ); ?></strong></div>
                </section>
                <?php $this->render_filters( $filters, $calendar_mode, $month_value ); ?>
                <?php $this->render_date_presets( $filters ); ?>
                <?php $this->render_view_switch( $calendar_mode, $month_value, $filters ); ?>
            <?php endif; ?>

            <?php if ( $calendar_mode ) : ?>
                <?php $this->render_calendar( $rows, $month, $filters ); ?>
            <?php elseif ( ! $rows ) : ?>
                <section class="bos-inspection-empty">
                    <span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
                    <h2><?php echo $view === 'trash' ? esc_html__( 'Nothing here yet', 'skelstem' ) : esc_html__( 'No inspections found', 'skelstem' ); ?></h2>
                    <p><?php echo $view === 'trash'
                        ? esc_html__( 'Appointments you move to Recently deleted will appear here and can be restored.', 'skelstem' )
                        : esc_html__( 'Try adjusting your filters or schedule a viewing from a lead record.', 'skelstem' ); ?></p>
                </section>
            <?php else : ?>
                <div class="bos-inspection-list">
                    <?php foreach ( $rows as $row ) $this->render_card( $row, $view, $focus_id === (int) $row->ID ); ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_filters( $filters, $calendar_mode = false, $month_value = '' ) {
        ?>
        <form method="get" class="bos-inspection-filters">
            <input type="hidden" name="page" value="bos-inspections">
            <input type="hidden" name="view" value="<?php echo $calendar_mode ? 'calendar' : 'list'; ?>">
            <?php if ( $calendar_mode ) : ?><input type="hidden" name="month" value="<?php echo esc_attr( $month_value ); ?>"><?php endif; ?>
            <div class="bos-filter-grid">
                <label class="bos-inspection-search"><?php esc_html_e( 'Search inspections', 'skelstem' ); ?><input type="search" name="search" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'Prospect, property, or #ID', 'skelstem' ); ?>" autocomplete="off"></label>
                <label><?php esc_html_e( 'Appointment status', 'skelstem' ); ?><select name="status"><option value=""><?php esc_html_e( 'All statuses', 'skelstem' ); ?></option>
                    <?php foreach ( Inspections::statuses() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['status'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
                </select></label>
                <?php if ( ! $calendar_mode ) : ?>
                    <label><?php esc_html_e( 'From', 'skelstem' ); ?><input type="date" name="from" value="<?php echo esc_attr( $filters['from'] ); ?>"></label>
                    <label><?php esc_html_e( 'To', 'skelstem' ); ?><input type="date" name="to" value="<?php echo esc_attr( $filters['to'] ); ?>"></label>
                <?php endif; ?>
                <label><?php esc_html_e( 'Property', 'skelstem' ); ?><select name="property"><option value="0"><?php esc_html_e( 'All properties', 'skelstem' ); ?></option>
                    <?php foreach ( Inspections::properties( 0, false ) as $property ) : ?><option value="<?php echo (int) $property->ID; ?>" <?php selected( $filters['property'], $property->ID ); ?>><?php echo esc_html( $property->post_title ); ?></option><?php endforeach; ?>
                </select></label>
                <?php if ( current_user_can( 'bos_view_all_inspections' ) ) : ?><label><?php esc_html_e( 'Assigned agent', 'skelstem' ); ?><select name="agent"><option value="0"><?php esc_html_e( 'All agents', 'skelstem' ); ?></option>
                    <?php foreach ( get_users( [ 'fields' => 'all' ] ) as $user ) if ( user_can( $user, 'bos_manage_inspections' ) ) : ?><option value="<?php echo (int) $user->ID; ?>" <?php selected( $filters['agent'], $user->ID ); ?>><?php echo esc_html( $user->display_name ); ?></option><?php endif; ?>
                </select></label><?php endif; ?>
                <label class="bos-attention-filter"><input type="checkbox" name="attention" value="1" <?php checked( $filters['attention'] ); ?>> <?php esc_html_e( 'Needs attention', 'skelstem' ); ?></label>
            </div>
            <button class="button button-primary" type="submit"><?php esc_html_e( 'Apply filters', 'skelstem' ); ?></button>
            <a class="bos-reset-filters" href="<?php echo esc_url( admin_url( 'admin.php?page=bos-inspections' ) ); ?>"><?php esc_html_e( 'Clear filters', 'skelstem' ); ?></a>
        </form>
        <?php
    }

    private function calendar_month( $value ) {
        $timezone = wp_timezone();
        $candidate = is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
        if ( preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $candidate ) ) {
            $date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $candidate . '-01', $timezone );
            if ( $date instanceof \DateTimeImmutable && $date->format( 'Y-m' ) === $candidate ) return $date;
        }
        if ( preg_match( '/^\d{4}-(0[1-9]|1[0-2])-\d{2}$/', $candidate ) ) {
            $date = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $candidate, 0, 7 ) . '-01', $timezone );
            if ( $date instanceof \DateTimeImmutable ) return $date;
        }
        return new \DateTimeImmutable( current_time( 'Y-m-01' ), $timezone );
    }

    private function view_url( $view, $month, $filters ) {
        $args = [ 'page' => 'bos-inspections', 'view' => $view ];
        if ( $view === 'calendar' ) $args['month'] = $month;
        foreach ( [ 'status', 'property', 'agent', 'search' ] as $key ) {
            if ( ! empty( $filters[ $key ] ) ) $args[ $key ] = $filters[ $key ];
        }
        if ( $view === 'list' ) {
            if ( ! empty( $filters['from'] ) ) $args['from'] = $filters['from'];
            if ( ! empty( $filters['to'] ) ) $args['to'] = $filters['to'];
        }
        if ( ! empty( $filters['attention'] ) ) $args['attention'] = 1;
        return add_query_arg( $args, admin_url( 'admin.php' ) );
    }

    private function render_view_switch( $calendar_mode, $month_value, $filters ) {
        ?>
        <nav class="bos-inspection-view-switch" aria-label="<?php esc_attr_e( 'Inspection schedule view', 'skelstem' ); ?>">
            <a class="button <?php echo $calendar_mode ? '' : 'is-active'; ?>" href="<?php echo esc_url( $this->view_url( 'list', $month_value, $filters ) ); ?>" <?php echo $calendar_mode ? '' : 'aria-current="page"'; ?>><?php esc_html_e( 'List view', 'skelstem' ); ?></a>
            <a class="button <?php echo $calendar_mode ? 'is-active' : ''; ?>" href="<?php echo esc_url( $this->view_url( 'calendar', $month_value, $filters ) ); ?>" <?php echo $calendar_mode ? 'aria-current="page"' : ''; ?>><?php esc_html_e( 'Calendar view', 'skelstem' ); ?></a>
            <a class="button bos-calendar-export" href="<?php echo esc_url( $this->calendar_export_url( $calendar_mode, $month_value, $filters ) ); ?>" title="<?php esc_attr_e( 'Download an iCalendar file for the appointments shown by these filters.', 'skelstem' ); ?>"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Export calendar', 'skelstem' ); ?></a>
        </nav>
        <?php
    }

    private function render_date_presets( $filters ) {
        $today = new \DateTimeImmutable( current_time( 'Y-m-d' ), wp_timezone() );
        $today_value = $today->format( 'Y-m-d' );
        $week_end = $today->modify( '+6 days' )->format( 'Y-m-d' );
        $is_today = $filters['from'] === $today_value && $filters['to'] === $today_value;
        $is_week = $filters['from'] === $today_value && $filters['to'] === $week_end;
        ?>
        <nav class="bos-inspection-date-presets" aria-label="<?php esc_attr_e( 'Quick date ranges', 'skelstem' ); ?>">
            <span><?php esc_html_e( 'Quick view', 'skelstem' ); ?></span>
            <a class="button <?php echo $is_today ? 'is-active' : ''; ?>" href="<?php echo esc_url( $this->date_preset_url( $filters, $today_value, $today_value ) ); ?>" <?php echo $is_today ? 'aria-current="date"' : ''; ?>><?php esc_html_e( 'Today', 'skelstem' ); ?></a>
            <a class="button <?php echo $is_week ? 'is-active' : ''; ?>" href="<?php echo esc_url( $this->date_preset_url( $filters, $today_value, $week_end ) ); ?>" <?php echo $is_week ? 'aria-current="date"' : ''; ?>><?php esc_html_e( 'Next 7 days', 'skelstem' ); ?></a>
            <a class="button <?php echo ( empty( $filters['from'] ) && empty( $filters['to'] ) ) ? 'is-active' : ''; ?>" href="<?php echo esc_url( $this->date_preset_url( $filters ) ); ?>" <?php echo ( empty( $filters['from'] ) && empty( $filters['to'] ) ) ? 'aria-current="date"' : ''; ?>><?php esc_html_e( 'All dates', 'skelstem' ); ?></a>
        </nav>
        <?php
    }

    private function date_preset_url( $filters, $from = '', $to = '' ) {
        $args = [ 'page' => 'bos-inspections', 'view' => 'list' ];
        foreach ( [ 'status', 'property', 'agent', 'search' ] as $key ) {
            if ( ! empty( $filters[ $key ] ) ) $args[ $key ] = $filters[ $key ];
        }
        if ( $from ) $args['from'] = $from;
        if ( $to ) $args['to'] = $to;
        if ( ! empty( $filters['attention'] ) ) $args['attention'] = 1;
        return add_query_arg( $args, admin_url( 'admin.php' ) );
    }

    private function calendar_export_url( $calendar_mode, $month_value, $filters ) {
        $args = [ 'action' => 'skelstem_inspection_calendar_export', 'view' => $calendar_mode ? 'calendar' : 'list' ];
        if ( $calendar_mode ) $args['month'] = $month_value;
        foreach ( [ 'status', 'property', 'agent', 'search' ] as $key ) {
            if ( ! empty( $filters[ $key ] ) ) $args[ $key ] = $filters[ $key ];
        }
        if ( ! $calendar_mode ) {
            if ( ! empty( $filters['from'] ) ) $args['from'] = $filters['from'];
            if ( ! empty( $filters['to'] ) ) $args['to'] = $filters['to'];
        }
        if ( ! empty( $filters['attention'] ) ) $args['attention'] = 1;
        return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'bos_inspection_calendar_export' );
    }

    public function export_ics() {
        if ( ! current_user_can( 'bos_view_inspections' ) ) {
            wp_die( esc_html__( 'You cannot export these inspections.', 'skelstem' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( 'bos_inspection_calendar_export' );

        $raw_section = wp_unslash( $_GET['view'] ?? 'list' );
        $section = is_string( $raw_section ) ? sanitize_key( $raw_section ) : 'list';
        $calendar_mode = $section === 'calendar';
        $raw_status = wp_unslash( $_GET['status'] ?? '' );
        $raw_from = wp_unslash( $_GET['from'] ?? '' );
        $raw_to = wp_unslash( $_GET['to'] ?? '' );
        $filters = [
            'status' => is_string( $raw_status ) ? sanitize_key( $raw_status ) : '',
            'from' => is_string( $raw_from ) ? sanitize_text_field( $raw_from ) : '',
            'to' => is_string( $raw_to ) ? sanitize_text_field( $raw_to ) : '',
            'property' => absint( $_GET['property'] ?? 0 ),
            'agent' => absint( $_GET['agent'] ?? 0 ),
            'search' => sanitize_text_field( wp_unslash( $_GET['search'] ?? '' ) ),
            'attention' => ! empty( $_GET['attention'] ),
            'deleted' => false,
        ];
        $month = '';
        if ( $calendar_mode ) {
            $month_date = $this->calendar_month( $_GET['month'] ?? '' );
            $month = $month_date->format( 'Y-m' );
            $filters['from'] = $month_date->format( 'Y-m-01' );
            $filters['to'] = $month_date->modify( 'last day of this month' )->format( 'Y-m-d' );
        }
        $rows = Inspections::list_for_current_user( $filters );
        $filename = $calendar_mode ? 'skelstem-inspections-' . $month . '.ics' : 'skelstem-inspections.ics';

        nocache_headers();
        header( 'Content-Type: text/calendar; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
        header( 'X-Content-Type-Options: nosniff' );
        echo $this->build_icalendar( $rows );
        exit;
    }

    private function build_icalendar( $rows ) {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//SKELSTEM Brokerage OS//Inspection Schedule//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . $this->ical_text( __( 'SKELSTEM Inspections', 'skelstem' ) ),
        ];
        $uid_domain = substr( hash( 'sha256', home_url( '/' ) ), 0, 16 ) . '.bos';
        $status_labels = Inspections::statuses();
        $access_labels = Inspections::access_statuses();
        foreach ( $rows as $row ) {
            if ( empty( $row->start_utc ) ) continue;
            try {
                $start = ( new \DateTimeImmutable( $row->start_utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
            } catch ( \Exception $exception ) {
                continue;
            }
            $end = null;
            if ( ! empty( $row->end_utc ) ) {
                try {
                    $candidate_end = new \DateTimeImmutable( $row->end_utc, new \DateTimeZone( 'UTC' ) );
                    if ( $candidate_end > $start ) $end = $candidate_end;
                } catch ( \Exception $exception ) {
                    $end = null;
                }
            }
            if ( ! $end ) $end = $start->modify( '+' . max( 1, min( 1440, (int) $row->duration ) ) . ' minutes' );

            $lead = get_post( $row->lead_id );
            $property = get_post( $row->property_id );
            $property_name = $property ? $property->post_title : __( 'Property unavailable', 'skelstem' );
            if ( $lead && Permission::can( 'bos_view_leads', $lead ) ) {
                $summary = sprintf( __( 'Inspection: %1$s — %2$s', 'skelstem' ), $lead->post_title, $property_name );
            } else {
                $summary = sprintf( __( 'Property inspection — %s', 'skelstem' ), $property_name );
            }
            $status = $row->status === 'confirmed' ? 'CONFIRMED' : ( $row->status === 'cancelled' ? 'CANCELLED' : 'TENTATIVE' );
            $description = sprintf( __( 'Appointment status: %s', 'skelstem' ), $status_labels[ $row->status ] ?? $row->status )
                . "\n" . sprintf( __( 'Property access: %s', 'skelstem' ), $access_labels[ $row->access_status ] ?? $row->access_status );
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:bos-inspection-' . (int) $row->ID . '-' . $uid_domain;
            $lines[] = 'DTSTAMP:' . gmdate( 'Ymd\THis\Z' );
            $lines[] = 'DTSTART:' . $start->format( 'Ymd\THis\Z' );
            $lines[] = 'DTEND:' . $end->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
            $lines[] = 'SUMMARY:' . $this->ical_text( $summary );
            $lines[] = 'DESCRIPTION:' . $this->ical_text( $description );
            $lines[] = 'STATUS:' . $status;
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';
        $folded = array_map( [ $this, 'fold_ical_line' ], $lines );
        return implode( "\r\n", $folded ) . "\r\n";
    }

    private function ical_text( $value ) {
        $value = wp_strip_all_tags( (string) $value );
        return str_replace( [ '\\', "\r\n", "\r", "\n", ',', ';' ], [ '\\\\', '\\n', '\\n', '\\n', '\\,', '\\;' ], $value );
    }

    private function fold_ical_line( $line ) {
        $characters = preg_split( '//u', (string) $line, -1, PREG_SPLIT_NO_EMPTY );
        if ( false === $characters ) $characters = str_split( (string) $line );
        $folded = '';
        $current = '';
        $bytes = 0;
        foreach ( $characters as $character ) {
            $character_bytes = strlen( $character );
            if ( $bytes && $bytes + $character_bytes > 75 ) {
                $folded .= $current . "\r\n ";
                $current = '';
                $bytes = 1;
            }
            $current .= $character;
            $bytes += $character_bytes;
        }
        return $folded . $current;
    }

    private function render_calendar( $rows, $month, $filters ) {
        $timezone = wp_timezone();
        $events = [];
        foreach ( $rows as $row ) {
            if ( ! $row->start_utc ) continue;
            try {
                $local_start = ( new \DateTimeImmutable( $row->start_utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( $timezone );
            } catch ( \Exception $exception ) {
                continue;
            }
            $events[ $local_start->format( 'Y-m-d' ) ][] = [ 'row' => $row, 'start' => $local_start ];
        }
        $month_start = $month->modify( 'first day of this month' );
        $month_value = $month_start->format( 'Y-m' );
        $grid_start = $month_start->modify( 'monday this week' );
        $grid_end = $month_start->modify( 'last day of this month' )->modify( 'sunday this week' );
        $previous = $month_start->modify( '-1 month' )->format( 'Y-m' );
        $next = $month_start->modify( '+1 month' )->format( 'Y-m' );
        $today = current_time( 'Y-m-d' );
        ?>
        <section class="bos-calendar-panel" aria-label="<?php echo esc_attr( sprintf( __( 'Inspections in %s', 'skelstem' ), wp_date( 'F Y', $month_start->getTimestamp(), $timezone ) ) ); ?>">
            <header class="bos-calendar-header">
                <div><p class="bos-inspection-eyebrow"><?php esc_html_e( 'MONTHLY SCHEDULE', 'skelstem' ); ?></p><h2><?php echo esc_html( wp_date( 'F Y', $month_start->getTimestamp(), $timezone ) ); ?></h2><p class="bos-calendar-note"><?php esc_html_e( 'Times follow your site timezone. Requests without a date remain in List view.', 'skelstem' ); ?></p></div>
                <nav class="bos-calendar-nav" aria-label="<?php esc_attr_e( 'Calendar month navigation', 'skelstem' ); ?>">
                    <a class="button" href="<?php echo esc_url( $this->view_url( 'calendar', $previous, $filters ) ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Previous month: %s', 'skelstem' ), wp_date( 'F Y', $month_start->modify( '-1 month' )->getTimestamp(), $timezone ) ) ); ?>">‹ <span><?php esc_html_e( 'Previous', 'skelstem' ); ?></span></a>
                    <a class="button" href="<?php echo esc_url( $this->view_url( 'calendar', current_time( 'Y-m' ), $filters ) ); ?>"><?php esc_html_e( 'Today', 'skelstem' ); ?></a>
                    <a class="button" href="<?php echo esc_url( $this->view_url( 'calendar', $next, $filters ) ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Next month: %s', 'skelstem' ), wp_date( 'F Y', $month_start->modify( '+1 month' )->getTimestamp(), $timezone ) ) ); ?>"><span><?php esc_html_e( 'Next', 'skelstem' ); ?></span> ›</a>
                </nav>
            </header>
            <?php if ( ! $rows ) : ?><p class="bos-calendar-empty"><?php esc_html_e( 'No inspections match these filters for this month.', 'skelstem' ); ?></p><?php endif; ?>
            <div class="bos-calendar-scroll" tabindex="0" aria-label="<?php esc_attr_e( 'Scrollable monthly inspection calendar', 'skelstem' ); ?>">
                <table class="bos-inspection-calendar">
                    <thead><tr><?php for ( $weekday_index = 0; $weekday_index < 7; $weekday_index++ ) : $weekday_date = $grid_start->modify( '+' . $weekday_index . ' days' ); ?><th scope="col"><?php echo esc_html( wp_date( 'D', $weekday_date->getTimestamp(), $timezone ) ); ?></th><?php endfor; ?></tr></thead>
                    <tbody>
                        <?php for ( $week = $grid_start; $week <= $grid_end; $week = $week->modify( '+7 days' ) ) : ?><tr>
                            <?php for ( $day_index = 0; $day_index < 7; $day_index++ ) : $day = $week->modify( '+' . $day_index . ' days' ); $day_key = $day->format( 'Y-m-d' ); ?>
                                <td class="<?php echo $day->format( 'Y-m' ) !== $month_value ? 'is-outside-month' : ''; ?> <?php echo $day_key === $today ? 'is-today' : ''; ?>">
                                    <time class="bos-calendar-day" datetime="<?php echo esc_attr( $day_key ); ?>"><?php echo (int) $day->format( 'j' ); ?></time>
                                    <?php foreach ( $events[ $day_key ] ?? [] as $event ) : $row = $event['row']; $lead = get_post( $row->lead_id ); $property = get_post( $row->property_id ); $lead_label = $lead && Permission::can( 'bos_view_leads', $lead ) ? $lead->post_title : __( 'Assigned inspection', 'skelstem' ); $status_label = Inspections::statuses()[ $row->status ] ?? $row->status; ?>
                                        <a class="bos-calendar-event status-<?php echo esc_attr( sanitize_html_class( $row->status ) ); ?>" href="<?php echo esc_url( Inspections::admin_url( $row->ID ) ); ?>" aria-label="<?php echo esc_attr( sprintf( __( '%1$s, %2$s, %3$s, %4$s. Open inspection details.', 'skelstem' ), $event['start']->format( 'g:i A' ), $lead_label, $property ? $property->post_title : __( 'Property unavailable', 'skelstem' ), $status_label ) ); ?>">
                                            <time datetime="<?php echo esc_attr( $event['start']->format( DATE_ATOM ) ); ?>"><?php echo esc_html( $event['start']->format( 'g:i A' ) ); ?></time><strong><?php echo esc_html( $lead_label ); ?></strong><span><?php echo esc_html( $property ? $property->post_title : __( 'Property unavailable', 'skelstem' ) ); ?></span><small><?php echo esc_html( $status_label ); ?></small>
                                        </a>
                                    <?php endforeach; ?>
                                </td>
                            <?php endfor; ?>
                        </tr><?php endfor; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php
    }

    private function render_card( $row, $view, $focused ) {
        $lead = get_post( $row->lead_id );
        $property = get_post( $row->property_id );
        $agent = get_userdata( $row->agent_id );
        $staff = get_userdata( $row->staff_id );
        $can_open_lead = $lead && Permission::can( 'bos_view_leads', $lead );
        $assigned_only = ! $can_open_lead && ! current_user_can( 'bos_view_all_inspections' );
        $status = Inspections::statuses()[ $row->status ] ?? $row->status;
        $access = Inspections::access_statuses()[ $row->access_status ] ?? $row->access_status;
        $is_deleted = $view === 'trash';
        $followup_due = $row->next_follow_up && $row->next_follow_up <= current_time( 'mysql' );
        $prospect_request = get_post_meta( $row->ID, 'skelstem_ins_prospect_reschedule_request', true );
        $followup_date = $row->next_follow_up ? \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $row->next_follow_up, wp_timezone() ) : false;
        $needs_attention = ( in_array( $row->status, [ 'requested', 'scheduled', 'confirmed' ], true ) && $row->access_status !== 'confirmed' )
            || ( $row->status === 'no_show' && ! $row->follow_up_done && ( ! $row->next_follow_up || $followup_due ) )
            || ( $row->status === 'completed' && ! $row->follow_up_done && $followup_due );
        ?>
        <article id="bos-inspection-<?php echo (int) $row->ID; ?>" class="bos-inspection-card <?php echo $focused ? 'is-focused' : ''; ?> <?php echo $is_deleted ? 'is-deleted' : ''; ?>">
            <div class="bos-inspection-card-top">
                <div class="bos-inspection-title-group">
                    <p class="bos-inspection-id">INSPECTION #<?php echo (int) $row->ID; ?></p>
                    <h2><?php if ( $can_open_lead ) : ?><a href="<?php echo esc_url( Lead_View_Page::url( $lead->ID ) ); ?>"><?php endif; ?><?php echo esc_html( $lead ? $lead->post_title : __( 'Lead unavailable', 'skelstem' ) ); ?><?php if ( $can_open_lead ) : ?></a><?php endif; ?></h2>
                    <p class="bos-inspection-property"><?php echo esc_html( $property ? $property->post_title : __( 'Property unavailable', 'skelstem' ) ); ?></p>
                </div>
                <div class="bos-inspection-badges"><span class="bos-status-badge status-<?php echo esc_attr( sanitize_html_class( $row->status ) ); ?>"><?php echo esc_html( $status ); ?></span><span class="bos-access-badge access-<?php echo esc_attr( sanitize_html_class( $row->access_status ) ); ?>"><?php echo esc_html( $access ); ?></span></div>
            </div>

            <div class="bos-inspection-key-facts">
                <div><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span><span><strong><?php echo esc_html( Inspections::display_time( $row ) ?: __( 'Time not set', 'skelstem' ) ); ?></strong><small><?php echo (int) $row->duration; ?> <?php esc_html_e( 'minutes', 'skelstem' ); ?></small></span></div>
                <div><span class="dashicons dashicons-admin-users" aria-hidden="true"></span><span><strong><?php echo esc_html( $agent ? $agent->display_name : __( 'Unassigned', 'skelstem' ) ); ?></strong><small><?php esc_html_e( 'Sales agent', 'skelstem' ); ?></small></span></div>
                <div><span class="dashicons dashicons-groups" aria-hidden="true"></span><span><strong><?php echo esc_html( $staff ? $staff->display_name : __( 'Same as agent / unassigned', 'skelstem' ) ); ?></strong><small><?php esc_html_e( 'Inspection coordinator', 'skelstem' ); ?></small></span></div>
            </div>

            <?php if ( $lead ) :
                $phone = sanitize_text_field( get_post_meta( $lead->ID, 'skelstem_lead_phone', true ) );
                $email = sanitize_email( get_post_meta( $lead->ID, 'skelstem_lead_email', true ) );
                if ( $phone || $email ) : ?><p class="bos-prospect-contact"><strong><?php esc_html_e( 'Prospect contact', 'skelstem' ); ?></strong><?php if ( $phone ) : ?> <a href="tel:<?php echo esc_attr( preg_replace( '/[^+0-9]/', '', $phone ) ); ?>"><?php echo esc_html( $phone ); ?></a><?php endif; ?><?php if ( $phone && $email ) : ?><span aria-hidden="true"> · </span><?php endif; ?><?php if ( $email ) : ?><a href="mailto:<?php echo esc_attr( $email ); ?>"><?php echo esc_html( $email ); ?></a><?php endif; ?></p><?php endif;
            endif; ?>

            <?php if ( $needs_attention && ! $is_deleted ) : ?><p class="bos-attention-note"><span class="dashicons dashicons-flag" aria-hidden="true"></span><?php esc_html_e( 'This appointment needs a follow-up or access confirmation.', 'skelstem' ); ?></p><?php endif; ?>
            <?php if ( ! $is_deleted && 'scheduled' === $row->status && is_array( $prospect_request ) && ! empty( $prospect_request['requested_start_utc'] ) ) : ?>
                <div class="bos-inspection-outcome bos-prospect-reschedule-request"><strong><?php esc_html_e( 'Prospect requested a different time', 'skelstem' ); ?></strong><p><?php echo esc_html( Inspections::prospect_request_time( $prospect_request['requested_start_utc'] ) ); ?></p><?php if ( ! empty( $prospect_request['note'] ) ) : ?><p><?php echo nl2br( esc_html( $prospect_request['note'] ) ); ?></p><?php endif; ?><p><?php esc_html_e( 'Review availability, then update the appointment to send a revised proposal.', 'skelstem' ); ?></p></div>
            <?php endif; ?>
            <?php if ( $row->outcome ) : ?><div class="bos-inspection-outcome"><strong><?php esc_html_e( 'Outcome', 'skelstem' ); ?></strong><p><?php echo esc_html( Inspections::outcomes()[ $row->outcome ] ?? $row->outcome ); ?><?php if ( $row->next_action ) : ?> <span aria-hidden="true">·</span> <?php echo esc_html( Inspections::next_actions()[ $row->next_action ] ?? $row->next_action ); ?><?php endif; ?></p><?php if ( $row->feedback ) : ?><p><?php echo esc_html( $row->feedback ); ?></p><?php endif; ?></div><?php endif; ?>
            <?php if ( ! $is_deleted && $row->next_follow_up ) : ?><div class="bos-inspection-outcome bos-inspection-follow-up <?php echo $followup_due && ! $row->follow_up_done ? 'is-due' : ''; ?>"><strong><?php esc_html_e( 'Next action', 'skelstem' ); ?></strong><p><?php echo esc_html( Inspections::next_actions()[ $row->next_action ] ?? $row->next_action ); ?><?php if ( $followup_date ) : ?> <span aria-hidden="true">·</span> <?php echo esc_html( $followup_date->format( 'D j M, g:i A' ) ); ?><?php endif; ?><?php if ( $row->follow_up_done ) : ?> <span class="bos-follow-up-complete-label">· <?php esc_html_e( 'Completed', 'skelstem' ); ?></span><?php elseif ( $followup_due ) : ?> <span class="bos-overdue-text">· <?php esc_html_e( 'Due', 'skelstem' ); ?></span><?php endif; ?></p></div><?php endif; ?>

            <?php if ( $is_deleted ) : ?>
                <div class="bos-inspection-card-actions"><span class="bos-deleted-date"><?php esc_html_e( 'Moved to Recently deleted', 'skelstem' ); ?></span><?php $this->render_restore_action( $row ); ?></div>
            <?php else : ?>
                <div class="bos-inspection-card-actions">
                    <?php if ( $followup_due && ! $row->follow_up_done && current_user_can( 'bos_manage_inspections' ) && Inspections::visible_to_current_user( $row->ID, get_current_user_id() ) ) : ?><form class="bos-inspection-follow-up-done" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="skelstem_inspection_follow_up_done"><input type="hidden" name="inspection_id" value="<?php echo (int) $row->ID; ?>"><?php wp_nonce_field( 'bos_inspection_follow_up_done_' . $row->ID ); ?><button type="submit" class="button button-primary"><?php esc_html_e( 'Mark follow-up done', 'skelstem' ); ?></button></form><?php endif; ?>
                    <?php if ( ! in_array( $row->status, [ 'completed', 'cancelled', 'no_show' ], true ) || current_user_can( 'bos_view_all_inspections' ) || ( ! $row->follow_up_done && in_array( $row->status, [ 'completed', 'no_show' ], true ) ) ) : ?>
                        <details class="bos-inspection-edit"><summary><?php esc_html_e( 'Update inspection', 'skelstem' ); ?></summary><?php Inspections::render_form( $row->lead_id, $row, $assigned_only ); ?></details>
                    <?php endif; ?>
                    <?php if ( current_user_can( 'bos_delete_inspections' ) && Inspections::visible_to_current_user( $row->ID ) ) $this->render_delete_action( $row ); ?>
                </div>
            <?php endif; ?>
            <?php Inspections::render_history( $row->ID ); ?>
        </article>
        <?php
    }

    private function render_delete_action( $row ) {
        ?>
        <form class="bos-inspection-delete-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return window.confirm('<?php echo esc_js( __( 'Move this inspection to Recently deleted? You can restore it later.', 'skelstem' ) ); ?>');">
            <input type="hidden" name="action" value="skelstem_inspection_delete"><input type="hidden" name="inspection_id" value="<?php echo (int) $row->ID; ?>">
            <?php wp_nonce_field( 'bos_inspection_delete_' . $row->ID ); ?><button type="submit" class="button-link-delete"><?php esc_html_e( 'Move to Recently deleted', 'skelstem' ); ?></button>
        </form>
        <?php
    }

    private function render_restore_action( $row ) {
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="skelstem_inspection_restore"><input type="hidden" name="inspection_id" value="<?php echo (int) $row->ID; ?>">
            <?php wp_nonce_field( 'bos_inspection_restore_' . $row->ID ); ?><button type="submit" class="button button-primary"><?php esc_html_e( 'Restore inspection', 'skelstem' ); ?></button>
        </form>
        <?php
    }
}

<?php
namespace SKELSTEM\Core;

use SKELSTEM\Notifications\Digest;

class Settings {
    public function register() {
        add_action( 'admin_menu', [ $this, 'add_menu' ], 999 );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'admin_init', [ $this, 'maybe_repair_caps' ] );
    }

    public function add_menu() {
        add_submenu_page( 'skelstem-dashboard', __( 'SKELSTEM Settings', 'skelstem' ), __( 'Settings', 'skelstem' ), 'bos_manage_settings', 'skelstem-settings', [ $this, 'render_page' ] );
    }

    public function register_settings() {
        register_setting( 'skelstem_settings_group', 'skelstem_settings', [ $this, 'sanitize' ] );
    }

    public function sanitize( $input ) {
        $input = is_array( $input ) ? $input : [];
        $out = get_option( 'skelstem_settings', [] );
        $currencies = \SKELSTEM\Leads\Property_Catalog::currencies();
        $default_currency = strtoupper( sanitize_text_field( $input['property_default_currency'] ?? 'NGN' ) );
        $out['property_default_currency'] = isset( $currencies[ $default_currency ] ) ? $default_currency : ( $out['property_default_currency'] ?? 'NGN' );
        $out['property_default_country'] = sanitize_text_field( $input['property_default_country'] ?? ( $out['property_default_country'] ?? 'Nigeria' ) );
        if ( $out['property_default_country'] === '' ) $out['property_default_country'] = 'Nigeria';
        $out['digest_enabled']   = empty( $input['digest_enabled'] ) ? 0 : 1;
        $out['digest_send_time'] = preg_match( '/^\d{2}:\d{2}$/', $input['digest_send_time'] ?? '' ) ? $input['digest_send_time'] : '07:00';
        $allowed = [ 'administrator', 'skelstem_manager', 'skelstem_marketing', 'skelstem_sales' ];
        $out['digest_roles'] = array_values( array_intersect( $allowed, (array) ( $input['digest_roles'] ?? [] ) ) );
        $reminder_choices = [ 48, 24, 12, 2, 1 ];
        $out['inspection_reminders'] = array_values( array_unique( array_intersect( $reminder_choices, array_map( 'absint', (array) ( $input['inspection_reminders'] ?? [] ) ) ) ) );
        $eligible_assignees = \SKELSTEM\Leads\Leads_Service::eligible_website_assignees();
        $requested_assignees = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $input['website_lead_assignees'] ?? [] ) ) ) ) );
        $out['website_lead_assignees'] = array_values( array_intersect( $eligible_assignees, $requested_assignees ) );
        if ( isset( $input['sla_first_response'] ) ) {
            $out['sla_first_response'] = max( 1, (int) $input['sla_first_response'] );
        }
        return $out;
    }

    public function maybe_repair_caps() {
        if ( empty( $_POST['skelstem_repair_caps'] ) ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;
        check_admin_referer( 'skelstem_repair_caps' );
        Capabilities::seed_roles();
        Capabilities::register_caps();
        wp_safe_redirect( add_query_arg( [ 'page' => 'skelstem-settings', 'repaired' => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }

    public function render_page() {
        $opts  = get_option( 'skelstem_settings', [] );
        $d     = Digest::settings();
        $sla   = $opts['sla_first_response'] ?? 60;
        $roles = [ 'administrator' => 'Administrator', 'skelstem_manager' => 'Manager', 'skelstem_marketing' => 'Marketing', 'skelstem_sales' => 'Sales' ];
        $website_assignees = \SKELSTEM\Leads\Leads_Service::eligible_website_assignees();
        $selected_assignees = isset( $opts['website_lead_assignees'] ) && is_array( $opts['website_lead_assignees'] ) ? array_map( 'absint', $opts['website_lead_assignees'] ) : [];
        $next  = wp_next_scheduled( Digest::HOOK );
        ?>
        <div class="wrap bos-admin-screen bos-settings-page">
            <header class="bos-page-hero"><div><p class="bos-eyebrow">WORKSPACE SETTINGS</p><h1><?php esc_html_e( 'SKELSTEM Settings', 'skelstem' ); ?></h1><p><?php esc_html_e( 'Set response targets, team digests, inspection reminders, and review role access.', 'skelstem' ); ?></p></div></header>

            <?php if ( ! empty( $_GET['repaired'] ) ) : ?><div class="notice notice-success is-dismissible"><p>Roles and capabilities repaired.</p></div><?php endif; ?>
            <?php if ( isset( $_GET['digest_test'] ) ) : ?>
                <div class="notice notice-<?php echo $_GET['digest_test'] ? 'success' : 'error'; ?> is-dismissible"><p><?php echo $_GET['digest_test'] ? 'Test digest sent to your email address.' : 'Sending failed — check your mail configuration.'; ?></p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields( 'skelstem_settings_group' ); ?>
                <h2>Service levels</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="sla_first_response">First-response SLA (minutes)</label></th>
                        <td><input type="number" min="1" id="sla_first_response" name="skelstem_settings[sla_first_response]" value="<?php echo esc_attr( $sla ); ?>"></td>
                    </tr>
                </table>

                <h2>Agency market defaults</h2>
                <p>These defaults are used for new property records. Existing property prices and locations are not changed.</p>
                <table class="form-table">
                    <tr>
                        <th><label for="property_default_currency">Default currency</label></th>
                        <td><select id="property_default_currency" name="skelstem_settings[property_default_currency]"><?php foreach ( \SKELSTEM\Leads\Property_Catalog::currencies() as $code => $label ) : ?><option value="<?php echo esc_attr( $code ); ?>" <?php selected( $opts['property_default_currency'] ?? 'NGN', $code ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></td>
                    </tr>
                    <tr>
                        <th><label for="property_default_country">Default country</label></th>
                        <td><input type="text" class="regular-text" id="property_default_country" name="skelstem_settings[property_default_country]" value="<?php echo esc_attr( $opts['property_default_country'] ?? 'Nigeria' ); ?>" maxlength="100"><p class="description">You can still enter a different country on an individual property.</p></td>
                    </tr>
                </table>

                <h2>Website enquiry routing</h2>
                <p>New website enquiries can be assigned round-robin to selected sales users. Existing leads and manually assigned leads are unchanged.</p>
                <?php if ( $website_assignees ) : ?>
                    <?php foreach ( $website_assignees as $user_id ) : $user = get_userdata( $user_id ); if ( ! $user ) continue; ?>
                        <label style="display:block;margin-bottom:6px"><input type="checkbox" name="skelstem_settings[website_lead_assignees][]" value="<?php echo (int) $user_id; ?>" <?php checked( in_array( (int) $user_id, $selected_assignees, true ) ); ?>> <?php echo esc_html( $user->display_name ); ?></label>
                    <?php endforeach; ?>
                    <p class="description">Clear all selections to keep new website enquiries unassigned. Managers will continue to receive the existing unassigned-lead alert.</p>
                <?php else : ?>
                    <p class="description">No eligible Sales users are available yet. Add a user with the Sales role and lead-view access to enable routing.</p>
                <?php endif; ?>

                <h2>Daily management digest</h2>
                <table class="form-table">
                    <tr>
                        <th>Enabled</th>
                        <td><label><input type="checkbox" name="skelstem_settings[digest_enabled]" value="1" <?php checked( $d['enabled'] ); ?>> Send a daily operations digest</label></td>
                    </tr>
                    <tr>
                        <th><label for="digest_send_time">Send time</label></th>
                        <td><input type="time" id="digest_send_time" name="skelstem_settings[digest_send_time]" value="<?php echo esc_attr( $d['send_time'] ); ?>">
                            <p class="description">Site timezone: <?php echo esc_html( wp_timezone_string() ); ?> &middot; Current site time: <?php echo esc_html( wp_date( 'H:i' ) ); ?><?php if ( $next ) : ?> &middot; Next check: <?php echo esc_html( wp_date( 'H:i', $next ) ); ?><?php endif; ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th>Recipient roles</th>
                        <td>
                            <?php foreach ( $roles as $k => $label ) : ?>
                                <label style="display:block;margin-bottom:4px"><input type="checkbox" name="skelstem_settings[digest_roles][]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, $d['roles'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
                            <?php endforeach; ?>
                            <p class="description">Each eligible user can opt out on their own profile. Users with several roles receive one email.</p>
                        </td>
                    </tr>
                </table>

                <h2>Inspection reminders</h2>
                <p>Send an email reminder for active scheduled or confirmed inspections. Notifications are re-timed when an inspection moves.</p>
                <?php $inspection_reminders = isset( $opts['inspection_reminders'] ) && is_array( $opts['inspection_reminders'] ) ? $opts['inspection_reminders'] : [ 24, 2 ]; ?>
                <?php foreach ( [ 48 => '48 hours', 24 => '24 hours', 12 => '12 hours', 2 => '2 hours', 1 => '1 hour' ] as $hours => $label ) : ?>
                    <label style="display:inline-block;margin-right:14px"><input type="checkbox" name="skelstem_settings[inspection_reminders][]" value="<?php echo (int) $hours; ?>" <?php checked( in_array( $hours, $inspection_reminders, true ) ); ?>> <?php echo esc_html( $label ); ?> before</label>
                <?php endforeach; ?>
                <p class="description">Clear all options to disable inspection reminders. Delivery retries up to three times when email reports failure; WP-Cron timing depends on site traffic unless a server cron is configured.</p>
                <?php submit_button(); ?>
            </form>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="skelstem_digest_test">
                <?php wp_nonce_field( 'skelstem_digest_test' ); ?>
                <?php submit_button( 'Send me a test digest now', 'secondary', 'submit', false ); ?>
                <span class="description" style="margin-left:8px">Current recipients: <?php echo esc_html( implode( ', ', array_map( fn( $id ) => get_userdata( $id )->display_name ?? '#' . $id, Digest::recipients() ) ) ?: 'none' ); ?></span>
            </form>

            <hr>
            <h2>Roles &amp; capabilities (diagnostic)</h2>
            <?php
            $all_caps = Capabilities::all();
            $show     = [ 'administrator', 'skelstem_manager', 'skelstem_marketing', 'skelstem_sales', 'skelstem_inspector' ];
            echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>Capability</th>';
            foreach ( $show as $r ) echo '<th>' . esc_html( $r ) . '</th>';
            echo '</tr></thead><tbody>';
            foreach ( $all_caps as $cap ) {
                echo '<tr><td><code>' . esc_html( $cap ) . '</code></td>';
                foreach ( $show as $r ) {
                    $role = get_role( $r );
                    if ( ! $role ) echo '<td style="color:#999">role missing</td>';
                    elseif ( $role->has_cap( $cap ) ) echo '<td style="color:#1e6e1e;font-weight:600">yes</td>';
                    else echo '<td style="color:#b32d2e">no</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table>';
            ?>
            <form method="post" style="margin-top:16px">
                <?php wp_nonce_field( 'skelstem_repair_caps' ); ?>
                <input type="hidden" name="skelstem_repair_caps" value="1">
                <?php submit_button( 'Repair roles & capabilities', 'secondary', 'submit', false ); ?>
            </form>

            <p style="margin-top:40px;color:#666;">SKELSTEM Brokerage OS v<?php echo esc_html( SKELSTEM_VERSION ); ?></p>
        </div>
        <?php
    }
}

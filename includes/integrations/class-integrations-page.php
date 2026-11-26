<?php
namespace SKELSTEM\Integrations;

/** Administrator workspace for configuring inbound lead source credentials. */
class Integrations_Page {
    const PAGE = 'bos-integrations';

    public function register() {
        add_action( 'admin_menu', [ $this, 'add_menu' ], 20 );
        add_action( 'admin_post_bos_save_lead_integration', [ $this, 'save' ] );
    }

    public function add_menu() {
        add_submenu_page( 'skelstem-dashboard', __( 'Lead integrations', 'skelstem' ), __( 'Lead integrations', 'skelstem' ), 'bos_manage_settings', self::PAGE, [ $this, 'render' ] );
    }

    public function save() {
        if ( ! current_user_can( 'bos_manage_settings' ) ) wp_die( esc_html__( 'You cannot manage lead integrations.', 'skelstem' ), '', [ 'response' => 403 ] );
        check_admin_referer( 'bos_save_lead_integration' );

        $source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
        if ( ! isset( External_Lead_Webhooks::SOURCES[ $source ] ) ) wp_die( esc_html__( 'Unknown lead source.', 'skelstem' ), '', [ 'response' => 400 ] );

        $settings = get_option( External_Lead_Webhooks::OPTION, [] );
        if ( ! is_array( $settings ) ) $settings = [];
        $entry = isset( $settings[ $source ] ) && is_array( $settings[ $source ] ) ? $settings[ $source ] : [];
        $enabled = ! empty( $_POST['enabled'] );
        $rotate = ! empty( $_POST['rotate'] );

        if ( $rotate ) {
            try {
                $plain_key = bin2hex( random_bytes( 32 ) );
            } catch ( \Exception $e ) {
                wp_die( esc_html__( 'A secure connection key could not be generated. Try again.', 'skelstem' ), '', [ 'response' => 500 ] );
            }
            $entry['key_hash'] = wp_hash_password( $plain_key );
            $entry['rotated_at'] = current_time( 'mysql' );
            $entry['enabled'] = $enabled;
            $settings[ $source ] = $entry;
            update_option( External_Lead_Webhooks::OPTION, $settings, false );
            set_transient( 'bos_integration_key_user_' . get_current_user_id(), [ 'source' => $source, 'key' => $plain_key ], 10 * MINUTE_IN_SECONDS );
            wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'key_generated' => '1' ], admin_url( 'admin.php' ) ) );
            exit;
        }

        if ( $enabled && empty( $entry['key_hash'] ) ) {
            wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'setup_error' => 'key_required' ], admin_url( 'admin.php' ) ) );
            exit;
        }
        $entry['enabled'] = $enabled && ! empty( $entry['key_hash'] );
        $settings[ $source ] = $entry;
        update_option( External_Lead_Webhooks::OPTION, $settings, false );
        wp_safe_redirect( add_query_arg( [ 'page' => self::PAGE, 'saved' => '1' ], admin_url( 'admin.php' ) ) );
        exit;
    }

    public function render() {
        if ( ! current_user_can( 'bos_manage_settings' ) ) wp_die( esc_html__( 'You cannot manage lead integrations.', 'skelstem' ), '', [ 'response' => 403 ] );
        $settings = get_option( External_Lead_Webhooks::OPTION, [] );
        if ( ! is_array( $settings ) ) $settings = [];
        $one_time = get_transient( 'bos_integration_key_user_' . get_current_user_id() );
        if ( $one_time ) delete_transient( 'bos_integration_key_user_' . get_current_user_id() );
        ?>
        <div class="wrap bos-admin-screen bos-integrations-page">
            <header class="bos-page-hero bos-integrations-hero">
                <div><p class="bos-eyebrow"><?php esc_html_e( 'LEAD INTAKE', 'skelstem' ); ?></p><h1><?php esc_html_e( 'Lead integrations', 'skelstem' ); ?></h1><p><?php esc_html_e( 'Connect the enquiry channels your agency uses. Each channel gets its own credential and source attribution in the lead record.', 'skelstem' ); ?></p></div>
                <span class="bos-integrations-hero-icon dashicons dashicons-rss" aria-hidden="true"></span>
            </header>

            <?php if ( isset( $_GET['saved'] ) ) : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Integration settings saved.', 'skelstem' ); ?></p></div><?php endif; ?>
            <?php if ( isset( $_GET['setup_error'] ) && 'key_required' === sanitize_key( wp_unslash( $_GET['setup_error'] ) ) ) : ?><div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Generate a connection key before enabling this source.', 'skelstem' ); ?></p></div><?php endif; ?>

            <?php if ( is_array( $one_time ) && ! empty( $one_time['key'] ) ) : ?>
                <section class="bos-integration-secret" role="status">
                    <div class="bos-integration-secret-icon dashicons dashicons-lock" aria-hidden="true"></div>
                    <div><p class="bos-eyebrow"><?php esc_html_e( 'COPY THIS KEY NOW', 'skelstem' ); ?></p><h2><?php echo esc_html( External_Lead_Webhooks::SOURCES[ $one_time['source'] ] ?? $one_time['source'] ); ?> <?php esc_html_e( 'connection key', 'skelstem' ); ?></h2><p><?php esc_html_e( 'This key is shown once. Save it in your password manager and add it to the connected service as the X-BOS-Integration-Key header. Rotating the key invalidates the previous one.', 'skelstem' ); ?></p><textarea readonly rows="2" aria-label="<?php esc_attr_e( 'One-time connection key', 'skelstem' ); ?>" onclick="this.select()"><?php echo esc_textarea( $one_time['key'] ); ?></textarea></div>
                </section>
            <?php elseif ( isset( $_GET['key_generated'] ) ) : ?>
                <div class="notice notice-warning"><p><?php esc_html_e( 'The one-time display has expired. Rotate the key again to receive a new one.', 'skelstem' ); ?></p></div>
            <?php endif; ?>

            <div class="bos-integrations-intro"><div><h2><?php esc_html_e( 'Available sources', 'skelstem' ); ?></h2><p><?php esc_html_e( 'SKELSTEM accepts a normalized JSON lead payload from your source or an automation connector such as Make or n8n. Source-specific API access and approvals remain with the agency and provider.', 'skelstem' ); ?></p></div><span class="bos-integrations-secure"><span class="dashicons dashicons-shield" aria-hidden="true"></span><?php esc_html_e( 'Separate key per source', 'skelstem' ); ?></span></div>

            <div class="bos-integration-list">
                <?php foreach ( External_Lead_Webhooks::SOURCES as $source => $label ) : $entry = isset( $settings[ $source ] ) && is_array( $settings[ $source ] ) ? $settings[ $source ] : []; $has_key = ! empty( $entry['key_hash'] ); $active = $has_key && ! empty( $entry['enabled'] ); ?>
                    <article class="bos-integration-card <?php echo $active ? 'is-active' : ''; ?>">
                        <div class="bos-integration-card-icon dashicons <?php echo esc_attr( $this->icon( $source ) ); ?>" aria-hidden="true"></div>
                        <div class="bos-integration-card-main">
                            <div class="bos-integration-title-row"><h3><?php echo esc_html( $label ); ?></h3><span class="bos-integration-status <?php echo $active ? 'is-active' : ( $has_key ? 'is-paused' : 'is-unconfigured' ); ?>"><?php echo esc_html( $active ? __( 'Connected', 'skelstem' ) : ( $has_key ? __( 'Paused', 'skelstem' ) : __( 'Not configured', 'skelstem' ) ) ); ?></span></div>
                            <code class="bos-integration-endpoint"><?php echo esc_html( rest_url( SKELSTEM_REST_NS . '/integrations/leads/' . $source ) ); ?></code>
                            <p><?php echo esc_html( $this->description( $source ) ); ?></p>
                            <?php if ( ! empty( $entry['rotated_at'] ) ) : ?><small><?php printf( esc_html__( 'Key last rotated %s', 'skelstem' ), esc_html( mysql2date( get_option( 'date_format' ), $entry['rotated_at'] ) ) ); ?></small><?php endif; ?>
                        </div>
                        <form class="bos-integration-controls" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <input type="hidden" name="action" value="bos_save_lead_integration"><input type="hidden" name="source" value="<?php echo esc_attr( $source ); ?>">
                            <?php wp_nonce_field( 'bos_save_lead_integration' ); ?>
                            <label><input type="checkbox" name="enabled" value="1" <?php checked( $active ); ?>> <?php esc_html_e( 'Enable', 'skelstem' ); ?></label>
                            <button class="button <?php echo $has_key ? 'button-secondary' : 'button-primary'; ?>" type="submit" name="rotate" value="1"><?php echo esc_html( $has_key ? __( 'Rotate key', 'skelstem' ) : __( 'Generate key', 'skelstem' ) ); ?></button>
                            <?php if ( $has_key ) : ?><button class="button" type="submit"><?php esc_html_e( 'Save status', 'skelstem' ); ?></button><?php endif; ?>
                        </form>
                    </article>
                <?php endforeach; ?>
            </div>

            <section class="bos-integration-guide">
                <div><p class="bos-eyebrow"><?php esc_html_e( 'PAYLOAD GUIDE', 'skelstem' ); ?></p><h2><?php esc_html_e( 'Use one consistent lead format', 'skelstem' ); ?></h2><p><?php esc_html_e( 'Map provider fields to this format in the source or your automation tool. The source is assigned by the endpoint, never trusted from the payload. Unknown fields, owner assignments, and requested stage changes are ignored.', 'skelstem' ); ?></p></div>
                <pre><code>{
  "event_id": "unique-provider-event-id",
  "name": "Prospect name",
  "phone": "+2348000000000",
  "email": "prospect@example.com",
  "message": "Interested in a property in Lekki",
  "property_id": 123,
  "campaign_name": "Lekki enquiries",
  "campaign_id": "campaign-123",
  "ad_id": "ad-456",
  "form_id": "form-789"
}</code></pre>
                <p class="description"><strong><?php esc_html_e( 'Required:', 'skelstem' ); ?></strong> <?php esc_html_e( 'unique event_id, name, and either phone or email. Deliver as JSON with the X-BOS-Integration-Key header. The same event_id can be safely retried for 30 days without creating another lead.', 'skelstem' ); ?></p>
            </section>

            <p class="bos-integrations-privacy"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e( 'Incoming contact information is sent directly to this WordPress site and stored as a SKELSTEM lead. It is not sent to SKELSTEM servers. Keep keys private, use HTTPS on public sites, and disable or rotate a key if the connected account is compromised.', 'skelstem' ); ?></p>
        </div>
        <?php
    }

    private function icon( $source ) {
        $icons = [ 'meta_lead_ads' => 'dashicons-megaphone', 'whatsapp' => 'dashicons-format-chat', 'property_portal' => 'dashicons-admin-multisite', 'external' => 'dashicons-admin-links' ];
        return $icons[ $source ] ?? 'dashicons-admin-links';
    }

    private function description( $source ) {
        $descriptions = [
            'meta_lead_ads' => __( 'Use an approved connector to retrieve Facebook and Instagram Lead Ads details and forward normalized enquiries here.', 'skelstem' ),
            'whatsapp' => __( 'Receive enquiries captured by an approved WhatsApp Business provider or automation workflow.', 'skelstem' ),
            'property_portal' => __( 'Receive enquiry notifications from property listing portals that can send webhooks or HTTP requests.', 'skelstem' ),
            'external' => __( 'A flexible endpoint for approved forms, campaigns, or other lead sources.', 'skelstem' ),
        ];
        return $descriptions[ $source ] ?? '';
    }
}

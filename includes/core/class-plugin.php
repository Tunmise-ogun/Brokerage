<?php
namespace SKELSTEM\Core;

class Plugin {
    private static $instance = null;
    private static $public_lead_form_enqueued = false;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function enqueue_public_lead_form() {
        if ( self::$public_lead_form_enqueued ) return;
        self::$public_lead_form_enqueued = true;

        wp_enqueue_script(
            'skelstem-public-lead-form',
            SKELSTEM_PLUGIN_URL . 'assets/js/public-lead-form.js',
            [],
            SKELSTEM_VERSION,
            true
        );
        wp_localize_script( 'skelstem-public-lead-form', 'SkelstemLeadForm', [
            'endpoint'      => rest_url( SKELSTEM_REST_NS . '/leads' ),
            'tokenEndpoint' => rest_url( SKELSTEM_REST_NS . '/form-token' ),
            'tokenMaxAge'   => 20 * MINUTE_IN_SECONDS,
        ] );
    }

        public function boot() {
    \SKELSTEM\Core\Capabilities::register_filters();
    // The licensing guard must run for frontend, REST, and admin requests.
    ( new \SKELSTEM\Licensing\License_Client() )->register();
    ( new \SKELSTEM\Licensing\Updater() )->register();
    ( new \SKELSTEM\Core\Site_Health() )->register();
    add_action( 'after_setup_theme', [ \SKELSTEM\Leads\Property_Catalog::class, 'ensure_thumbnail_support' ], 100 );
    // Register things at the correct WP lifecycle stage.
    add_action( 'init', [ $this, 'init' ], 5 );

    ( new Rest_Registry() )->register_routes();
    ( new \SKELSTEM\Leads\Inspections() )->register_actions();

           if ( is_admin() ) {
            ( new Admin_Design() )->register();
            ( new \SKELSTEM\Leads\Leads_Admin() )->register();
            ( new \SKELSTEM\Leads\Property_Admin() )->register();
            ( new \SKELSTEM\Leads\Lead_View_Page() )->register();
            ( new \SKELSTEM\Leads\Lead_Actions() )->register();
            ( new \SKELSTEM\Leads\Inspection_Schedule_Page() )->register();
            ( new \SKELSTEM\Leads\Follow_Up_Page() )->register();
            ( new \SKELSTEM\Reports\Reports_Page() )->register();
            ( new \SKELSTEM\Reports\Sales_Performance_Page() )->register();
            ( new \SKELSTEM\Integrations\Integrations_Page() )->register();
            ( new \SKELSTEM\Dashboard\Dashboard_Page() )->register();
            ( new \SKELSTEM\Notifications\Notifications_UI() )->register();
            ( new \SKELSTEM\Notifications\Reminder_Monitor() )->register();
            ( new \SKELSTEM\Deals\Deal_Desk() )->admin_register();
            ( new Settings() )->register();
        }

    add_shortcode( 'skelstem_lead_form', [ $this, 'render_lead_form_shortcode' ] );
}

public function init() {
    load_plugin_textdomain(
        'skelstem',
        false,
        dirname( plugin_basename( SKELSTEM_PLUGIN_FILE ) ) . '/languages'
    );

    // Reconcile roles + caps once per definition change (also covers ZIP upgrades).
    \SKELSTEM\Core\Capabilities::maybe_upgrade();

    ( new \SKELSTEM\Leads\Property_Catalog() )->register();
    ( new \SKELSTEM\Leads\WhatsApp_Capture() )->register();
    ( new \SKELSTEM\Leads\Leads_CPT() )->register();
    ( new \SKELSTEM\Leads\Activities() )->register();
    ( new \SKELSTEM\Leads\Inspections() )->register();
    ( new \SKELSTEM\Deals\Deal_Desk() )->register();
    ( new \SKELSTEM\Notifications\Notifications() )->register();
    ( new \SKELSTEM\Notifications\Digest() )->register();
}
        public function render_lead_form_shortcode( $atts ) {
        $atts = shortcode_atts( [ 'id' => '' ], (array) $atts, 'skelstem_lead_form' );
        $form_id = sanitize_html_class( $atts['id'] );
        self::enqueue_public_lead_form();
        $ts  = time();
        $sig = hash_hmac( 'sha256', (string) $ts, \SKELSTEM\Leads\Leads_REST::form_secret() );

        ob_start();
        ?>
        <form <?php if ( $form_id ) : ?>id="<?php echo esc_attr( $form_id ); ?>" <?php endif; ?>class="skelstem-lead-form" data-skelstem-form style="position:relative;">
            <input type="hidden" name="sk_ts" value="<?php echo esc_attr( $ts ); ?>">
            <input type="hidden" name="sk_sig" value="<?php echo esc_attr( $sig ); ?>">
            <input type="hidden" name="submission_id" value="">
            <div style="position:absolute;left:-9999px;top:-9999px;height:0;overflow:hidden;" aria-hidden="true">
                <label>Website <input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label>
            </div>

            <p><label>Name <input type="text" name="name" required></label></p>
            <p><label>Phone <input type="tel" name="phone" required></label></p>
            <p><label>Email <input type="email" name="email"></label></p>
            <p><label>Message <textarea name="message"></textarea></label></p>
            <p class="skelstem-form-privacy-note" style="font-size:.875rem;line-height:1.55;color:#5c6b76;">By sending this enquiry, you ask us to use these details to respond and, where relevant, coordinate a property viewing. <a href="<?php echo esc_url( get_privacy_policy_url() ); ?>">Read our Privacy Policy</a>.</p>
            <p><button type="submit">Send inquiry</button></p>
            <div class="skelstem-form-status" data-skelstem-status></div>
        </form>
        <?php
        return ob_get_clean();
    }
    }

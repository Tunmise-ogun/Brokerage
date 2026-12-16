<?php
namespace SKELSTEM\Leads;

/**
 * WhatsApp enquiry capture.
 *
 * Most Nigerian property enquiries start on WhatsApp. A bare wa.me link sends
 * the visitor to an agent's phone and Brokerage OS never sees it. This module:
 *
 * - opens WhatsApp with a message that names the property and its link;
 * - optionally asks for name and phone first, creating a real lead (source
 *   "website_whatsapp") that is linked to the property, routed by the website
 *   sales rotation, and quoted as a reference in the WhatsApp message;
 * - lets the visitor skip that step, while still counting the tap on the
 *   property so managers can see WhatsApp demand per listing;
 * - adds a phone-only action bar (WhatsApp + Request a viewing) to listings.
 *
 * Nobody is ever blocked from reaching the agency: if saving the lead fails,
 * WhatsApp still opens. No WhatsApp Business API or paid provider is needed.
 */
class WhatsApp_Capture {
    const SOURCE   = 'website_whatsapp';
    const TAP_META = 'skelstem_property_whatsapp_taps';

    private static $dialog_needed = false;
    private static $enqueued = false;

    public function register() {
        add_shortcode( 'bos_whatsapp_button', [ self::class, 'shortcode' ] );
        add_action( 'wp_footer', [ self::class, 'maybe_upgrade_existing_links' ], 4 );
        add_action( 'wp_footer', [ self::class, 'render_mobile_action_bar' ], 5 );
        add_action( 'wp_footer', [ self::class, 'render_dialog' ], 15 ); // before footer scripts (20)
        add_filter( 'body_class', [ self::class, 'body_class' ] );
        if ( is_admin() ) {
            add_filter( 'manage_' . Property_Catalog::POST_TYPE . '_posts_columns', [ self::class, 'admin_column' ] );
            add_action( 'manage_' . Property_Catalog::POST_TYPE . '_posts_custom_column', [ self::class, 'admin_column_value' ], 10, 2 );
        }
    }

    /* ---------------- Settings ---------------- */

    public static function settings() {
        $opts = get_option( 'skelstem_settings', [] );
        return [
            'number'     => self::normalise_number( $opts['whatsapp_number'] ?? '' ),
            'ask'        => ! isset( $opts['whatsapp_ask_details'] ) || ! empty( $opts['whatsapp_ask_details'] ),
            'action_bar' => ! isset( $opts['mobile_action_bar'] ) || ! empty( $opts['mobile_action_bar'] ),
            'upgrade'    => ! isset( $opts['whatsapp_upgrade_links'] ) || ! empty( $opts['whatsapp_upgrade_links'] ),
        ];
    }

    /** Digits only, international format without "+", e.g. 2347040457875. Local 0-prefixed Nigerian numbers are converted. */
    public static function normalise_number( $raw ) {
        $digits = preg_replace( '/\D+/', '', (string) $raw );
        if ( strlen( $digits ) === 11 && 0 === strpos( $digits, '0' ) ) $digits = '234' . substr( $digits, 1 );
        return ( strlen( $digits ) >= 10 && strlen( $digits ) <= 15 ) ? $digits : '';
    }

    public static function enabled() {
        return '' !== self::settings()['number'];
    }

    /* ---------------- Message and link ---------------- */

    public static function message( $property_id = 0, $name = '', $reference = 0 ) {
        $property_id = absint( $property_id );
        $is_property = $property_id && get_post_type( $property_id ) === Property_Catalog::POST_TYPE;
        $lines = [];
        $lines[] = $is_property
            ? sprintf( __( 'Hello, I am interested in %s.', 'skelstem' ), get_the_title( $property_id ) )
            : __( 'Hello, I am looking for a property.', 'skelstem' );
        if ( $is_property ) $lines[] = get_permalink( $property_id );
        if ( $name !== '' ) $lines[] = sprintf( __( 'My name is %s.', 'skelstem' ), $name );
        if ( $reference ) $lines[] = sprintf( __( 'Enquiry ref: #%d', 'skelstem' ), (int) $reference );
        return implode( "\n", $lines );
    }

    public static function link( $property_id = 0 ) {
        $number = self::settings()['number'];
        return 'https://wa.me/' . $number . '?text=' . rawurlencode( self::message( $property_id ) );
    }

    /* ---------------- Button ---------------- */

    public static function shortcode( $atts ) {
        $atts = shortcode_atts( [ 'label' => __( 'Chat on WhatsApp', 'skelstem' ), 'property' => '', 'class' => '' ], (array) $atts, 'bos_whatsapp_button' );
        $property_id = absint( $atts['property'] );
        if ( ! $property_id && is_singular( Property_Catalog::POST_TYPE ) ) $property_id = get_queried_object_id();
        return self::button( $property_id, $atts['label'], $atts['class'] );
    }

    public static function button( $property_id = 0, $label = '', $extra_class = '' ) {
        if ( ! self::enabled() ) return '';
        $property_id = absint( $property_id );
        if ( $property_id && ! Property_Catalog::is_public( $property_id ) ) $property_id = 0;
        self::enqueue();
        $label = $label !== '' ? $label : __( 'Chat on WhatsApp', 'skelstem' );
        $class = trim( 'bos-whatsapp-button ' . sanitize_html_class( $extra_class ) );
        $icon  = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12.04 2a9.9 9.9 0 0 0-8.5 15l-1.4 5.1 5.24-1.37A9.9 9.9 0 1 0 12.04 2Zm0 18.1a8.2 8.2 0 0 1-4.18-1.14l-.3-.18-3.1.81.83-3.03-.2-.31a8.2 8.2 0 1 1 6.95 3.85Zm4.5-6.14c-.25-.12-1.46-.72-1.69-.8-.23-.08-.39-.12-.56.13-.16.24-.64.8-.79.96-.14.17-.29.19-.53.06a6.7 6.7 0 0 1-3.35-2.93c-.25-.43.25-.4.72-1.34.08-.16.04-.3-.02-.42-.06-.12-.56-1.34-.76-1.84-.2-.48-.4-.42-.56-.42h-.47a.9.9 0 0 0-.66.31 2.77 2.77 0 0 0-.86 2.06 4.8 4.8 0 0 0 1 2.56 11 11 0 0 0 4.22 3.73c1.57.68 2.19.74 2.98.62.48-.07 1.46-.6 1.67-1.18.2-.58.2-1.08.14-1.18-.06-.1-.22-.17-.47-.29Z"/></svg>';
        return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( self::link( $property_id ) ) . '" target="_blank" rel="noopener" data-bos-whatsapp data-property-id="' . (int) $property_id . '" data-property-title="' . esc_attr( $property_id ? get_the_title( $property_id ) : '' ) . '" data-property-url="' . esc_url( $property_id ? get_permalink( $property_id ) : '' ) . '">' . $icon . '<span>' . esc_html( $label ) . '</span></a>';
    }

    /**
     * Sites often already have hard-coded wa.me links in page-builder widgets.
     * Load the capture script site-wide so links to the agency's own number are
     * upgraded in place (same look, now captured) without editing any page.
     */
    public static function maybe_upgrade_existing_links() {
        if ( is_admin() || ! self::enabled() || ! self::settings()['upgrade'] ) return;
        self::enqueue();
    }

    private static function enqueue() {
        self::$dialog_needed = true;
        if ( self::$enqueued ) return;
        self::$enqueued = true;
        Property_Catalog::enqueue_public_style();
        \SKELSTEM\Core\Plugin::enqueue_public_lead_form();
        wp_enqueue_script( 'bos-whatsapp-capture', SKELSTEM_PLUGIN_URL . 'assets/js/whatsapp-capture.js', [ 'skelstem-public-lead-form' ], SKELSTEM_VERSION, true );
        $s = self::settings();
        wp_localize_script( 'bos-whatsapp-capture', 'BosWhatsApp', [
            'number'        => $s['number'],
            'ask'           => $s['ask'] ? 1 : 0,
            'tapEndpoint'   => rest_url( SKELSTEM_REST_NS . '/whatsapp-tap' ),
            'upgradeLinks'  => $s['upgrade'] ? 1 : 0,
            'page'          => self::page_property(),
            'textHello'     => __( 'Hello, I am interested in %s.', 'skelstem' ),
            'textGeneral'   => __( 'Hello, I am looking for a property.', 'skelstem' ),
            'textName'      => __( 'My name is %s.', 'skelstem' ),
            'textRef'       => __( 'Enquiry ref: #%d', 'skelstem' ),
        ] );
    }

    /** The property this page is about, so upgraded links can name it. */
    private static function page_property() {
        if ( ! is_singular( Property_Catalog::POST_TYPE ) ) return [ 'id' => 0, 'title' => '', 'url' => '' ];
        $id = get_queried_object_id();
        if ( ! Property_Catalog::is_public( $id ) ) return [ 'id' => 0, 'title' => '', 'url' => '' ];
        return [ 'id' => $id, 'title' => get_the_title( $id ), 'url' => get_permalink( $id ) ];
    }

    /* ---------------- Quick-details dialog ---------------- */

    public static function render_dialog() {
        if ( ! self::$dialog_needed || ! self::settings()['ask'] ) return;
        $token = Leads_REST::issue_form_token();
        ?>
        <dialog class="bos-whatsapp-dialog" data-bos-whatsapp-dialog aria-labelledby="bos-whatsapp-dialog-title">
            <form class="bos-whatsapp-form" data-bos-whatsapp-form novalidate>
                <div class="bos-whatsapp-dialog-head">
                    <h2 id="bos-whatsapp-dialog-title"><?php esc_html_e( 'Chat with us on WhatsApp', 'skelstem' ); ?></h2>
                    <button type="button" class="bos-whatsapp-close" data-bos-whatsapp-close aria-label="<?php esc_attr_e( 'Close', 'skelstem' ); ?>">&times;</button>
                </div>
                <p class="bos-whatsapp-property" data-bos-whatsapp-property></p>
                <p class="bos-whatsapp-intro"><?php esc_html_e( 'Share your name and number so an agent can reply even if the chat drops.', 'skelstem' ); ?></p>
                <input type="hidden" name="property_id" value="0">
                <input type="hidden" name="channel" value="whatsapp">
                <input type="hidden" name="sk_ts" value="<?php echo esc_attr( $token['sk_ts'] ); ?>">
                <input type="hidden" name="sk_sig" value="<?php echo esc_attr( $token['sk_sig'] ); ?>">
                <input type="hidden" name="submission_id" value="">
                <div class="bos-property-honeypot" aria-hidden="true"><label>Website <input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label></div>
                <label><?php esc_html_e( 'Your name', 'skelstem' ); ?> <input type="text" name="name" autocomplete="name" required maxlength="120"></label>
                <label><?php esc_html_e( 'Phone number', 'skelstem' ); ?> <input type="tel" name="phone" autocomplete="tel" inputmode="tel" required maxlength="30"></label>
                <button type="submit" class="bos-whatsapp-continue"><?php esc_html_e( 'Continue to WhatsApp', 'skelstem' ); ?></button>
                <a class="bos-whatsapp-skip" href="#" target="_blank" rel="noopener" data-bos-whatsapp-skip><?php esc_html_e( 'Skip and open WhatsApp', 'skelstem' ); ?></a>
                <p class="bos-whatsapp-status" data-bos-whatsapp-status aria-live="polite"></p>
                <p class="bos-whatsapp-privacy"><?php printf( wp_kses( __( 'We use these details only to reply about property. <a href="%s">Privacy Policy</a>.', 'skelstem' ), [ 'a' => [ 'href' => [] ] ] ), esc_url( get_privacy_policy_url() ) ); ?></p>
            </form>
        </dialog>
        <?php
    }

    /* ---------------- Phone action bar on listings ---------------- */

    private static function action_bar_applies() {
        if ( ! is_singular( Property_Catalog::POST_TYPE ) || ! self::settings()['action_bar'] ) return false;
        $id = get_queried_object_id();
        return Property_Catalog::is_public( $id ) && ( self::enabled() || Property_Catalog::can_receive_inquiries( $id ) );
    }

    public static function body_class( $classes ) {
        if ( self::action_bar_applies() ) $classes[] = 'bos-has-mobile-actions';
        return $classes;
    }

    public static function render_mobile_action_bar() {
        if ( ! self::action_bar_applies() ) return;
        $id = get_queried_object_id();
        $whatsapp = self::button( $id, __( 'WhatsApp', 'skelstem' ), 'bos-mobile-action' );
        $viewing  = '';
        if ( Property_Catalog::can_receive_inquiries( $id ) ) {
            $viewing = '<a class="bos-mobile-action bos-mobile-action-primary" href="#property-enquiry" data-bos-viewing-request data-viewing-message="' . esc_attr( sprintf( __( 'Hello, I would like to arrange a viewing for %s. Please let me know what times are available.', 'skelstem' ), get_the_title( $id ) ) ) . '">' . esc_html__( 'Request a viewing', 'skelstem' ) . '</a>';
        }
        if ( ! $whatsapp && ! $viewing ) return;
        echo '<nav class="bos-mobile-actions" data-bos-mobile-actions aria-label="' . esc_attr__( 'Contact about this property', 'skelstem' ) . '">' . $whatsapp . $viewing . '</nav>';
    }

    /* ---------------- Tap counter (skip path) ---------------- */

    public function register_routes() {
        register_rest_route( SKELSTEM_REST_NS, '/whatsapp-tap', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'record_tap' ],
            'permission_callback' => '__return_true', // public; token and rate limit checked inside
        ] );
    }

    public function record_tap( $request ) {
        if ( ! Leads_REST::verify_token( $request->get_param( 'sk_ts' ), $request->get_param( 'sk_sig' ) ) ) {
            return new \WP_REST_Response( null, 204 ); // silently ignore: this is only a counter
        }
        $ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
        $key = 'bos_wa_tap_' . hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
        $count = (int) get_transient( $key );
        if ( $count >= 30 ) return new \WP_REST_Response( null, 204 );
        set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );

        $property_id = absint( $request->get_param( 'property_id' ) );
        if ( $property_id && Property_Catalog::is_public( $property_id ) ) {
            update_post_meta( $property_id, self::TAP_META, (int) get_post_meta( $property_id, self::TAP_META, true ) + 1 );
        }
        return new \WP_REST_Response( null, 204 );
    }

    /* ---------------- Admin: taps per property ---------------- */

    public static function admin_column( $columns ) {
        $columns['bos_whatsapp_taps'] = __( 'WhatsApp taps', 'skelstem' );
        return $columns;
    }

    public static function admin_column_value( $column, $post_id ) {
        if ( 'bos_whatsapp_taps' !== $column ) return;
        echo (int) get_post_meta( $post_id, self::TAP_META, true );
    }
}

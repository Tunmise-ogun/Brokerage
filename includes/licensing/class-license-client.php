<?php
namespace SKELSTEM\Licensing;

/** Signed licensing client and server-side feature guard for SKELSTEM Brokerage OS. */
class License_Client {
    const OPTION = 'skelstem_license_observe';
    private static $licensed_result = null;

    public function register() {
        add_action( 'admin_menu', [ $this, 'menu' ] );
        add_action( 'init', [ $this, 'schedule_heartbeat' ], 20 );
        add_action( 'skelstem_license_heartbeat', [ $this, 'run_heartbeat' ] );
        add_action( 'admin_post_skelstem_license_activate', [ $this, 'activate' ] );
        add_action( 'admin_post_skelstem_license_check', [ $this, 'check' ] );
        add_action( 'admin_post_skelstem_license_deactivate', [ $this, 'deactivate' ] );
        add_filter( 'user_has_cap', [ self::class, 'filter_unlicensed_capabilities' ], 99, 4 );
        add_filter( 'rest_pre_dispatch', [ self::class, 'gate_rest_requests' ], 5, 3 );
        add_filter( 'pre_do_shortcode_tag', [ self::class, 'gate_public_shortcodes' ], 10, 4 );
        add_action( 'pre_get_posts', [ self::class, 'hide_public_property_queries' ], 1 );
        add_action( 'admin_notices', [ self::class, 'admin_notice' ] );
    }

    /**
     * Warn licence managers before the signed offline grace runs out, and say
     * plainly when public listings and enquiries are switched off. Without this
     * a stalled WP-Cron or blocked outbound request lets a client's catalogue
     * disappear with no warning in the dashboard.
     */
    public static function admin_notice() {
        if ( ! self::enforcement_enabled() || ! current_user_can( 'bos_manage_settings' ) ) return;
        if ( isset( $_GET['page'] ) && 'bos-licensing' === $_GET['page'] ) return;
        $link = '<a href="' . esc_url( admin_url( 'admin.php?page=bos-licensing' ) ) . '">' . esc_html__( 'Open Licensing', 'skelstem' ) . '</a>';
        if ( ! self::licensed_for_operations() ) {
            $impact = self::lapse_blocks_public_site()
                ? __( 'Public property listings and enquiry forms are switched off and new workflow changes are blocked. Existing records can still be viewed and exported.', 'skelstem' )
                : __( 'Your website and enquiry forms keep working and new enquiries are still saved, but your team cannot update leads, inspections, offers, deals or properties until it is renewed. Existing records can be viewed and exported.', 'skelstem' );
            echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Brokerage OS licence is not active.', 'skelstem' ) . '</strong> ' . esc_html( $impact ) . ' ' . $link . '</p></div>';
            return;
        }
        $state  = get_option( self::OPTION, [] );
        $claims = self::signed_claims( is_array( $state ) ? ( $state['signed_status'] ?? '' ) : '' );
        $grace  = (int) ( $claims['grace_until'] ?? 0 );
        $next   = (int) ( $claims['next_check'] ?? 0 );
        $days   = (int) floor( ( $grace - time() ) / DAY_IN_SECONDS );
        // Only warn when the scheduled refresh is overdue by a day, so healthy
        // sites never see this whatever grace length the licence server issues.
        if ( $grace && $next && time() - $next > DAY_IN_SECONDS ) {
            /* translators: %d: number of days */
            $msg = sprintf( _n( 'Brokerage OS could not refresh its licence recently. In %d day, team changes will pause unless it reconnects.', 'Brokerage OS could not refresh its licence recently. In %d days, team changes will pause unless it reconnects.', max( 0, $days ), 'skelstem' ), max( 0, $days ) );
            echo '<div class="notice notice-warning"><p>' . esc_html( $msg ) . ' ' . esc_html__( 'Check that scheduled tasks (cron) run and that the server can make outbound HTTPS requests, then use Check licence now.', 'skelstem' ) . ' ' . $link . '</p></div>';
        }
    }

    /** This commercial build enforces licensing. The older pilot ZIP remains unchanged. */
    public static function enforcement_enabled() {
        return true;
    }

    /**
     * Whether a lapsed licence also switches off the public catalogue and
     * enquiry capture. Default false: the agency's buyers keep seeing listings
     * and their enquiries keep arriving, so a lapse never looks like a broken
     * website. Only staff workflow changes are paused. SKELSTEM can opt a site
     * back into the stricter behaviour with this filter.
     */
    public static function lapse_blocks_public_site() {
        return (bool) apply_filters( 'skelstem_license_lapse_blocks_public', false );
    }

    /** Public, unauthenticated lead-intake routes that stay open during a lapse. */
    private static function is_public_intake_route( $route, $method ) {
        $ns = '/' . SKELSTEM_REST_NS;
        if ( 'GET' === $method && $route === $ns . '/form-token' ) return true;
        if ( 'POST' !== $method ) return false;
        if ( $route === $ns . '/leads' && ! is_user_logged_in() ) return true;
        if ( $route === $ns . '/whatsapp-tap' ) return true;
        return 0 === strpos( $route, $ns . '/integrations/leads/' );
    }

    private static function signed_claims( $token ) {
        $parts = explode( '.', (string) $token );
        if ( 3 !== count( $parts ) ) return [];
        $payload = base64_decode( strtr( $parts[1], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $parts[1] ) % 4 ) % 4 ), true );
        $claims = false === $payload ? null : json_decode( $payload, true );
        return is_array( $claims ) ? $claims : [];
    }

    /** Verify cached signed status locally; normal page views do not call the service. */
    public static function licensed_for_operations() {
        if ( ! self::enforcement_enabled() ) return true;
        if ( null !== self::$licensed_result ) return self::$licensed_result;
        $state = get_option( self::OPTION, [] );
        if ( ! is_array( $state ) || 'active' !== ( $state['status'] ?? '' ) || empty( $state['signed_status'] ) ) return self::$licensed_result = false;
        if ( true !== self::verify_signed_response( $state, [ 'signed_status' => $state['signed_status'] ] ) ) return self::$licensed_result = false;
        $claims = self::signed_claims( $state['signed_status'] );
        return self::$licensed_result = ( 'active' === ( $claims['status'] ?? '' ) && is_numeric( $claims['grace_until'] ?? null ) && (int) $claims['grace_until'] > time() );
    }

    /** Preserve views, exports and licensing controls; block business mutations when unlicensed. */
    public static function filter_unlicensed_capabilities( $allcaps, $caps, $args, $user ) {
        if ( ! self::enforcement_enabled() || self::licensed_for_operations() ) return $allcaps;
        $read_caps = [ 'bos_export_data', 'bos_manage_settings', 'edit_bos_properties', 'read_private_bos_properties', 'read' ];
        foreach ( \SKELSTEM\Core\Capabilities::all() as $cap ) {
            if ( 0 === strpos( $cap, 'bos_view_' ) || in_array( $cap, $read_caps, true ) ) continue;
            unset( $allcaps[ $cap ] );
        }
        return $allcaps;
    }

    /** Enforce at the REST boundary too, including public lead forms and custom routes. */
    public static function gate_rest_requests( $result, $server, $request ) {
        if ( null !== $result || ! self::enforcement_enabled() ) return $result;
        $route = (string) $request->get_route();
        $method = strtoupper( (string) $request->get_method() );
        $is_bos = 0 === strpos( $route, '/' . SKELSTEM_REST_NS . '/' );
        $is_property_route = 0 === strpos( $route, '/wp/v2/skelstem_property' ) || ( $is_bos && false !== strpos( $route, '/properties' ) );
        if ( ! $is_bos && ! $is_property_route ) return $result;
        if ( self::licensed_for_operations() ) return $result;
        if ( ! self::lapse_blocks_public_site() ) {
            // Soft lapse: public catalogue reads and enquiry intake continue;
            // every other Brokerage OS write (staff workflow) is paused.
            if ( self::is_public_intake_route( $route, $method ) ) return $result;
            if ( in_array( $method, [ 'GET', 'HEAD', 'OPTIONS' ], true ) ) return $result;
            return new \WP_Error( 'bos_license_required', 'This Brokerage OS licence needs renewal. Existing records can be viewed and exported; changes are paused until the licence is renewed.', [ 'status' => 403 ] );
        }
        $is_property_write = $is_property_route && ! in_array( $method, [ 'GET', 'HEAD', 'OPTIONS' ], true );
        $is_public_property_read = $is_property_route
            && in_array( $method, [ 'GET', 'HEAD' ], true )
            && ! current_user_can( 'edit_bos_properties' );
        if ( $is_public_property_read || $is_property_write || ( $is_bos && ! in_array( $method, [ 'GET', 'HEAD', 'OPTIONS' ], true ) ) ) {
            return new \WP_Error( 'bos_license_required', 'This Brokerage OS installation needs an active licence to provide this feature. Authorized staff can still view and export existing records.', [ 'status' => 403 ] );
        }
        return $result;
    }

    /** Keep shortcode content in place, but stop it rendering licensed catalogue/enquiry features. */
    public static function gate_public_shortcodes( $output, $tag, $attr, $match ) {
        $is_bos_shortcode = 0 === strpos( (string) $tag, 'bos_property_' ) || 'bos_featured_properties' === $tag || 'skelstem_lead_form' === $tag;
        if ( ! $is_bos_shortcode || ! self::enforcement_enabled() || ! self::lapse_blocks_public_site() || self::licensed_for_operations() ) return $output;
        if ( $is_bos_shortcode ) {
            // Visitors cannot act on "contact the site administrator"; give them a next step.
            $message = apply_filters( 'skelstem_license_required_message', __( 'Our online listings are being updated. Please call or message us and we will help you find a property directly.', 'skelstem' ) );
            return '<div class="bos-license-required" role="status">' . esc_html( $message ) . '</div>';
        }
        return $output;
    }

    /** Leave existing WordPress admin data accessible while hiding public property queries. */
    public static function hide_public_property_queries( $query ) {
        if ( ! self::enforcement_enabled() || is_admin() || ! self::lapse_blocks_public_site() || self::licensed_for_operations() ) return;
        $post_type = $query->get( 'post_type' );
        $requests_properties = 'skelstem_property' === $post_type || ( is_array( $post_type ) && in_array( 'skelstem_property', $post_type, true ) );
        $requests_property_page = $query->is_main_query() && ( $query->is_post_type_archive( 'skelstem_property' ) || $query->is_singular( 'skelstem_property' ) );
        if ( $requests_properties || $requests_property_page ) $query->set( 'post__in', [ 0 ] );
    }

    public function schedule_heartbeat() {
        if ( ! wp_next_scheduled( 'skelstem_license_heartbeat' ) ) wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'skelstem_license_heartbeat' );
    }

    /** Refresh the signed entitlement when due; connection failures preserve the signed offline grace. */
    public function run_heartbeat() {
        $state = get_option( self::OPTION, [] );
        if ( empty( $state['activation_id'] ) || empty( $state['activation_token'] ) || empty( $state['endpoint'] ) ) return;
        $claims = self::signed_claims( $state['signed_status'] ?? '' );
        if ( is_numeric( $claims['next_check'] ?? null ) && (int) $claims['next_check'] > time() ) return;
        $data = $this->call( $state['endpoint'], '/licensing/v1/activations/' . rawurlencode( $state['activation_id'] ) . '/heartbeat', [ 'activation_token' => $state['activation_token'], 'plugin_version' => SKELSTEM_VERSION ] );
        if ( is_wp_error( $data ) ) return;
        $data['activation_id'] = $state['activation_id'];
        $this->save_verified( $state, $data );
    }

    public function menu() {
        add_submenu_page( 'skelstem-dashboard', 'Licensing', 'Licensing', 'bos_manage_settings', 'bos-licensing', [ $this, 'render' ] );
    }

    /** Turn a licensing-service error code into a sentence an agency admin can act on. */
    private static function service_error_message( $code, $status ) {
        $messages = [
            'unauthorized'     => 'The licensing service no longer recognises this site\'s activation. It may have been deactivated or reissued. Enter a current activation key from SKELSTEM and choose Activate this site.',
            'invalid_key'      => 'That activation key was not accepted. Check it with SKELSTEM and try again.',
            'seat_limit'       => 'This licence is already active on its allowed number of sites. Deactivate an old site or ask SKELSTEM to transfer the licence.',
            'license_expired'  => 'This licence has expired. Contact SKELSTEM to renew it.',
            'revoked'          => 'This licence has been revoked. Contact SKELSTEM.',
            'rate_limited'     => 'Too many licence requests in a short time. Wait a few minutes and try again.',
        ];
        if ( isset( $messages[ $code ] ) ) return $messages[ $code ];
        if ( '' === $code ) return 'The licensing service response could not be verified (HTTP ' . (int) $status . '). Check the endpoint and that this server can make outbound HTTPS requests.';
        return 'The licensing service refused this request (' . $code . '). Contact SKELSTEM with this code.';
    }

    private function redirect( $notice ) {
        wp_safe_redirect( add_query_arg( [ 'page' => 'bos-licensing', 'license_notice' => rawurlencode( $notice ) ], admin_url( 'admin.php' ) ) );
        exit;
    }

    private function post_guard() {
        if ( ! current_user_can( 'bos_manage_settings' ) ) wp_die( esc_html__( 'You are not allowed to manage licensing.', 'skelstem' ), 403 );
        check_admin_referer( 'skelstem_license_action' );
    }

    private function local_id( $state ) {
        if ( empty( $state['installation_id'] ) ) $state['installation_id'] = wp_generate_uuid4();
        return $state['installation_id'];
    }

    private static function default_endpoint() {
        $environment = defined( 'WP_ENVIRONMENT_TYPE' ) ? WP_ENVIRONMENT_TYPE : 'production';
        return 'staging' === $environment
            ? 'https://skelstem-licensing-staging.wpchipsagency.workers.dev'
            : 'https://skelstem-licensing-production.wpchipsagency.workers.dev';
    }

    private function endpoint( $raw ) {
        $url = esc_url_raw( trim( (string) $raw ) );
        $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        $local = in_array( $host, [ 'localhost', '127.0.0.1', 'host.docker.internal' ], true ) || ( is_string( $host ) && ( '.local' === substr( $host, -6 ) || '.test' === substr( $host, -5 ) ) );
        $known_hosts = [
            'skelstem-licensing-prototype.wpchipsagency.workers.dev',
            'skelstem-licensing-staging.wpchipsagency.workers.dev',
            'skelstem-licensing-production.wpchipsagency.workers.dev',
        ];
        $custom_host = defined( 'SKELSTEM_LICENSE_API_HOST' ) ? strtolower( (string) SKELSTEM_LICENSE_API_HOST ) : '';
        if ( ! $host || ( ! in_array( $host, $known_hosts, true ) && ( ! $custom_host || $custom_host !== $host ) && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG && $local ) ) ) return '';
        if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) && ! ( defined( 'WP_DEBUG' ) && WP_DEBUG && $local ) ) return '';
        return untrailingslashit( $url );
    }

    private function call( $endpoint, $path, $body, $token = '' ) {
        $args = [ 'timeout' => 12, 'redirection' => 0, 'headers' => [ 'Content-Type' => 'application/json' ], 'body' => wp_json_encode( $body ) ];
        if ( $token ) $args['headers']['Authorization'] = 'Bearer ' . $token;
        $response = wp_remote_post( $endpoint . $path, $args );
        if ( is_wp_error( $response ) ) return new \WP_Error( 'license_offline', $response->get_error_message() );
        $status = wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) return new \WP_Error( 'license_rejected', self::service_error_message( isset( $data['error'] ) ? sanitize_key( $data['error'] ) : '', $status ) );
        return $data;
    }

    private static function verify_signed_response( $state, $data ) {
        $pem = defined( 'SKELSTEM_LICENSE_PUBLIC_KEY_PEM' ) ? SKELSTEM_LICENSE_PUBLIC_KEY_PEM : '';
        if ( ! is_string( $pem ) || '' === trim( $pem ) ) return 'missing_public_key';
        if ( ! function_exists( 'openssl_verify' ) ) return 'openssl_unavailable';
        $token = isset( $data['signed_status'] ) ? (string) $data['signed_status'] : '';
        $parts = explode( '.', $token );
        if ( 3 !== count( $parts ) ) return 'invalid_response';
        $header = base64_decode( strtr( $parts[0], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $parts[0] ) % 4 ) % 4 ), true );
        $signature = base64_decode( strtr( $parts[2], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $parts[2] ) % 4 ) % 4 ), true );
        $payload = base64_decode( strtr( $parts[1], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $parts[1] ) % 4 ) % 4 ), true );
        if ( false === $header || false === $signature || false === $payload ) return 'invalid_response';
        $header = json_decode( $header, true );
        if ( ! is_array( $header ) || 'RS256' !== ( $header['alg'] ?? '' ) || 'JWT' !== ( $header['typ'] ?? '' ) ) return 'invalid_response';
        $ok = openssl_verify( $parts[0] . '.' . $parts[1], $signature, $pem, OPENSSL_ALGO_SHA256 );
        if ( 1 !== $ok ) return 'signature_mismatch';
        $claims = json_decode( $payload, true );
        $valid_statuses = [ 'active', 'expired', 'revoked', 'inactive', 'pending' ];
        if ( ! is_array( $claims ) || ( $claims['product'] ?? '' ) !== 'brokerage-os' || ! in_array( $claims['status'] ?? '', $valid_statuses, true ) ) return 'claims_mismatch';
        $expected_issuer = defined( 'SKELSTEM_LICENSE_EXPECTED_ISSUER' ) ? (string) SKELSTEM_LICENSE_EXPECTED_ISSUER : '';
        if ( '' === $expected_issuer ) {
            $host = strtolower( (string) wp_parse_url( $state['endpoint'] ?? '', PHP_URL_HOST ) );
            $issuers = [
                'skelstem-licensing-prototype.wpchipsagency.workers.dev' => 'skelstem-licensing-prototype',
                'skelstem-licensing-staging.wpchipsagency.workers.dev' => 'skelstem-licensing-staging',
                'skelstem-licensing-production.wpchipsagency.workers.dev' => 'skelstem-licensing-production',
            ];
            $expected_issuer = $issuers[ $host ] ?? '';
        }
        if ( '' === $expected_issuer || ( $claims['iss'] ?? '' ) !== $expected_issuer ) return 'issuer_mismatch';
        if ( ( $claims['installation_id'] ?? '' ) !== ( $state['installation_id'] ?? '' ) ) return 'installation_mismatch';
        if ( ( $claims['site_url'] ?? '' ) !== home_url( '/' ) ) return 'site_url_mismatch';
        if ( empty( $claims['activation_id'] ) || ( ! empty( $data['activation_id'] ) && $claims['activation_id'] !== $data['activation_id'] ) || empty( $claims['license_ref'] ) ) return 'claims_mismatch';
        $now = time();
        if ( ! is_numeric( $claims['iat'] ?? null ) || (int) $claims['iat'] > $now + 300 || ! is_numeric( $claims['exp'] ?? null ) || (int) $claims['exp'] <= $now ) return 'claims_expired';
        if ( ! is_numeric( $claims['next_check'] ?? null ) || ! is_numeric( $claims['grace_until'] ?? null ) ) return 'claims_mismatch';
        $environment = defined( 'WP_ENVIRONMENT_TYPE' ) ? WP_ENVIRONMENT_TYPE : 'production';
        if ( ! in_array( $environment, [ 'production', 'staging', 'local', 'development' ], true ) ) $environment = 'production';
        if ( ( $claims['environment'] ?? '' ) !== $environment ) return 'claims_mismatch';
        return true;
    }

    private function save_verified( $state, $data ) {
        $verification = $this->verify_signed_response( $state, $data );
        if ( true !== $verification ) return $verification;
        $claims = self::signed_claims( $data['signed_status'] );
        $state['signed_status'] = (string) $data['signed_status'];
        $state['status'] = sanitize_key( $claims['status'] ?? ( $data['decision'] ?? 'inactive' ) );
        $state['last_check'] = time();
        $state['next_check'] = (int) ( $claims['next_check'] ?? 0 );
        $state['grace_until'] = (int) ( $claims['grace_until'] ?? 0 );
        $state['entitlements'] = is_array( $claims['entitlements'] ?? null ) ? $claims['entitlements'] : [];
        $state['license_ref'] = sanitize_text_field( $claims['license_ref'] ?? '' );
        $state['activation_id'] = sanitize_text_field( $data['activation_id'] ?? '' );
        if ( ! empty( $data['activation_token'] ) ) $state['activation_token'] = sanitize_text_field( $data['activation_token'] );
        update_option( self::OPTION, $state, false );
        return true;
    }

    private function verification_notice( $reason ) {
        $messages = [
            'missing_public_key' => 'The service public key is not loaded by this WordPress site. Add SKELSTEM_LICENSE_PUBLIC_KEY_PEM to this site\'s wp-config.php and retry.',
            'openssl_unavailable' => 'PHP OpenSSL verification is unavailable on this host. Enable the OpenSSL PHP extension before retrying.',
            'signature_mismatch' => 'The response signature does not match the configured public key. Confirm this site has the public key for the currently deployed Worker.',
            'site_url_mismatch' => 'The signed response site URL does not match this WordPress site\'s configured Site Address/Home URL.',
            'installation_mismatch' => 'The signed response is for a different installation. Keep this site identity and contact the licensing operator before retrying.',
            'issuer_mismatch' => 'The signed response issuer does not match this licensing service. Confirm the endpoint and expected issuer configured for this site.',
            'claims_expired' => 'The signed response is expired or has an invalid issue time. Run a fresh status check before retrying.',
            'claims_mismatch' => 'The signed response is missing the expected product claims.',
            'invalid_response' => 'The licensing service returned an invalid signed response.',
        ];
        $detail = $messages[ $reason ] ?? 'The licensing service response could not be verified.';
        return $detail . ' No licence status was saved. This installation ID has been retained so a retry will reuse the same site identity.';
    }

    public function activate() {
        $this->post_guard();
        $state = get_option( self::OPTION, [] );
        $endpoint = $this->endpoint( $_POST['endpoint'] ?? self::default_endpoint() );
        $key = sanitize_text_field( wp_unslash( $_POST['activation_key'] ?? '' ) );
        if ( ! $endpoint || strlen( $key ) < 24 ) $this->redirect( 'Enter a valid HTTPS endpoint and activation key.' );
        $state['installation_id'] = $this->local_id( $state );
        $state['endpoint'] = $endpoint;
        // Persist identity before the request because the remote service may claim a seat before verification.
        update_option( self::OPTION, $state, false );
        $env = ( defined( 'WP_ENVIRONMENT_TYPE' ) ? WP_ENVIRONMENT_TYPE : 'production' );
        if ( ! in_array( $env, [ 'production', 'staging', 'local', 'development' ], true ) ) $env = 'production';
        $data = $this->call( $endpoint, '/licensing/v1/activations', [ 'product_code' => 'brokerage-os', 'activation_key' => $key, 'installation_id' => $state['installation_id'], 'site_url' => home_url( '/' ), 'environment' => $env, 'plugin_version' => SKELSTEM_VERSION ] );
        if ( is_wp_error( $data ) ) $this->redirect( $data->get_error_message() );
        $state['endpoint'] = $endpoint;
        $verification = $this->save_verified( $state, $data );
        if ( true !== $verification ) $this->redirect( $this->verification_notice( $verification ) );
        $this->redirect( 'Activation verified. Licensed features are now available.' );
    }

    public function check() {
        $this->post_guard();
        $state = get_option( self::OPTION, [] );
        if ( empty( $state['activation_id'] ) || empty( $state['activation_token'] ) || empty( $state['endpoint'] ) ) $this->redirect( 'Activate this installation first.' );
        $data = $this->call( $state['endpoint'], '/licensing/v1/activations/' . rawurlencode( $state['activation_id'] ) . '/heartbeat', [ 'activation_token' => $state['activation_token'], 'plugin_version' => SKELSTEM_VERSION ] );
        if ( is_wp_error( $data ) ) $this->redirect( $data->get_error_message() );
        $data['activation_id'] = $state['activation_id'];
        $verification = $this->save_verified( $state, $data );
        if ( true !== $verification ) $this->redirect( $this->verification_notice( $verification ) . ' Existing brokerage records remain available.' );
        $state = get_option( self::OPTION, [] );
        $this->redirect( 'Status check verified. Licence status: ' . sanitize_key( $state['status'] ?? 'unknown' ) . '.' );
    }

    public function deactivate() {
        $this->post_guard();
        $state = get_option( self::OPTION, [] );
        if ( ! empty( $state['activation_id'] ) && ! empty( $state['activation_token'] ) && ! empty( $state['endpoint'] ) ) {
            $data = $this->call( $state['endpoint'], '/licensing/v1/activations/' . rawurlencode( $state['activation_id'] ) . '/deactivate', [ 'activation_token' => $state['activation_token'], 'reason' => 'site administrator requested deactivation' ] );
            if ( is_wp_error( $data ) || 'deactivated' !== ( $data['decision'] ?? '' ) ) $this->redirect( 'Remote deactivation could not be confirmed. Local credentials were kept so you can retry.' );
        }
        $state['status'] = 'local_only';
        unset( $state['activation_token'], $state['signed_status'], $state['activation_id'] );
        update_option( self::OPTION, $state, false );
        $this->redirect( 'Local credentials cleared and remote activation deactivated. Existing brokerage records remain available.' );
    }

    public function render() {
        if ( ! current_user_can( 'bos_manage_settings' ) ) return;
        $state = get_option( self::OPTION, [] );
        $notice = isset( $_GET['license_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['license_notice'] ) ) : '';
        $enforced = self::enforcement_enabled();
        $authorized = self::licensed_for_operations();
        echo '<div class="wrap"><h1>SKELSTEM Licensing</h1><p><strong>' . ( $enforced ? 'Licence enforcement is enabled.' : 'Observe-only mode is enabled.' ) . '</strong> ' . ( $enforced ? ( self::lapse_blocks_public_site() ? 'An active signed licence is required for new brokerage operations and public property catalogue/enquiry features.' : 'An active signed licence is required for team changes to leads, inspections, offers, deals and properties. If it lapses, the public website and enquiry capture keep working.' ) . ' Authorized staff can still view and export existing records. A temporary service outage is covered by the signed offline grace period.' : 'Licence status is recorded but does not restrict features.' ) . '</p>';
        if ( $notice ) {
            $notice_text = 'activation_required' === $notice ? 'Activate this site to unlock licensed Brokerage OS features.' : $notice;
            echo '<div class="notice notice-info"><p>' . esc_html( $notice_text ) . '</p></div>';
        }
        echo Updater::status_html();
        echo '<h2>What activation sends</h2><p>Product code, this site URL, a generated installation ID, environment, plugin version and the activation key you enter. No leads, contacts, properties, offers, inspections or deals are sent.</p>';
        $status_label = $authorized ? 'active' : ( $state['status'] ?? 'not connected' );
        $grace_until  = (int) ( self::signed_claims( $state['signed_status'] ?? '' )['grace_until'] ?? 0 );
        if ( ! $authorized && 'active' === ( $state['status'] ?? '' ) ) {
            // Stored as active, but the signed grace has run out: say so plainly.
            $status_label = $grace_until
                ? sprintf( 'expired (offline grace ended %s) — ' . ( self::lapse_blocks_public_site() ? 'public listings and enquiries are switched off.' : 'website and enquiries still work; team changes are paused.' ) . ' Use Check status now.', wp_date( 'Y-m-d H:i', $grace_until ) )
                : 'not verified — team changes are paused. Use Check status now.';
        }
        echo '<p>Current local status: <strong>' . esc_html( $status_label ) . '</strong>' . ( ! empty( $state['license_ref'] ) ? ' · Licence: ' . esc_html( $state['license_ref'] ) : '' ) . ( ! empty( $state['last_check'] ) ? ' · Last verified: ' . esc_html( wp_date( 'Y-m-d H:i:s', (int) $state['last_check'] ) ) : '' ) . '</p>';
        if ( $authorized && ! empty( $state['entitlements'] ) ) echo '<p>Licensed benefits: ' . ( ! empty( $state['entitlements']['updates'] ) ? 'updates included' : 'updates not included' ) . ' · ' . ( ! empty( $state['entitlements']['support'] ) ? 'support included' : 'support not included' ) . '</p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="skelstem_license_activate">';
        wp_nonce_field( 'skelstem_license_action' );
        echo '<table class="form-table"><tr><th><label for="license-endpoint">Licensing service endpoint</label></th><td><input class="regular-text" id="license-endpoint" name="endpoint" type="url" value="' . esc_attr( $state['endpoint'] ?? self::default_endpoint() ) . '" required><p class="description">Use the HTTPS endpoint supplied by SKELSTEM. A custom hostname must also be allowlisted with SKELSTEM_LICENSE_API_HOST in wp-config.php. Local development endpoints are accepted only when WP_DEBUG is enabled.</p></td></tr><tr><th><label for="license-key">Activation key</label></th><td><input class="regular-text" id="license-key" name="activation_key" type="password" autocomplete="new-password" required></td></tr></table><p><button class="button button-primary">Activate this site</button></p></form>';
        if ( ! empty( $state['activation_id'] ) ) {
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="skelstem_license_check">'; wp_nonce_field( 'skelstem_license_action' ); echo '<button class="button">Check status now</button></form>';
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:8px"><input type="hidden" name="action" value="skelstem_license_deactivate">'; wp_nonce_field( 'skelstem_license_action' ); echo '<button class="button" onclick="return confirm(\'Deactivate this site and release its seat?\')">Deactivate this site</button></form>';
        }
        echo '</div>';
    }
}

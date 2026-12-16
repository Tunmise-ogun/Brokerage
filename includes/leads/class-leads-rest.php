<?php
namespace SKELSTEM\Leads;

use SKELSTEM\Core\Permission;

class Leads_REST {

    public function register_routes() {
        register_rest_route( SKELSTEM_REST_NS, '/leads', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'list_leads' ],
                'permission_callback' => function () {
                    return Permission::can( 'bos_view_leads' );
                },
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'create_lead' ],
                'permission_callback' => '__return_true', // validated inside create_lead()
            ],
        ] );

        // Fresh form token for pages served from a page cache (WP Rocket,
        // LiteSpeed, Cloudflare, host caches). A cached page keeps its original
        // timestamp, which would otherwise fail verification after 30 minutes.
        register_rest_route( SKELSTEM_REST_NS, '/form-token', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'form_token' ],
            'permission_callback' => '__return_true',
        ] );

        register_rest_route( SKELSTEM_REST_NS, '/leads/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_lead' ],
                'permission_callback' => function ( $request ) {
                    $lead = get_post( (int) $request['id'] );
                    return $lead && $lead->post_type === 'skelstem_lead' && Permission::can( 'bos_view_leads', $lead );
                },
            ],
            [
                'methods'             => 'PATCH',
                'callback'            => [ $this, 'update_lead' ],
                'permission_callback' => function ( $request ) {
                    $lead = get_post( (int) $request['id'] );
                    return $lead && $lead->post_type === 'skelstem_lead' && Permission::can( 'bos_edit_leads', $lead );
                },
            ],
        ] );
    }

    /* ---------- Public form security ---------- */

    public static function form_secret() {
        return wp_salt( 'auth' ) . '|skelstem_form_v1';
    }

    public static function issue_form_token() {
        $ts = time();
        return [ 'sk_ts' => $ts, 'sk_sig' => hash_hmac( 'sha256', (string) $ts, self::form_secret() ) ];
    }

    public function form_token() {
        $response = rest_ensure_response( self::issue_form_token() );
        $response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
        $response->header( 'CDN-Cache-Control', 'no-store' );
        return $response;
    }

    /** Shared check for public form tokens (lead forms, WhatsApp capture, tap counter). */
    public static function verify_token( $ts, $sig ) {
        $ts  = (int) $ts;
        $sig = (string) $sig;
        if ( ! $ts || ! $sig ) return false;
        if ( abs( time() - $ts ) > 30 * MINUTE_IN_SECONDS ) return false;
        return hash_equals( hash_hmac( 'sha256', (string) $ts, self::form_secret() ), $sig );
    }

    private function verify_form_signature( $request ) {
        $ts  = (int) $request->get_param( 'sk_ts' );
        $sig = (string) $request->get_param( 'sk_sig' );
        if ( ! $ts || ! $sig ) return false;
        if ( abs( time() - $ts ) > 30 * MINUTE_IN_SECONDS ) return false;
        $expected = hash_hmac( 'sha256', (string) $ts, self::form_secret() );
        return hash_equals( $expected, $sig );
    }

    /** Claim a client-generated idempotency key so a retried form POST cannot create a second lead. */
    private function claim_submission( $request ) {
        $submission_id = strtolower( trim( (string) $request->get_param( 'submission_id' ) ) );
        if ( $submission_id === '' ) return [ 'lock_key' => '', 'result_key' => '' ]; // Legacy API clients remain supported.
        if ( ! preg_match( '/\A[a-f0-9]{32}\z/', $submission_id ) ) {
            return new \WP_Error( 'skelstem_invalid_submission_id', 'Refresh the page and try sending your enquiry again.', [ 'status' => 400 ] );
        }

        $hash       = hash( 'sha256', $submission_id );
        $lock_key   = 'skelstem_submission_lock_' . $hash;
        $result_key = 'skelstem_submission_result_' . $hash;
        if ( get_transient( $result_key ) ) return [ 'duplicate' => true ];

        if ( add_option( $lock_key, time(), '', false ) ) {
            return [ 'lock_key' => $lock_key, 'result_key' => $result_key ];
        }

        // A completed request may have finished between the first transient check and the lock check.
        if ( get_transient( $result_key ) ) return [ 'duplicate' => true ];

        // Let another attempt recover a lock left behind by a crashed PHP request.
        $locked_at = (int) get_option( $lock_key, 0 );
        if ( $locked_at && time() - $locked_at > 2 * MINUTE_IN_SECONDS ) {
            delete_option( $lock_key );
            if ( add_option( $lock_key, time(), '', false ) ) {
                return [ 'lock_key' => $lock_key, 'result_key' => $result_key ];
            }
            if ( get_transient( $result_key ) ) return [ 'duplicate' => true ];
        }

        return new \WP_Error( 'skelstem_submission_in_progress', 'This enquiry is already being processed. Please wait a moment and try again.', [ 'status' => 409 ] );
    }

    private function finish_submission( $claim ) {
        if ( empty( $claim['lock_key'] ) ) return;
        set_transient( $claim['result_key'], 1, DAY_IN_SECONDS );
        delete_option( $claim['lock_key'] );
    }

    private function release_submission( $claim ) {
        if ( ! empty( $claim['lock_key'] ) ) delete_option( $claim['lock_key'] );
    }

    /* ---------- Handlers ---------- */

    public function list_leads( $request ) {
        $paged  = max( 1, (int) $request->get_param( 'page' ) );
        $search = sanitize_text_field( (string) $request->get_param( 'search' ) );

        $args = [
            'post_type'      => 'skelstem_lead',
            'post_status'    => 'publish',
            'posts_per_page' => 20,
            'paged'          => $paged,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ];
        if ( ! current_user_can( 'bos_assign_leads' ) ) {
            $args['meta_query'] = [ [ 'key' => 'skelstem_lead_owner', 'value' => get_current_user_id(), 'compare' => '=' ] ];
        }
        if ( $search !== '' ) $args['s'] = $search;

        $query = new \WP_Query( $args );
        $items = [];
        foreach ( $query->posts as $lead ) {
            $items[] = $this->format_lead( $lead );
        }
        return rest_ensure_response( [
            'items'       => $items,
            'total'       => (int) $query->found_posts,
            'total_pages' => (int) $query->max_num_pages,
        ] );
    }

    public function get_lead( $request ) {
        return rest_ensure_response( $this->format_lead( get_post( (int) $request['id'] ) ) );
    }

    public function create_lead( $request ) {
        // Honeypot: pretend success, create nothing.
        if ( (string) $request->get_param( 'website' ) !== '' ) {
            return rest_ensure_response( [ 'ok' => true ] );
        }

        if ( ! $this->verify_form_signature( $request ) ) {
            return new \WP_Error( 'skelstem_invalid_token', 'Security check failed. Please refresh the page and try again.', [ 'status' => 403 ] );
        }

        $claim = $this->claim_submission( $request );
        if ( is_wp_error( $claim ) ) return $claim;
        if ( ! empty( $claim['duplicate'] ) ) return rest_ensure_response( [ 'ok' => true ] );

        // Keep IP attribution tied to the direct peer by default. Sites behind a
        // trusted reverse proxy may use the filter, but must not trust arbitrary
        // X-Forwarded-For values supplied by visitors.
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        $ip = apply_filters( 'skelstem_lead_rate_limit_ip', $ip, $_SERVER );
        $ip = is_string( $ip ) && filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
        $key = 'skelstem_rl_' . hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
        $count = (int) get_transient( $key );
        $limit = max( 1, absint( apply_filters( 'skelstem_lead_rate_limit_count', 5 ) ) );
        $window = max( MINUTE_IN_SECONDS, absint( apply_filters( 'skelstem_lead_rate_limit_window', 10 * MINUTE_IN_SECONDS ) ) );
        if ( $count >= $limit ) {
            $this->release_submission( $claim );
            return new \WP_Error( 'skelstem_rate_limited', 'Too many submissions. Please try again later.', [ 'status' => 429 ] );
        }
        set_transient( $key, $count + 1, $window );

        $data = $request->get_json_params();
        if ( empty( $data ) ) $data = $request->get_body_params();
        $data = array_intersect_key( (array) $data, array_flip( [
            'name', 'phone', 'email', 'message', 'property_id', 'skelstem_lead_property_id',
            'referral_agent', 'referral_brokerage',
        ] ) );
        // This endpoint is public. Never accept a caller-supplied owner or
        // source; routing and attribution must be controlled by the server.
        $data['source'] = 'website';
        if ( 'whatsapp' === $request->get_param( 'channel' ) ) {
            // Quick-details step before WhatsApp opens: phone is what lets the
            // agent match the chat to this lead, so it is required here.
            if ( trim( (string) ( $data['phone'] ?? '' ) ) === '' ) {
                $this->release_submission( $claim );
                return new \WP_Error( 'skelstem_phone_required', 'Enter your phone number to continue.', [ 'status' => 400 ] );
            }
            $data['source']         = \SKELSTEM\Leads\WhatsApp_Capture::SOURCE;
            $data['route_to_sales'] = true;
            $data['message']        = 'Started a WhatsApp chat from the website.';
        }

        $result = Leads_Service::create( $data );
        if ( is_wp_error( $result ) ) {
            $this->release_submission( $claim );
            return $result;
        }

        $this->finish_submission( $claim );

        return rest_ensure_response( [ 'ok' => true, 'id' => (int) $result ] );
    }

        public function update_lead( $request ) {
        $lead_id = (int) $request['id'];
        $body    = $request->get_json_params();
        if ( empty( $body ) ) $body = $request->get_body_params();
        $body = (array) $body;

        $version    = isset( $body['_version'] ) ? (int) $body['_version'] : 0;
        $base       = ( isset( $body['_base'] ) && is_array( $body['_base'] ) ) ? $body['_base'] : [];
        $resolution = isset( $body['_resolution'] ) ? sanitize_key( $body['_resolution'] ) : '';
        unset( $body['_version'], $body['_base'], $body['_resolution'] );

        $allowed  = Leads_Service::autosave_fields();
        $data     = [];
        $rejected = [];
        foreach ( $body as $k => $v ) {
            $short = str_replace( 'skelstem_lead_', '', (string) $k );
            if ( in_array( $short, $allowed, true ) ) {
                $data[ $short ] = is_scalar( $v ) ? (string) $v : '';
            } else {
                $rejected[] = $short;
            }
        }
        if ( $rejected ) {
            return new \WP_Error( 'skelstem_field_not_allowed', 'These fields cannot be changed via auto-save: ' . implode( ', ', $rejected ), [ 'status' => 400 ] );
        }
        if ( ! $data ) {
            return new \WP_Error( 'skelstem_no_changes', 'Nothing to save.', [ 'status' => 400 ] );
        }

        $base_clean = [];
        foreach ( $base as $k => $v ) {
            if ( in_array( $k, $allowed, true ) ) $base_clean[ $k ] = is_scalar( $v ) ? (string) $v : '';
        }

        $result = Leads_Service::update( $lead_id, $data, $version, $base_clean, $resolution );
        if ( is_wp_error( $result ) ) return $result;

        return rest_ensure_response( [ 'ok' => true, 'version' => $result['version'], 'values' => $result['values'] ] );
    }

    private function format_lead( $lead ) {
        $meta = Leads_Meta::get_all( $lead->ID );
        return [
            'id'         => $lead->ID,
            'name'       => $lead->post_title,
            'created_at' => $lead->post_date,
            'status'     => $meta['status'] ?: 'new',
            'version'    => max( 1, (int) $meta['version'] ),
            'phone'      => $meta['phone'],
            'email'      => $meta['email'],
            'source'     => $meta['source'],
            'owner'      => (int) $meta['owner'],
            'data'       => $meta,
        ];
    }
}

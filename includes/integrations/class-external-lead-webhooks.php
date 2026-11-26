<?php
namespace SKELSTEM\Integrations;

use SKELSTEM\Leads\Leads_Service;

/** Authenticated, source-scoped intake for external lead providers and automation tools. */
class External_Lead_Webhooks {
    const OPTION = 'bos_external_lead_integrations';
    const MAX_BODY_BYTES = 32768;
    const SOURCES = [
        'meta_lead_ads'  => 'Meta Lead Ads',
        'whatsapp'       => 'WhatsApp provider',
        'property_portal'=> 'Property portal',
        'external'       => 'Other external source',
    ];

    public function register_routes() {
        $this->register_route();
    }

    public function register_route() {
        register_rest_route( SKELSTEM_REST_NS, '/integrations/leads/(?P<source>[a-z0-9_-]+)', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'receive' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public function receive( $request ) {
        $source = sanitize_key( (string) $request['source'] );
        if ( ! isset( self::SOURCES[ $source ] ) ) {
            return new \WP_Error( 'bos_integration_source_invalid', 'Unknown lead source.', [ 'status' => 404 ] );
        }

        if ( 'production' === wp_get_environment_type() && ! is_ssl() ) {
            return new \WP_Error( 'bos_integration_https_required', 'This integration endpoint requires HTTPS.', [ 'status' => 400 ] );
        }
        if ( ! $this->allow_request( $source ) ) {
            return new \WP_Error( 'bos_integration_rate_limited', 'Too many integration requests. Retry later.', [ 'status' => 429 ] );
        }

        $settings = get_option( self::OPTION, [] );
        $entry = is_array( $settings ) && isset( $settings[ $source ] ) && is_array( $settings[ $source ] ) ? $settings[ $source ] : [];
        $provided_key = trim( (string) $request->get_header( 'x-bos-integration-key' ) );
        if ( empty( $entry['enabled'] ) || empty( $entry['key_hash'] ) || '' === $provided_key || ! wp_check_password( $provided_key, $entry['key_hash'] ) ) {
            return new \WP_Error( 'bos_integration_unauthorized', 'Integration authentication failed.', [ 'status' => 401 ] );
        }

        $raw_body = (string) $request->get_body();
        if ( strlen( $raw_body ) > self::MAX_BODY_BYTES ) {
            return new \WP_Error( 'bos_integration_payload_too_large', 'Payload is too large.', [ 'status' => 413 ] );
        }
        $content_type = strtolower( (string) $request->get_header( 'content-type' ) );
        if ( false === strpos( $content_type, 'application/json' ) ) {
            return new \WP_Error( 'bos_integration_json_required', 'Send the lead as application/json.', [ 'status' => 415 ] );
        }

        $body = $request->get_json_params();
        if ( ! is_array( $body ) ) {
            return new \WP_Error( 'bos_integration_invalid_json', 'The JSON payload could not be read.', [ 'status' => 400 ] );
        }

        $event_id = isset( $body['event_id'] ) && is_scalar( $body['event_id'] ) ? trim( (string) $body['event_id'] ) : '';
        if ( '' === $event_id || strlen( $event_id ) > 190 || ! preg_match( '/\A[A-Za-z0-9:_\-.]+\z/', $event_id ) ) {
            return new \WP_Error( 'bos_integration_event_id_required', 'Provide a unique event_id so delivery retries cannot create duplicate leads.', [ 'status' => 400 ] );
        }

        $name  = isset( $body['name'] ) && is_scalar( $body['name'] ) ? sanitize_text_field( (string) $body['name'] ) : '';
        $phone = isset( $body['phone'] ) && is_scalar( $body['phone'] ) ? sanitize_text_field( (string) $body['phone'] ) : '';
        $email = isset( $body['email'] ) && is_scalar( $body['email'] ) ? sanitize_email( (string) $body['email'] ) : '';
        $message = isset( $body['message'] ) && is_scalar( $body['message'] ) ? sanitize_textarea_field( (string) $body['message'] ) : '';

        if ( '' === $name || strlen( $name ) > 190 ) {
            return new \WP_Error( 'bos_integration_name_required', 'A valid lead name is required.', [ 'status' => 400 ] );
        }
        if ( '' === $phone && '' === $email ) {
            return new \WP_Error( 'bos_integration_contact_required', 'Provide a phone number or email address.', [ 'status' => 400 ] );
        }
        if ( '' !== $phone && strlen( $phone ) > 40 ) {
            return new \WP_Error( 'bos_integration_phone_invalid', 'Phone number is too long.', [ 'status' => 400 ] );
        }
        if ( '' !== $email && ! is_email( $email ) ) {
            return new \WP_Error( 'bos_integration_email_invalid', 'Provide a valid email address.', [ 'status' => 400 ] );
        }
        if ( strlen( $message ) > 5000 ) {
            return new \WP_Error( 'bos_integration_message_too_long', 'Message is too long.', [ 'status' => 400 ] );
        }

        $claim = $this->claim_event( $source, $event_id );
        if ( is_wp_error( $claim ) ) return $claim;
        if ( ! empty( $claim['duplicate'] ) ) return rest_ensure_response( [ 'ok' => true, 'duplicate' => true ] );

        $data = [
            'name'    => $name,
            'phone'   => $phone,
            'email'   => $email,
            'message' => $message,
            'source'  => self::SOURCES[ $source ],
            // Use the agency's existing website lead rotation when configured;
            // the external caller never controls the owner or routing decision.
            'route_to_sales' => true,
        ];
        if ( array_key_exists( 'property_id', $body ) && null !== $body['property_id'] && '' !== $body['property_id'] ) {
            if ( ! is_scalar( $body['property_id'] ) || ! ctype_digit( (string) $body['property_id'] ) || 0 === absint( $body['property_id'] ) ) {
                $this->release_event( $claim );
                return new \WP_Error( 'bos_integration_property_invalid', 'Provide a valid property_id or omit it.', [ 'status' => 400 ] );
            }
            $data['property_id'] = absint( $body['property_id'] );
        }

        $lead_id = Leads_Service::create( $data );
        if ( is_wp_error( $lead_id ) ) {
            $this->release_event( $claim );
            return $lead_id;
        }

        foreach ( [ 'campaign_name', 'campaign_id', 'ad_id', 'form_id' ] as $field ) {
            if ( isset( $body[ $field ] ) && is_scalar( $body[ $field ] ) ) {
                $value = sanitize_text_field( (string) $body[ $field ] );
                if ( strlen( $value ) > 190 ) $value = substr( $value, 0, 190 );
                if ( '' !== $value ) update_post_meta( $lead_id, 'skelstem_lead_' . $field, $value );
            }
        }

        $this->finish_event( $claim );
        return rest_ensure_response( [ 'ok' => true, 'duplicate' => false ] );
    }

    private function allow_request( $source ) {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
        if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) $ip = 'unknown';
        $key = 'bos_intake_rl_' . hash_hmac( 'sha256', $source . '|' . $ip, wp_salt( 'auth' ) );
        $count = (int) get_transient( $key );
        if ( $count >= 600 ) return false;
        set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
        return true;
    }

    private function claim_event( $source, $event_id ) {
        $hash = hash( 'sha256', $source . '|' . $event_id );
        $result_key = 'bos_intake_result_' . $hash;
        $lock_key = 'bos_intake_lock_' . $hash;
        if ( get_transient( $result_key ) ) return [ 'duplicate' => true ];
        if ( add_option( $lock_key, time(), '', false ) ) return [ 'lock_key' => $lock_key, 'result_key' => $result_key ];
        if ( get_transient( $result_key ) ) return [ 'duplicate' => true ];

        $locked_at = (int) get_option( $lock_key, 0 );
        if ( $locked_at && time() - $locked_at > 2 * MINUTE_IN_SECONDS ) {
            delete_option( $lock_key );
            if ( add_option( $lock_key, time(), '', false ) ) return [ 'lock_key' => $lock_key, 'result_key' => $result_key ];
            if ( get_transient( $result_key ) ) return [ 'duplicate' => true ];
        }
        return new \WP_Error( 'bos_integration_event_in_progress', 'This event is already being processed. Retry shortly.', [ 'status' => 409 ] );
    }

    private function finish_event( $claim ) {
        set_transient( $claim['result_key'], 1, 30 * DAY_IN_SECONDS );
        delete_option( $claim['lock_key'] );
    }

    private function release_event( $claim ) {
        if ( ! empty( $claim['lock_key'] ) ) delete_option( $claim['lock_key'] );
    }
}

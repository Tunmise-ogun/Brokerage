<?php
namespace SKELSTEM\Leads;

class Leads_Meta {
    public static function fields() {
        return [
            'skelstem_lead_phone'            => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_email'            => [ 'sanitize' => 'sanitize_email' ],
            'skelstem_lead_message'          => [ 'sanitize' => 'sanitize_textarea_field' ],
            'skelstem_lead_source'           => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_campaign_name'    => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_campaign_id'      => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_ad_id'            => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_form_id'          => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_referral_agent'   => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_referral_brokerage' => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_requirements'     => [ 'sanitize' => 'sanitize_textarea_field' ],
            'skelstem_lead_owner'            => [ 'sanitize' => 'absint' ],
            'skelstem_lead_introducer'       => [ 'sanitize' => 'absint' ],
            'skelstem_lead_property_id'      => [ 'sanitize' => 'absint' ],
            'skelstem_lead_status'           => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_lost_reason'      => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_budget_min'       => [ 'sanitize' => [ self::class, 'money' ] ],
            'skelstem_lead_budget_max'       => [ 'sanitize' => [ self::class, 'money' ] ],
            'skelstem_lead_area'             => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_property_type'    => [ 'sanitize' => 'sanitize_key' ],
            'skelstem_lead_timeline'         => [ 'sanitize' => 'sanitize_key' ],
            'skelstem_lead_readiness'        => [ 'sanitize' => 'sanitize_key' ],
            'skelstem_lead_next_action'      => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_next_follow_up'   => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_first_contact_at' => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_first_contact_by' => [ 'sanitize' => 'absint' ],
            'skelstem_lead_last_activity_at' => [ 'sanitize' => 'sanitize_text_field' ],
            'skelstem_lead_notes'            => [ 'sanitize' => 'sanitize_textarea_field' ],
            'skelstem_lead_version'          => [ 'sanitize' => 'absint' ],
            'skelstem_lead_company_id'       => [ 'sanitize' => 'absint' ],
        ];
    }

    /** Digits only (₦ amounts stored as plain numbers). */
    public static function money( $v ) {
        return preg_replace( '/[^\d]/', '', (string) $v );
    }

    public static function update( $lead_id, $data ) {
        $fields = self::fields();
        foreach ( $data as $key => $value ) {
            if ( ! isset( $fields[ $key ] ) ) continue;
            update_post_meta( $lead_id, $key, call_user_func( $fields[ $key ]['sanitize'], $value ) );
        }
    }

    public static function get_all( $lead_id ) {
        $out = [];
        foreach ( array_keys( self::fields() ) as $key ) {
            $out[ str_replace( 'skelstem_lead_', '', $key ) ] = get_post_meta( $lead_id, $key, true );
        }
        return $out;
    }
}

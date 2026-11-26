<?php
namespace SKELSTEM\Core;

class Activator {
    public static function activate() {
        Capabilities::register_caps();
        Capabilities::seed_roles();

        // Register the public property archive before refreshing its rewrite rules.
        \SKELSTEM\Leads\Property_Catalog::register_post_type();
        update_option( 'bos_property_rewrite_v1', 1, false );

        // Register CPTs so rewrite rules flush correctly.
        // Default settings.
        add_option( 'skelstem_settings', [
            'digest_send_time'   => '07:00',
            'property_default_currency' => 'NGN',
            'property_default_country' => 'Nigeria',
            'sla_first_response' => 60,
            'business_hours'     => [
                'start' => '09:00',
                'end'   => '18:00',
                'days'  => [ 1, 2, 3, 4, 5 ],
            ],
        ] );

        flush_rewrite_rules();
    }
}

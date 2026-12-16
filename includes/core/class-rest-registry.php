<?php
namespace SKELSTEM\Core;

class Rest_Registry {
    public function register_routes() {
        add_action( 'rest_api_init', function () {
            $modules = [
                \SKELSTEM\Leads\Leads_REST::class,
                \SKELSTEM\Leads\Properties_REST::class,
                \SKELSTEM\Integrations\External_Lead_Webhooks::class,
                \SKELSTEM\Leads\WhatsApp_Capture::class,
            ];
            foreach ( $modules as $module ) {
                if ( method_exists( $module, 'register_routes' ) ) {
                    ( new $module() )->register_routes();
                }
            }
        } );
    }
}

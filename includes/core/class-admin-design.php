<?php
namespace SKELSTEM\Core;

/** Loads the shared SKELSTEM admin design system only on product screens. */
class Admin_Design {
    public function register() {
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
    }

    public function enqueue() {
        $screen = get_current_screen();
        if ( ! $screen ) return;

        $is_product_post_type = in_array( $screen->post_type, [ 'skelstem_lead', 'skelstem_property' ], true );
        $page_slug = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        $is_product_page = strpos( $screen->id, 'skelstem' ) !== false || strpos( $screen->id, 'bos-inspections' ) !== false || strpos( $screen->id, 'bos-follow-ups' ) !== false || strpos( $screen->id, 'bos-offers-deals' ) !== false || strpos( $screen->id, 'bos-sales-performance' ) !== false || strpos( $screen->id, 'bos-integrations' ) !== false || in_array( $page_slug, [ 'bos-sales-performance', 'bos-integrations' ], true );
        if ( ! $is_product_post_type && ! $is_product_page ) return;

        wp_enqueue_style( 'bos-admin-design', SKELSTEM_PLUGIN_URL . 'assets/css/admin-workspace.css', [], SKELSTEM_VERSION );
    }
}

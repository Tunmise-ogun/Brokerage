<?php
namespace SKELSTEM\Leads;

class Leads_CPT {
    public function register() {
        register_post_type( 'skelstem_lead', [
            'labels' => [
                'name'          => __( 'Leads', 'skelstem' ),
                'singular_name' => __( 'Lead', 'skelstem' ),
                'menu_name'     => __( 'Leads', 'skelstem' ),
                'add_new'       => __( 'Add lead', 'skelstem' ),
                'add_new_item'  => __( 'Add lead', 'skelstem' ),
                'edit_item'     => __( 'Edit lead', 'skelstem' ),
                'new_item'      => __( 'New lead', 'skelstem' ),
                'view_item'     => __( 'View lead', 'skelstem' ),
                'search_items'  => __( 'Search leads', 'skelstem' ),
                'not_found'     => __( 'No leads found', 'skelstem' ),
                'not_found_in_trash' => __( 'No leads in Trash', 'skelstem' ),
                'all_items'     => __( 'All leads', 'skelstem' ),
                'items_list'    => __( 'Leads list', 'skelstem' ),
            ],

            'public'              => false,
            'show_ui'             => true,
            'show_in_rest'        => false,
            'exclude_from_search' => true,
            'has_archive'         => false,
            'rewrite'             => false,
            'supports'            => [ 'title' ],

            // We add the Leads submenu ourselves under Dashboard.
            'show_in_menu'        => false,

            'capability_type' => [ 'skelstem_lead', 'skelstem_leads' ],
            'map_meta_cap'    => true,
            'capabilities'    => [
                // META caps: unique names only. WP resolves these to the
                // primitive caps below depending on post ownership/status.
                'edit_post'              => 'edit_skelstem_lead',
                'read_post'              => 'read_skelstem_lead',
                'delete_post'            => 'delete_skelstem_lead',

                // PRIMITIVE caps: these are what roles actually hold.
                'edit_posts'             => 'bos_view_leads',   // list screen access
                'read_private_posts'     => 'bos_view_leads',
                'edit_others_posts'      => 'bos_edit_leads',
                'edit_private_posts'     => 'bos_edit_leads',
                'edit_published_posts'   => 'bos_edit_leads',
                'publish_posts'          => 'bos_create_leads',
                'create_posts'           => 'bos_create_leads',
                'delete_posts'           => 'bos_assign_leads',
                'delete_private_posts'   => 'bos_assign_leads',
                'delete_published_posts' => 'bos_assign_leads',
                'delete_others_posts'    => 'bos_assign_leads',
                'read'                   => 'read',
            ],
        ] );
    }
}
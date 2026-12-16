<?php
namespace SKELSTEM\Core;

class Capabilities {
    public static function all() {
        return array_merge( [
            'bos_view_dashboard',
            'bos_view_reports',
            'bos_view_leads',
            'bos_create_leads',
            'bos_edit_leads',
            'bos_assign_leads',
            'bos_move_lead_won',
            'bos_move_lead_lost',
            'bos_manage_properties',
            'bos_approve_properties',
            'bos_manage_inspections',
            'bos_view_inspections',
            'bos_view_all_inspections',
            'bos_delete_inspections',
            'bos_manage_teams',
            'bos_manage_settings',
            'bos_export_data',
            'bos_view_deals',
            'bos_manage_deals',
            'bos_decide_offers',
            'bos_close_deals',
            'bos_assign_deal_owners',
            'bos_override_deal_conflicts',
            'bos_archive_offers',
            'bos_delete_offers',
            'bos_view_offer_audit',
        ], self::property_caps() );
    }

    /** Capabilities for editing the first-party property post type. */
    public static function property_caps() {
        return [
            'edit_bos_property', 'delete_bos_property',
            'edit_bos_properties', 'edit_others_bos_properties', 'publish_bos_properties', 'read_private_bos_properties',
            'delete_bos_properties', 'delete_private_bos_properties', 'delete_published_bos_properties', 'delete_others_bos_properties',
            'edit_private_bos_properties', 'edit_published_bos_properties', 'create_bos_properties',
        ];
    }

        /**
     * Guarantee that anyone who can manage options (admins) has every BOS capability,
     * regardless of what is stored in the roles table.
     */
    public static function register_filters() {
        add_filter( 'user_has_cap', [ self::class, 'grant_admin_caps' ], 10, 4 );
    }

    public static function grant_admin_caps( $allcaps, $caps, $args, $user ) {
        if ( ! empty( $allcaps['manage_options'] ) ) {
            foreach ( self::all() as $cap ) {
                $allcaps[ $cap ] = true;
            }
        }
        return $allcaps;
    }



    public static function register_caps() {
        $all = self::all();
        if ( ! wp_roles() ) return;
        $roles = wp_roles()->roles;
        foreach ( $roles as $role_key => $role_def ) {
            $role = get_role( $role_key );
            if ( ! $role ) continue;
            if ( $role_key === 'administrator' ) {
                foreach ( $all as $cap ) $role->add_cap( $cap );
            }
        }
    }

    /**
     * Reconcile roles only when their definition changes (new plugin version or
     * edited role map). Previously this ran on every request, which rewrote the
     * roles option on front-end page views. A hash keeps it update-safe: a ZIP
     * upgrade that does not fire the activation hook still reconciles once.
     */
    public static function maybe_upgrade() {
        $signature = md5( wp_json_encode( [ self::role_definitions(), self::all() ] ) );
        if ( get_option( 'skelstem_caps_signature' ) === $signature ) return;
        self::register_caps();
        self::seed_roles();
        update_option( 'skelstem_caps_signature', $signature, true );
    }

    public static function seed_roles() {
        foreach ( self::role_definitions() as $slug => $caps ) {
            self::reconcile_role( $slug, $caps );
        }
    }

    /** Default Brokerage OS role map. */
    public static function role_definitions() {
        $property_caps = self::property_caps();
        return [
            'skelstem_manager'   => array_merge( [
                'bos_view_dashboard',
                'bos_view_reports',
                'bos_export_data',
                'bos_view_leads',
                'bos_edit_leads',
                'bos_assign_leads',
                'bos_move_lead_won',
                'bos_move_lead_lost',
                'bos_manage_properties',
                'bos_approve_properties',
                'bos_manage_inspections',
                'bos_view_inspections',
                'bos_view_all_inspections',
                'bos_delete_inspections',
                'bos_view_deals',
                'bos_manage_deals',
                'bos_decide_offers',
                'bos_close_deals',
                'bos_assign_deal_owners',
                'bos_override_deal_conflicts',
                'bos_archive_offers',
            ], $property_caps ),
            'skelstem_marketing' => array_merge( [
                'bos_view_dashboard',
                'bos_view_reports',
                'bos_export_data',
                'bos_create_leads',
                'bos_manage_properties',
            ], $property_caps ),
            'skelstem_sales'     => [
                'bos_view_dashboard',
                'bos_view_reports',
                'bos_view_leads',
                'bos_edit_leads',
                'bos_view_inspections',
                'bos_manage_inspections',
                'bos_view_deals',
                'bos_manage_deals',
            ],
            'skelstem_inspector' => [
                'bos_view_dashboard',
                'bos_view_inspections',
                'bos_manage_inspections',
                'bos_delete_inspections',
            ],
        ];
    }

    private static function reconcile_role( $slug, $caps ) {
            $caps_with_read = array_values( array_unique( array_merge( [ 'read' ], $caps ) ) );
            if ( in_array( $slug, [ 'skelstem_manager', 'skelstem_marketing' ], true ) ) $caps_with_read[] = 'upload_files';
            if ( null === get_role( $slug ) ) {
                add_role( $slug, ucwords( str_replace( '_', ' ', $slug ) ), array_fill_keys( $caps_with_read, true ) );
            }

            // These are plugin-managed roles. Reconcile only SKELSTEM capabilities,
            // preserving WordPress and non-SKELSTEM capabilities. This removes
            // stale privileged caps after role changes (for example, an old export
            // or offer-delete permission) from existing user accounts.
            $role = get_role( $slug );
            if ( ! $role ) return;
            $expected = array_fill_keys( $caps_with_read, true );
            foreach ( self::all() as $known_cap ) {
                if ( empty( $expected[ $known_cap ] ) && ! empty( $role->capabilities[ $known_cap ] ) ) {
                    $role->remove_cap( $known_cap );
                }
            }
            foreach ( $caps_with_read as $cap ) {
                $role->add_cap( $cap );
            }
    }
}

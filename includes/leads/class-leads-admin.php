<?php
namespace SKELSTEM\Leads;

class Leads_Admin {
    public function register() {
        add_filter( 'manage_skelstem_lead_posts_columns', [ $this, 'columns' ] );
        add_action( 'manage_skelstem_lead_posts_custom_column', [ $this, 'column_value' ], 10, 2 );
        add_action( 'restrict_manage_posts', [ $this, 'render_list_filters' ] );
        add_filter( 'enter_title_here', [ $this, 'title_placeholder' ] );
        add_filter( 'post_row_actions', [ $this, 'row_actions' ], 10, 2 );
        add_action( 'pre_get_posts', [ $this, 'scope_admin_query' ] );
add_filter( 'get_edit_post_link', [ $this, 'edit_link_override' ], 10, 3 );
add_action( 'admin_init', [ $this, 'redirect_lead_editor_for_non_admins' ] );
    }

    public function scope_admin_query( $query ) {
        if ( ! is_admin() || ! $query->is_main_query() || $query->get( 'post_type' ) !== 'skelstem_lead'
            || ! current_user_can( 'bos_view_leads' ) ) return;
        $meta = (array) $query->get( 'meta_query' );
        if ( ! current_user_can( 'bos_assign_leads' ) ) {
            $meta[] = [ 'key' => 'skelstem_lead_owner', 'value' => get_current_user_id(), 'compare' => '=' ];
        }

        $stage = isset( $_GET['bos_lead_stage'] ) ? sanitize_key( wp_unslash( $_GET['bos_lead_stage'] ) ) : '';
        $stages = \SKELSTEM\Leads\Leads_Service::stages();
        if ( $stage && isset( $stages[ $stage ] ) ) {
            $meta[] = [ 'key' => 'skelstem_lead_status', 'value' => $stage, 'compare' => '=' ];
        }

        if ( current_user_can( 'bos_assign_leads' ) && isset( $_GET['bos_lead_owner'] ) && $_GET['bos_lead_owner'] !== '' ) {
            $owner = sanitize_text_field( wp_unslash( $_GET['bos_lead_owner'] ) );
            if ( $owner === 'unassigned' ) {
                $meta[] = [ 'relation' => 'OR',
                    [ 'key' => 'skelstem_lead_owner', 'compare' => 'NOT EXISTS' ],
                    [ 'key' => 'skelstem_lead_owner', 'value' => '0', 'compare' => '=' ],
                ];
            } elseif ( ctype_digit( $owner ) && (int) $owner > 0 ) {
                $meta[] = [ 'key' => 'skelstem_lead_owner', 'value' => (int) $owner, 'compare' => '=' ];
            }
        }

        if ( count( $meta ) ) $query->set( 'meta_query', $meta );
    }

    public function render_list_filters( $post_type, $which = 'top' ) {
        if ( $post_type !== 'skelstem_lead' || $which !== 'top' || ! current_user_can( 'bos_view_leads' ) ) return;
        $selected_stage = isset( $_GET['bos_lead_stage'] ) ? sanitize_key( wp_unslash( $_GET['bos_lead_stage'] ) ) : '';
        echo '<label class="screen-reader-text" for="bos-lead-stage">' . esc_html__( 'Filter leads by stage', 'skelstem' ) . '</label>';
        echo '<select id="bos-lead-stage" name="bos_lead_stage"><option value="">' . esc_html__( 'All stages', 'skelstem' ) . '</option>';
        foreach ( Leads_Service::stages() as $key => $label ) {
            printf( '<option value="%s" %s>%s</option>', esc_attr( $key ), selected( $selected_stage, $key, false ), esc_html( $label ) );
        }
        echo '</select>';

        if ( current_user_can( 'bos_assign_leads' ) ) {
            $selected_owner = isset( $_GET['bos_lead_owner'] ) ? sanitize_text_field( wp_unslash( $_GET['bos_lead_owner'] ) ) : '';
            echo '<label class="screen-reader-text" for="bos-lead-owner">' . esc_html__( 'Filter leads by owner', 'skelstem' ) . '</label>';
            echo '<select id="bos-lead-owner" name="bos_lead_owner"><option value="">' . esc_html__( 'All owners', 'skelstem' ) . '</option>';
            echo '<option value="unassigned" ' . selected( $selected_owner, 'unassigned', false ) . '>' . esc_html__( 'Unassigned', 'skelstem' ) . '</option>';
            foreach ( get_users( [ 'role__in' => [ 'administrator', 'skelstem_manager', 'skelstem_sales', 'skelstem_marketing' ] ] ) as $user ) {
                printf( '<option value="%d" %s>%s</option>', (int) $user->ID, selected( $selected_owner, (string) $user->ID, false ), esc_html( $user->display_name ) );
            }
            echo '</select>';
        }
    }

    public function columns( $cols ) {
        $new = [];
        $new['cb']      = $cols['cb'];
        $new['title']   = __( 'Name', 'skelstem' );
        $new['phone']   = __( 'Phone', 'skelstem' );
        $new['status']  = __( 'Status', 'skelstem' );
        $new['source']  = __( 'Source', 'skelstem' );
        $new['owner']   = __( 'Owner', 'skelstem' );
        $new['date']    = $cols['date'];
        return $new;
    }

    public function column_value( $col, $post_id ) {
        switch ( $col ) {
            case 'phone':
                echo esc_html( get_post_meta( $post_id, 'skelstem_lead_phone', true ) );
                break;
            case 'status':
                $s = get_post_meta( $post_id, 'skelstem_lead_status', true );
                echo '<span class="skelstem-pill skelstem-pill--' . esc_attr( $s ) . '">' . esc_html( Leads_Service::stages()[ $s ?: 'new' ] ?? ucfirst( str_replace( '_', ' ', (string) $s ) ) ) . '</span>';
                break;
            case 'source':
                echo esc_html( Leads_Service::source_label( get_post_meta( $post_id, 'skelstem_lead_source', true ) ) );
                break;
            case 'owner':
                $owner = (int) get_post_meta( $post_id, 'skelstem_lead_owner', true );
                echo $owner ? esc_html( get_the_author_meta( 'display_name', $owner ) ) : '—';
                break;
        }
    }

    public function title_placeholder( $title ) {
        $screen = get_current_screen();
        if ( $screen && $screen->post_type === 'skelstem_lead' ) {
            return __( 'Lead name', 'skelstem' );
        }
        return $title;
    }

    public function row_actions( $actions, $post ) {
    if ( $post->post_type !== 'skelstem_lead' ) return $actions;

    $view_url = \SKELSTEM\Leads\Lead_View_Page::url( $post->ID );
    $actions['skelstem_view'] = '<a href="' . esc_url( $view_url ) . '">View</a>';

    // Hide Edit/Trash for non-admins (backend enforcement also added below)
    if ( ! current_user_can( 'manage_options' ) ) {
        unset( $actions['edit'] );
        unset( $actions['inline hide-if-no-js'] );
        unset( $actions['trash'] );
    }

    return $actions;
}

public function edit_link_override( $link, $post_id, $context ) {
    $post = get_post( $post_id );
    if ( ! $post || $post->post_type !== 'skelstem_lead' ) return $link;

    // Non-admins clicking the lead title should land on View Lead
    if ( ! current_user_can( 'manage_options' ) ) {
        return \SKELSTEM\Leads\Lead_View_Page::url( $post_id );
    }

    return $link;
}

public function redirect_lead_editor_for_non_admins() {
    if ( current_user_can( 'manage_options' ) ) return;

    global $pagenow;

    // Block access to the WP editor for leads for non-admins
    if ( $pagenow === 'post.php' && isset( $_GET['post'] ) ) {
        $post_id = absint( $_GET['post'] );
        if ( get_post_type( $post_id ) === 'skelstem_lead' ) {
            wp_safe_redirect( \SKELSTEM\Leads\Lead_View_Page::url( $post_id ) );
            exit;
        }
    }

    // Block "Add New Lead" screen for non-admins
    if ( $pagenow === 'post-new.php' && ( $_GET['post_type'] ?? '' ) === 'skelstem_lead' ) {
        wp_safe_redirect( admin_url( 'edit.php?post_type=skelstem_lead' ) );
        exit;
    }
}
}

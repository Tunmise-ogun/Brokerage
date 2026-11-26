<?php
namespace SKELSTEM\Leads;

/** WordPress editing experience for SKELSTEM property records. */
class Property_Admin {
    public function register() {
        add_action( 'add_meta_boxes_' . Property_Catalog::POST_TYPE, [ $this, 'add_meta_boxes' ] );
        add_action( 'save_post_' . Property_Catalog::POST_TYPE, [ $this, 'save' ], 10, 2 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
        add_action( 'admin_notices', [ $this, 'demo_data_notice' ] );
        add_action( 'admin_post_bos_seed_demo_properties', [ $this, 'seed_demo_properties' ] );
        add_filter( 'manage_' . Property_Catalog::POST_TYPE . '_posts_columns', [ $this, 'columns' ] );
        add_action( 'manage_' . Property_Catalog::POST_TYPE . '_posts_custom_column', [ $this, 'column_value' ], 10, 2 );
    }

    public function add_meta_boxes() {
        add_meta_box( 'bos_property_details', __( 'Property details', 'skelstem' ), [ $this, 'render_details' ], Property_Catalog::POST_TYPE, 'normal', 'high' );
        add_meta_box( 'bos_property_gallery', __( 'Property gallery', 'skelstem' ), [ $this, 'render_gallery' ], Property_Catalog::POST_TYPE, 'side', 'default' );
    }

    public function enqueue( $hook ) {
        if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) return;
        $screen = get_current_screen();
        if ( ! $screen || $screen->post_type !== Property_Catalog::POST_TYPE ) return;
        wp_enqueue_media();
        wp_enqueue_script( 'bos-property-admin', SKELSTEM_PLUGIN_URL . 'assets/js/property-admin.js', [ 'jquery' ], SKELSTEM_VERSION, true );
    }

    public function demo_data_notice() {
        $screen = get_current_screen();
        if ( ! $screen || $screen->id !== 'edit-' . Property_Catalog::POST_TYPE
            || ! current_user_can( 'create_bos_properties' ) || ! current_user_can( 'publish_bos_properties' ) ) return;

        $status = sanitize_key( wp_unslash( $_GET['bos_demo_seed'] ?? '' ) );
        if ( $status === 'loaded' ) {
            printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( __( 'Added %d demo properties. They are published and clearly labelled as samples.', 'skelstem' ), absint( $_GET['count'] ?? 0 ) ) ) );
        } elseif ( $status === 'partial' ) {
            echo '<div class="notice notice-warning"><p>' . esc_html__( 'Some demo properties could not be added. You can run the action again; existing samples will be skipped.', 'skelstem' ) . '</p></div>';
        }

        if ( Property_Demo_Data::is_complete() ) return;
        ?>
        <div class="notice notice-info">
            <p><strong><?php esc_html_e( 'Want to preview the property catalogue?', 'skelstem' ); ?></strong>
            <?php esc_html_e( 'Load five fictional sample listings to try the public pages, enquiries, and inspection flow. They will be published, so use this on your LocalWP copy and delete them after testing.', 'skelstem' ); ?></p>
            <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" style="margin: 0 0 12px;">
                <input type="hidden" name="action" value="bos_seed_demo_properties">
                <?php wp_nonce_field( 'bos_seed_demo_properties' ); ?>
                <button type="submit" class="button button-primary"><?php esc_html_e( 'Add five demo properties', 'skelstem' ); ?></button>
            </form>
        </div>
        <?php
    }

    public function seed_demo_properties() {
        check_admin_referer( 'bos_seed_demo_properties' );
        if ( ! current_user_can( 'create_bos_properties' ) || ! current_user_can( 'publish_bos_properties' ) ) {
            wp_die( esc_html__( 'You are not allowed to add demo properties.', 'skelstem' ), '', [ 'response' => 403 ] );
        }

        $result = Property_Demo_Data::seed();
        $redirect = add_query_arg( [
            'bos_demo_seed' => $result['errors'] ? 'partial' : 'loaded',
            'count' => $result['created'],
        ], admin_url( 'edit.php?post_type=' . Property_Catalog::POST_TYPE ) );
        wp_safe_redirect( $redirect );
        exit;
    }

    public function render_details( $post ) {
        wp_nonce_field( 'bos_save_property', 'bos_property_nonce' );
        $get = static function ( $key ) use ( $post ) { return Property_Catalog::meta( $post->ID, $key ); };
        ?>
        <table class="form-table" role="presentation">
            <tr><th><label for="bos-property-long-description">Long description</label></th><td><?php wp_editor( $get( 'long_description' ), 'bos_property_long_description', [ 'textarea_name' => 'bos_property[long_description]', 'textarea_rows' => 9, 'media_buttons' => false, 'teeny' => true ] ); ?><p class="description">Write the full property description here. Use paragraphs, headings, and lists to make longer details easy to scan. This copy appears in full on the public property page.</p></td></tr>
            <tr><th><label for="bos-property-price">Price</label></th><td><input id="bos-property-price" type="number" min="0" step="1" name="bos_property[price]" value="<?php echo esc_attr( $get( 'price' ) ); ?>" class="regular-text"> 
                <select name="bos_property[currency]"><?php foreach ( Property_Catalog::currencies() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $get( 'currency' ), $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
                <select name="bos_property[price_period]"><?php foreach ( [ 'week' => 'per week', 'month' => 'per month', 'year' => 'per year' ] as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $get( 'price_period' ), $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
                <p class="description">Leave price blank to show “Price on request”.</p></td></tr>
            <tr><th><label for="bos-property-purpose">Purpose</label></th><td><select id="bos-property-purpose" name="bos_property[purpose]"><?php foreach ( Property_Catalog::purposes() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $get( 'purpose' ), $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></td></tr>
            <tr><th><label for="bos-property-type">Property type</label></th><td><select id="bos-property-type" name="bos_property[property_type]"><?php foreach ( Property_Catalog::types() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $get( 'property_type' ), $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></td></tr>
            <tr><th><label for="bos-property-availability">Availability</label></th><td><select id="bos-property-availability" name="bos_property[availability]"><?php foreach ( Property_Catalog::availability() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $get( 'availability' ), $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
                <p class="description">Only Available and Under offer listings appear publicly. Inspections can be booked only for Available properties.</p></td></tr>
            <tr><th><?php esc_html_e( 'Homepage', 'skelstem' ); ?></th><td><label><input type="checkbox" name="bos_property[featured]" value="1" <?php checked( $get( 'featured' ) ); ?>> <?php esc_html_e( 'Feature this property on the homepage', 'skelstem' ); ?></label><p class="description">Featured listings appear in the homepage property section while their availability is Available (or Under offer if that display is enabled).</p></td></tr>
            <tr><th><label for="bos-property-area">Area / neighbourhood</label></th><td><input id="bos-property-area" type="text" name="bos_property[area]" value="<?php echo esc_attr( $get( 'area' ) ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="bos-property-city">City</label></th><td><input id="bos-property-city" type="text" name="bos_property[city]" value="<?php echo esc_attr( $get( 'city' ) ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="bos-property-state">State</label></th><td><input id="bos-property-state" type="text" name="bos_property[state]" value="<?php echo esc_attr( $get( 'state' ) ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="bos-property-country">Country</label></th><td><input id="bos-property-country" type="text" name="bos_property[country]" value="<?php echo esc_attr( $get( 'country' ) ); ?>" class="regular-text"></td></tr>
            <tr><th><label for="bos-property-address">Exact street address</label></th><td><input id="bos-property-address" type="text" name="bos_property[address]" value="<?php echo esc_attr( get_post_meta( $post->ID, 'skelstem_property_address', true ) ); ?>" class="regular-text">
                <p class="description">Kept out of public REST data and used for confirmed viewing details. Choose below before showing it on the public listing.</p>
                <label><input type="checkbox" name="bos_property[public_address]" value="1" <?php checked( $get( 'public_address' ) ); ?>> Show exact address publicly</label></td></tr>
            <tr><th><label for="bos-property-video-url"><?php esc_html_e( 'Property tour video URL', 'skelstem' ); ?></label></th><td><input id="bos-property-video-url" type="url" name="bos_property[video_url]" value="<?php echo esc_attr( $get( 'video_url' ) ); ?>" class="regular-text" placeholder="https://www.youtube.com/watch?v=..."><p class="description"><?php esc_html_e( 'Paste a YouTube or Vimeo link. It will appear on the public property page. Elementor layouts can place it with the [bos_property_video] shortcode.', 'skelstem' ); ?></p></td></tr>
            <tr><th>Specifications</th><td class="bos-property-number-fields">
                <?php foreach ( [ 'bedrooms' => 'Bedrooms', 'bathrooms' => 'Bathrooms', 'toilets' => 'Toilets', 'parking' => 'Parking spaces' ] as $key => $label ) : ?>
                    <label><?php echo esc_html( $label ); ?> <input type="number" min="0" max="99" name="bos_property[<?php echo esc_attr( $key ); ?>]" value="<?php echo (int) $get( $key ); ?>"></label>
                <?php endforeach; ?>
                <label>Floor area <input type="number" min="0" step="0.01" name="bos_property[floor_area]" value="<?php echo esc_attr( $get( 'floor_area' ) ); ?>"></label>
                <select name="bos_property[area_unit]"><?php foreach ( [ 'sqm' => 'sqm', 'sqft' => 'sq ft', 'acre' => 'acre', 'hectare' => 'hectare' ] as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $get( 'area_unit' ), $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
            </td></tr>
        </table>
        <?php
    }

    public function render_gallery( $post ) {
        $ids = Property_Catalog::meta( $post->ID, 'gallery_ids' );
        ?>
        <p>Set the featured image for the main photo. Add extra photos below.</p>
        <input type="hidden" id="bos-property-gallery-ids" name="bos_property[gallery_ids]" value="<?php echo esc_attr( implode( ',', $ids ) ); ?>">
        <div id="bos-property-gallery-preview" class="bos-property-gallery-preview">
            <?php foreach ( $ids as $image_id ) echo wp_get_attachment_image( $image_id, 'thumbnail' ); ?>
        </div>
        <p><button type="button" class="button" id="bos-property-select-gallery">Choose gallery images</button> <button type="button" class="button-link-delete" id="bos-property-clear-gallery">Clear</button></p>
        <?php
    }

    public function save( $post_id, $post ) {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( wp_is_post_revision( $post_id ) || ! isset( $_POST['bos_property_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bos_property_nonce'] ) ), 'bos_save_property' ) ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;
        $input = isset( $_POST['bos_property'] ) && is_array( $_POST['bos_property'] ) ? wp_unslash( $_POST['bos_property'] ) : [];
        foreach ( Property_Catalog::meta_fields() as $key => $schema ) {
            $value = $input[ $key ] ?? ( $schema['type'] === 'array' ? [] : '' );
            update_post_meta( $post_id, 'skelstem_property_' . $key, Property_Catalog::sanitize_meta_value( $value, 'skelstem_property_' . $key ) );
        }
        update_post_meta( $post_id, 'skelstem_property_address', Property_Catalog::sanitize_meta_value( $input['address'] ?? '', 'skelstem_property_address' ) );
    }

    public function columns( $columns ) {
        $columns['bos_price'] = __( 'Price', 'skelstem' );
        $columns['bos_location'] = __( 'Location', 'skelstem' );
        $columns['bos_availability'] = __( 'Availability', 'skelstem' );
        $columns['bos_featured'] = __( 'Homepage', 'skelstem' );
        return $columns;
    }

    public function column_value( $column, $post_id ) {
        if ( $column === 'bos_price' ) echo esc_html( Property_Catalog::price_label( $post_id ) );
        if ( $column === 'bos_location' ) echo esc_html( Property_Catalog::location( $post_id ) );
        if ( $column === 'bos_availability' ) echo esc_html( Property_Catalog::availability()[ Property_Catalog::meta( $post_id, 'availability' ) ] ?? '' );
        if ( $column === 'bos_featured' ) echo Property_Catalog::meta( $post_id, 'featured' ) ? esc_html__( 'Featured', 'skelstem' ) : '—';
    }
}

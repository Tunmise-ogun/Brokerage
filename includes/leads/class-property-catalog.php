<?php
namespace SKELSTEM\Leads;

/** First-party property records used by public listings, leads, and inspections. */
class Property_Catalog {
    const POST_TYPE = 'skelstem_property';

    /**
     * Open Graph tags for a single property, so a link shared on WhatsApp,
     * Facebook or LinkedIn shows the photo, title and price. Skipped when an
     * SEO plugin already prints them; sites can also turn it off with the
     * skelstem_property_share_tags filter.
     */
    public static function share_preview_tags() {
        if ( ! is_singular( self::POST_TYPE ) ) return;
        $seo_active = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' );
        if ( ! apply_filters( 'skelstem_property_share_tags', ! $seo_active ) ) return;
        $id    = get_queried_object_id();
        $price = self::price_label( $id );
        $place = self::location( $id );
        $desc  = trim( implode( ' · ', array_filter( [ $price, $place ] ) ) );
        $excerpt = wp_strip_all_tags( get_the_excerpt( $id ) );
        if ( $excerpt ) $desc = $desc ? $desc . ' — ' . $excerpt : $excerpt;
        $desc  = wp_html_excerpt( $desc, 200, '…' );
        $tags  = [
            'og:type'      => 'website',
            'og:site_name' => get_bloginfo( 'name' ),
            'og:title'     => get_the_title( $id ),
            'og:description' => $desc,
            'og:url'       => get_permalink( $id ),
        ];
        $image = has_post_thumbnail( $id ) ? wp_get_attachment_image_src( get_post_thumbnail_id( $id ), 'large' ) : false;
        if ( $image ) {
            $tags['og:image']        = $image[0];
            $tags['og:image:width']  = (string) $image[1];
            $tags['og:image:height'] = (string) $image[2];
        }
        echo "\n<!-- SKELSTEM Brokerage OS share preview -->\n";
        foreach ( $tags as $property => $content ) {
            if ( '' === (string) $content ) continue;
            echo '<meta property="' . esc_attr( $property ) . '" content="' . esc_attr( $content ) . '">' . "\n";
        }
        echo '<meta name="twitter:card" content="' . ( $image ? 'summary_large_image' : 'summary' ) . '">' . "\n";
    }

    public function register() {
        self::register_post_type();
        self::register_meta();
        self::maybe_flush_rewrite_rules();
        add_shortcode( 'bos_property_list', [ self::class, 'shortcode_list' ] );
        add_shortcode( 'bos_featured_properties', [ self::class, 'shortcode_featured' ] );
        add_shortcode( 'bos_property_search', [ self::class, 'shortcode_search' ] );
        add_shortcode( 'bos_property_cities', [ self::class, 'shortcode_cities' ] );
        add_shortcode( 'bos_property_detail', [ self::class, 'shortcode_detail' ] );
        add_shortcode( 'bos_property_video', [ self::class, 'shortcode_video' ] );
        add_shortcode( 'bos_property_inquiry', [ self::class, 'shortcode_inquiry' ] );
        add_filter( 'the_content', [ self::class, 'append_single_details' ], 20 );
        add_filter( 'bos_inspection_property_post_types', [ self::class, 'inspection_property_type' ] );
        add_filter( 'bos_inspection_property_inspectable', [ self::class, 'inspectable' ], 5, 3 );
        add_filter( 'bos_inspection_property_address', [ self::class, 'inspection_address' ], 10, 2 );
        add_action( 'pre_get_posts', [ self::class, 'filter_public_queries' ] );
        add_filter( 'rest_' . self::POST_TYPE . '_query', [ self::class, 'filter_rest_queries' ], 10, 2 );
        add_filter( 'rest_pre_dispatch', [ self::class, 'protect_rest_single_property' ], 10, 3 );
        add_filter( 'template_include', [ self::class, 'template_include' ], 100 );
        add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
        add_action( 'wp_head', [ self::class, 'share_preview_tags' ], 5 );
    }

    public static function register_post_type() {
        $caps = [
            // Let WordPress generate the unique read_bos_property meta capability.
            // Mapping this to the global "read" capability hijacks dashboard access.
            'edit_post' => 'edit_bos_property', 'delete_post' => 'delete_bos_property',
            'edit_posts' => 'edit_bos_properties', 'edit_others_posts' => 'edit_others_bos_properties',
            'publish_posts' => 'publish_bos_properties', 'read_private_posts' => 'read_private_bos_properties',
            'delete_posts' => 'delete_bos_properties', 'delete_private_posts' => 'delete_private_bos_properties',
            'delete_published_posts' => 'delete_published_bos_properties', 'delete_others_posts' => 'delete_others_bos_properties',
            'edit_private_posts' => 'edit_private_bos_properties', 'edit_published_posts' => 'edit_published_bos_properties',
            'create_posts' => 'create_bos_properties',
        ];
        register_post_type( self::POST_TYPE, [
            'labels' => [
                'name' => __( 'Properties', 'skelstem' ), 'singular_name' => __( 'Property', 'skelstem' ),
                'menu_name' => __( 'Properties', 'skelstem' ), 'add_new_item' => __( 'Add Property', 'skelstem' ),
                'edit_item' => __( 'Edit Property', 'skelstem' ), 'view_item' => __( 'View Property', 'skelstem' ),
                'search_items' => __( 'Search Properties', 'skelstem' ), 'not_found' => __( 'No properties found.', 'skelstem' ),
            ],
            'public' => true, 'publicly_queryable' => true, 'show_ui' => true, 'show_in_menu' => 'skelstem-dashboard',
            'show_in_rest' => true, 'exclude_from_search' => false, 'has_archive' => 'properties',
            'rewrite' => [ 'slug' => 'properties', 'with_front' => false ], 'query_var' => true,
            'supports' => [ 'title', 'editor', 'excerpt', 'thumbnail', 'author', 'custom-fields' ],
            'capability_type' => [ 'bos_property', 'bos_properties' ], 'map_meta_cap' => true, 'capabilities' => $caps,
            'menu_icon' => 'dashicons-admin-home',
        ] );
    }

    public static function ensure_thumbnail_support() {
        if ( current_theme_supports( 'post-thumbnails', self::POST_TYPE ) ) return;
        $support = get_theme_support( 'post-thumbnails' );
        if ( $support === false ) {
            add_theme_support( 'post-thumbnails', [ self::POST_TYPE ] );
        } elseif ( is_array( $support ) && isset( $support[0] ) && is_array( $support[0] ) ) {
            add_theme_support( 'post-thumbnails', array_values( array_unique( array_merge( $support[0], [ self::POST_TYPE ] ) ) ) );
        } else {
            add_theme_support( 'post-thumbnails' );
        }
    }

    public static function purposes() {
        return [ 'sale' => 'For sale', 'rent' => 'For rent', 'lease' => 'For lease' ];
    }

    /**
     * Sale prices and rents are different kinds of number, so a price range only
     * applies once the visitor says whether they are buying, renting or leasing.
     * Rents are compared within one period (yearly unless chosen), never across
     * weekly, monthly and yearly prices. Returns a note for the visitor, or ''.
     */
    public static function normalise_price_filters( array &$filters ) {
        $has_price = ( $filters['min_price'] !== '' && ctype_digit( $filters['min_price'] ) ) || ( $filters['max_price'] !== '' && ctype_digit( $filters['max_price'] ) );
        $purpose = isset( self::purposes()[ $filters['purpose'] ] ) ? $filters['purpose'] : '';
        if ( 'sale' === $purpose ) $filters['price_period'] = '';
        if ( ! $has_price ) return '';
        if ( '' === $purpose ) {
            $filters['min_price'] = $filters['max_price'] = '';
            return __( 'Choose "For sale", "For rent" or "For lease" to filter by price, so sale prices are not mixed with rents.', 'skelstem' );
        }
        if ( 'sale' !== $purpose && ! in_array( $filters['price_period'], [ 'week', 'month', 'year' ], true ) ) {
            $filters['price_period'] = 'year';
            return __( 'Showing yearly prices. Choose a rent period to compare weekly or monthly prices.', 'skelstem' );
        }
        return '';
    }

    public static function types() {
        return [ 'flat' => 'Flat / Apartment', 'duplex' => 'Duplex', 'bungalow' => 'Bungalow', 'terrace' => 'Terrace', 'detached' => 'Detached house', 'land' => 'Land', 'commercial' => 'Commercial', 'other' => 'Other' ];
    }

    public static function availability() {
        return [ 'available' => 'Available', 'under_offer' => 'Under offer', 'unavailable' => 'Unavailable', 'rented' => 'Rented', 'sold' => 'Sold', 'withdrawn' => 'Withdrawn' ];
    }

    /** Currency codes available to property and transaction records. Extend with bos_property_currencies. */
    public static function currencies() {
        $currencies = [ 'NGN' => 'NGN ₦', 'USD' => 'USD $', 'GBP' => 'GBP £', 'EUR' => 'EUR €', 'GHS' => 'GHS ₵', 'KES' => 'KES', 'ZAR' => 'ZAR', 'CAD' => 'CAD $', 'AUD' => 'AUD $', 'AED' => 'AED' ];
        $currencies = apply_filters( 'bos_property_currencies', $currencies );
        if ( ! is_array( $currencies ) ) return [];
        $valid = [];
        foreach ( $currencies as $code => $label ) {
            $code = strtoupper( sanitize_text_field( (string) $code ) );
            if ( preg_match( '/^[A-Z]{3}$/', $code ) && is_scalar( $label ) ) $valid[ $code ] = sanitize_text_field( (string) $label );
        }
        return $valid;
    }

    public static function default_currency() {
        $settings = get_option( 'skelstem_settings', [] );
        $currency = strtoupper( (string) ( $settings['property_default_currency'] ?? 'NGN' ) );
        return isset( self::currencies()[ $currency ] ) ? $currency : 'NGN';
    }

    public static function default_country() {
        $settings = get_option( 'skelstem_settings', [] );
        return sanitize_text_field( (string) ( $settings['property_default_country'] ?? 'Nigeria' ) ) ?: 'Nigeria';
    }

    public static function meta_fields() {
        return [
            'price' => [ 'type' => 'string', 'default' => '' ], 'currency' => [ 'type' => 'string', 'default' => self::default_currency() ],
            'purpose' => [ 'type' => 'string', 'default' => 'sale' ], 'price_period' => [ 'type' => 'string', 'default' => 'month' ],
            'property_type' => [ 'type' => 'string', 'default' => 'other' ], 'availability' => [ 'type' => 'string', 'default' => 'available' ],
            'area' => [ 'type' => 'string', 'default' => '' ], 'city' => [ 'type' => 'string', 'default' => '' ],
            'state' => [ 'type' => 'string', 'default' => '' ], 'country' => [ 'type' => 'string', 'default' => self::default_country() ],
            'bedrooms' => [ 'type' => 'integer', 'default' => 0 ], 'bathrooms' => [ 'type' => 'integer', 'default' => 0 ],
            'toilets' => [ 'type' => 'integer', 'default' => 0 ], 'parking' => [ 'type' => 'integer', 'default' => 0 ],
            'floor_area' => [ 'type' => 'string', 'default' => '' ], 'area_unit' => [ 'type' => 'string', 'default' => 'sqm' ],
            'featured' => [ 'type' => 'boolean', 'default' => false ], 'public_address' => [ 'type' => 'boolean', 'default' => false ], 'gallery_ids' => [ 'type' => 'array', 'default' => [] ],
            'video_url' => [ 'type' => 'string', 'default' => '' ], 'long_description' => [ 'type' => 'string', 'default' => '' ],
        ];
    }

    public static function register_meta() {
        foreach ( self::meta_fields() as $key => $schema ) {
            $args = [
                'single' => true, 'type' => $schema['type'], 'default' => $schema['default'],
                'sanitize_callback' => [ self::class, 'sanitize_meta_value' ],
                'auth_callback' => static function ( $allowed, $meta_key, $post_id ) {
                    return $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'create_bos_properties' );
                },
                'show_in_rest' => true,
            ];
            if ( $key === 'gallery_ids' ) $args['show_in_rest'] = [ 'schema' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ] ];
            register_post_meta( self::POST_TYPE, 'skelstem_property_' . $key, $args );
        }
        // The street address is deliberately kept out of the public WordPress REST response.
    }

    public static function sanitize_meta_value( $value, $meta_key = '' ) {
        $key = preg_replace( '/^skelstem_property_/', '', (string) $meta_key );
        if ( $key !== 'gallery_ids' && ! is_scalar( $value ) ) $value = '';
        switch ( $key ) {
            case 'price':
                return preg_replace( '/[^\d]/', '', (string) $value );
            case 'currency':
                $value = strtoupper( sanitize_key( $value ) );
                return isset( self::currencies()[ $value ] ) ? $value : self::default_currency();
            case 'purpose':
                $value = sanitize_key( $value );
                return isset( self::purposes()[ $value ] ) ? $value : 'sale';
            case 'property_type':
                $value = sanitize_key( $value );
                return isset( self::types()[ $value ] ) ? $value : 'other';
            case 'availability':
                $value = sanitize_key( $value );
                return isset( self::availability()[ $value ] ) ? $value : 'available';
            case 'price_period':
                $value = sanitize_key( $value );
                return in_array( $value, [ 'week', 'month', 'year' ], true ) ? $value : 'month';
            case 'bedrooms': case 'bathrooms': case 'toilets': case 'parking':
                return min( 99, max( 0, absint( $value ) ) );
            case 'floor_area':
                $value = preg_replace( '/[^\d.]/', '', (string) $value );
                return is_numeric( $value ) ? (string) $value : '';
            case 'public_address':
            case 'featured':
                return (bool) $value;
            case 'gallery_ids':
                $ids = is_array( $value ) ? $value : explode( ',', (string) $value );
                $ids = array_filter( $ids, 'is_scalar' );
                return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
            case 'country':
                return sanitize_text_field( $value ) ?: self::default_country();
            case 'video_url':
                return self::sanitize_video_url( $value );
            case 'long_description':
                return wp_kses_post( (string) $value );
            case 'area_unit':
                $value = sanitize_key( $value );
                return in_array( $value, [ 'sqm', 'sqft', 'acre', 'hectare' ], true ) ? $value : 'sqm';
            case 'area': case 'city': case 'state': case 'address':
                return sanitize_text_field( $value );
        }
        return '';
    }

    public static function meta( $post_id, $key ) {
        $fields = self::meta_fields();
        $value = get_post_meta( $post_id, 'skelstem_property_' . $key, true );
        if ( ( $value === '' || $value === [] ) && isset( $fields[ $key ] ) ) return $fields[ $key ]['default'];
        return $value;
    }

    public static function is_public( $post_id ) {
        $post = get_post( $post_id );
        return $post && $post->post_type === self::POST_TYPE && $post->post_status === 'publish'
            && in_array( self::meta( $post_id, 'availability' ), [ 'available', 'under_offer' ], true );
    }

    public static function can_receive_inquiries( $post_id ) {
        return self::is_public( $post_id );
    }

    public static function inspectable( $inspectable, $property, $lead_id = 0 ) {
        if ( $property && $property->post_type === self::POST_TYPE ) {
            return $property->post_status === 'publish' && self::meta( $property->ID, 'availability' ) === 'available';
        }
        return $inspectable;
    }

    public static function inspection_address( $address, $property ) {
        if ( $property && $property->post_type === self::POST_TYPE ) return (string) get_post_meta( $property->ID, 'skelstem_property_address', true );
        return $address;
    }

    public static function inspection_property_type( $types ) {
        $types = is_array( $types ) ? $types : [];
        $types[] = self::POST_TYPE;
        return array_values( array_unique( $types ) );
    }

    public static function filter_public_queries( $query ) {
        if ( is_admin() || ! $query->is_main_query() ) return;
        $post_type = $query->get( 'post_type' );
        $includes_property = $post_type === 'any' || in_array( self::POST_TYPE, (array) $post_type, true );
        $property_view = $query->is_post_type_archive( self::POST_TYPE ) || $query->is_singular( self::POST_TYPE ) || ( $query->is_search() && $includes_property );
        if ( ! $property_view ) return;
        $public_status = [
            'relation' => 'OR',
            [ 'key' => 'skelstem_property_availability', 'value' => [ 'available', 'under_offer' ], 'compare' => 'IN' ],
            [ 'key' => 'skelstem_property_availability', 'compare' => 'NOT EXISTS' ],
        ];
        $current = $query->get( 'meta_query' );
        $query->set( 'meta_query', $current ? [ 'relation' => 'AND', $current, $public_status ] : $public_status );
    }

    public static function filter_rest_queries( $args, $request ) {
        if ( $request->get_param( 'context' ) === 'edit' && current_user_can( 'edit_bos_properties' ) ) return $args;
        $public_status = [ 'relation' => 'OR',
            [ 'key' => 'skelstem_property_availability', 'value' => [ 'available', 'under_offer' ], 'compare' => 'IN' ],
            [ 'key' => 'skelstem_property_availability', 'compare' => 'NOT EXISTS' ],
        ];
        $current = $args['meta_query'] ?? [];
        $args['meta_query'] = $current ? [ 'relation' => 'AND', $current, $public_status ] : $public_status;
        return $args;
    }

    public static function protect_rest_single_property( $result, $server, $request ) {
        if ( ! preg_match( '#^/wp/v2/skelstem_property/(\d+)$#', $request->get_route(), $matches ) ) return $result;
        $id = (int) $matches[1];
        $post = get_post( $id );
        if ( $post && $post->post_type === self::POST_TYPE && ! self::is_public( $id ) && ! current_user_can( 'edit_post', $id ) ) {
            return new \WP_Error( 'rest_property_not_found', __( 'Property not found.', 'skelstem' ), [ 'status' => 404 ] );
        }
        return $result;
    }

    private static function maybe_flush_rewrite_rules() {
        if ( get_option( 'bos_property_rewrite_v1' ) ) return;
        update_option( 'bos_property_rewrite_v1', 1, false );
        flush_rewrite_rules( false );
    }

    public static function template_include( $template ) {
        if ( is_admin() ) return $template;
        if ( is_post_type_archive( self::POST_TYPE ) && ! locate_template( [ 'archive-skelstem_property.php' ] ) ) {
            return SKELSTEM_PLUGIN_DIR . 'templates/archive-property.php';
        }
        if ( is_singular( self::POST_TYPE ) && ! locate_template( [ 'single-skelstem_property.php' ] ) ) {
            return SKELSTEM_PLUGIN_DIR . 'templates/single-property.php';
        }
        return $template;
    }

    public static function shortcode_list( $atts = [] ) {
        $atts = shortcode_atts( [ 'limit' => 12, 'include_under_offer' => '0', 'featured' => '0' ], $atts, 'bos_property_list' );
        $allowed_statuses = [ 'available' ];
        if ( $atts['include_under_offer'] === '1' ) $allowed_statuses[] = 'under_offer';
        $meta = [ 'relation' => 'AND', [ 'relation' => 'OR',
            [ 'key' => 'skelstem_property_availability', 'value' => $allowed_statuses, 'compare' => 'IN' ],
            [ 'key' => 'skelstem_property_availability', 'compare' => 'NOT EXISTS' ],
        ] ];
        $featured_only = $atts['featured'] === '1';
        if ( $featured_only ) $meta[] = [ 'key' => 'skelstem_property_featured', 'value' => '1', 'compare' => '=' ];
        $filters = [
            'search' => self::query_text( 'bos_property_search' ),
            'purpose' => self::query_key( 'bos_property_purpose' ),
            'type' => self::query_key( 'bos_property_type' ),
            'currency' => strtoupper( self::query_key( 'bos_property_currency' ) ),
            'price_period' => self::query_key( 'bos_property_price_period' ),
            'city' => self::query_text( 'bos_property_city' ),
            'min_price' => self::query_text( 'bos_property_min_price' ),
            'max_price' => self::query_text( 'bos_property_max_price' ),
            'bedrooms' => self::query_int( 'bos_property_bedrooms' ),
        ];
        $price_note = self::normalise_price_filters( $filters );
        if ( isset( self::purposes()[ $filters['purpose'] ] ) ) $meta[] = [ 'key' => 'skelstem_property_purpose', 'value' => $filters['purpose'] ];
        if ( isset( self::types()[ $filters['type'] ] ) ) $meta[] = [ 'key' => 'skelstem_property_property_type', 'value' => $filters['type'] ];
        if ( isset( self::currencies()[ $filters['currency'] ] ) ) $meta[] = [ 'key' => 'skelstem_property_currency', 'value' => $filters['currency'] ];
        if ( in_array( $filters['price_period'], [ 'week', 'month', 'year' ], true ) ) $meta[] = [ 'relation' => 'AND',
            [ 'key' => 'skelstem_property_purpose', 'value' => [ 'rent', 'lease' ], 'compare' => 'IN' ],
            [ 'key' => 'skelstem_property_price_period', 'value' => $filters['price_period'] ],
        ];
        if ( $filters['city'] !== '' ) $meta[] = [ 'relation' => 'OR', [ 'key' => 'skelstem_property_city', 'value' => $filters['city'], 'compare' => 'LIKE' ], [ 'key' => 'skelstem_property_area', 'value' => $filters['city'], 'compare' => 'LIKE' ] ];
        if ( ctype_digit( $filters['min_price'] ) && $filters['min_price'] !== '' ) $meta[] = [ 'key' => 'skelstem_property_price', 'value' => (int) $filters['min_price'], 'compare' => '>=', 'type' => 'NUMERIC' ];
        if ( ctype_digit( $filters['max_price'] ) && $filters['max_price'] !== '' ) $meta[] = [ 'key' => 'skelstem_property_price', 'value' => (int) $filters['max_price'], 'compare' => '<=', 'type' => 'NUMERIC' ];
        if ( $filters['bedrooms'] ) $meta[] = [ 'key' => 'skelstem_property_bedrooms', 'value' => $filters['bedrooms'], 'compare' => '>=', 'type' => 'NUMERIC' ];
        $page = max( 1, self::query_int( 'bos_property_page' ) );
        $query = new \WP_Query( [
            'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => min( 48, max( 1, absint( $atts['limit'] ) ) ),
            'paged' => $page, 's' => $filters['search'], 'meta_query' => $meta, 'orderby' => 'date', 'order' => 'DESC',
        ] );
        self::enqueue_public_style();
        ob_start();
        ?>
        <div class="bos-property-catalog">
            <?php if ( ! $featured_only ) : ?>
            <?php wp_enqueue_script( 'bos-property-filters', SKELSTEM_PLUGIN_URL . 'assets/js/property-filters.js', [], SKELSTEM_VERSION, true ); ?>
            <form class="bos-property-filters" method="get" data-bos-price-guard data-bos-filters<?php echo ( $filters['type'] || $filters['currency'] || $filters['price_period'] || $filters['min_price'] || $filters['max_price'] || (int) $filters['bedrooms'] > 0 ) ? ' data-bos-filters-active' : ''; ?>>
                <label>Search <input type="search" name="bos_property_search" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="Name or description"></label>
                <label>Purpose <select name="bos_property_purpose"><option value="">Any</option><?php foreach ( self::purposes() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['purpose'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
                <label class="bos-filter-advanced">Type <select name="bos_property_type"><option value="">Any</option><?php foreach ( self::types() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['type'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
                <label class="bos-filter-advanced">Currency <select name="bos_property_currency"><option value="">Any</option><?php foreach ( self::currencies() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['currency'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
                <label class="bos-filter-advanced">Rent period <select name="bos_property_price_period"><option value="">Any</option><?php foreach ( [ 'week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly' ] as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['price_period'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
                <label>Area / city <input type="search" name="bos_property_city" value="<?php echo esc_attr( $filters['city'] ); ?>"></label>
                <label class="bos-filter-advanced">Min price <input type="number" min="0" name="bos_property_min_price" value="<?php echo esc_attr( $filters['min_price'] ); ?>"></label>
                <label class="bos-filter-advanced">Max price <input type="number" min="0" name="bos_property_max_price" value="<?php echo esc_attr( $filters['max_price'] ); ?>"></label>
                <label class="bos-filter-advanced">Bedrooms <select name="bos_property_bedrooms"><option value="0">Any</option><?php for ( $i = 1; $i <= 10; $i++ ) : ?><option value="<?php echo $i; ?>" <?php selected( $filters['bedrooms'], $i ); ?>><?php echo $i; ?>+</option><?php endfor; ?></select></label>
                <button type="button" class="bos-filters-toggle" data-bos-filters-toggle aria-expanded="false" hidden><?php esc_html_e( 'More filters', 'skelstem' ); ?></button>
                <input type="hidden" name="bos_property_page" value="1"><button type="submit">Find properties</button>
                <?php if ( $price_note ) : ?><p class="bos-filter-note" role="status"><?php echo esc_html( $price_note ); ?></p><?php endif; ?>
            </form>
            <?php endif; ?>
            <div class="bos-property-grid">
                <?php if ( ! $query->have_posts() ) : ?><p class="bos-property-empty"><?php echo $featured_only ? esc_html__( 'Featured listings will appear here as they are selected.', 'skelstem' ) : esc_html__( 'No properties match those filters.', 'skelstem' ); ?></p><?php endif; ?>
                <?php while ( $query->have_posts() ) : $query->the_post(); $id = get_the_ID(); ?>
                    <article class="bos-property-card">
                        <a class="bos-property-card-image" href="<?php the_permalink(); ?>"><?php if ( has_post_thumbnail() ) the_post_thumbnail( 'large' ); else echo '<span class="bos-property-placeholder">Property image</span>'; ?></a>
                        <div class="bos-property-card-body">
                            <p class="bos-property-eyebrow"><?php echo esc_html( self::types()[ self::meta( $id, 'property_type' ) ] ?? 'Property' ); ?> · <?php echo esc_html( self::purposes()[ self::meta( $id, 'purpose' ) ] ?? '' ); ?></p>
                            <p class="bos-property-status bos-property-status-<?php echo esc_attr( sanitize_html_class( self::meta( $id, 'availability' ) ) ); ?>"><?php echo esc_html( self::availability()[ self::meta( $id, 'availability' ) ] ?? '' ); ?></p>
                            <h3><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h3>
                            <p class="bos-property-location"><?php echo esc_html( self::location( $id ) ); ?></p>
                            <?php $excerpt = trim( (string) get_the_excerpt() ); if ( $excerpt !== '' ) : ?><p class="bos-property-excerpt"><?php echo esc_html( wp_trim_words( $excerpt, 28, '…' ) ); ?></p><?php endif; ?>
                            <p class="bos-property-price"><?php echo esc_html( self::price_label( $id ) ); ?></p>
                            <?php echo self::specifications_html( $id ); ?>
                            <a class="bos-property-button" href="<?php the_permalink(); ?>">View property</a>
                        </div>
                    </article>
                <?php endwhile; wp_reset_postdata(); ?>
            </div>
            <?php if ( $query->max_num_pages > 1 ) : ?><nav class="bos-property-pagination" aria-label="Property pages"><?php echo wp_kses_post( paginate_links( [ 'base' => add_query_arg( 'bos_property_page', '%#%' ), 'format' => '', 'current' => $page, 'total' => $query->max_num_pages ] ) ); ?></nav><?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /** Curated, record-driven property cards for homepage and landing pages. */
    public static function shortcode_featured( $atts = [] ) {
        $atts = shortcode_atts( [ 'limit' => 3, 'include_under_offer' => '0' ], $atts, 'bos_featured_properties' );
        return self::shortcode_list( [
            'limit' => $atts['limit'],
            'include_under_offer' => $atts['include_under_offer'],
            'featured' => '1',
        ] );
    }

    /** Compact home search that submits the same supported filters as the catalogue. */
    public static function shortcode_search( $atts = [] ) {
        $filters = [
            'purpose' => self::query_key( 'bos_property_purpose' ),
            'type' => self::query_key( 'bos_property_type' ),
            'currency' => strtoupper( self::query_key( 'bos_property_currency' ) ),
            'price_period' => self::query_key( 'bos_property_price_period' ),
            'city' => self::query_text( 'bos_property_city' ),
            'min_price' => self::query_text( 'bos_property_min_price' ),
            'max_price' => self::query_text( 'bos_property_max_price' ),
        ];
        $action = get_post_type_archive_link( self::POST_TYPE ) ?: home_url( '/properties/' );
        self::enqueue_public_style();
        wp_enqueue_script( 'bos-property-filters', SKELSTEM_PLUGIN_URL . 'assets/js/property-filters.js', [], SKELSTEM_VERSION, true );
        ob_start();
        ?>
        <form class="bos-property-search" method="get" data-bos-price-guard action="<?php echo esc_url( $action ); ?>">
            <label><?php esc_html_e( 'Looking to', 'skelstem' ); ?>
                <select name="bos_property_purpose"><option value=""><?php esc_html_e( 'Buy, rent or lease', 'skelstem' ); ?></option><?php foreach ( self::purposes() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['purpose'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
            </label>
            <label><?php esc_html_e( 'Property type', 'skelstem' ); ?>
                <select name="bos_property_type"><option value=""><?php esc_html_e( 'Any type', 'skelstem' ); ?></option><?php foreach ( self::types() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['type'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
            </label>
            <label><?php esc_html_e( 'Area or city', 'skelstem' ); ?>
                <input type="search" name="bos_property_city" value="<?php echo esc_attr( $filters['city'] ); ?>" placeholder="<?php esc_attr_e( 'Choose area', 'skelstem' ); ?>">
            </label>
            <label><?php esc_html_e( 'Currency', 'skelstem' ); ?>
                <select name="bos_property_currency"><option value="">Any currency</option><?php foreach ( self::currencies() as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['currency'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
            </label>
            <label><?php esc_html_e( 'Minimum budget', 'skelstem' ); ?>
                <input type="number" min="0" name="bos_property_min_price" value="<?php echo esc_attr( $filters['min_price'] ); ?>" placeholder="0">
            </label>
            <label><?php esc_html_e( 'Maximum budget', 'skelstem' ); ?>
                <input type="number" min="0" name="bos_property_max_price" value="<?php echo esc_attr( $filters['max_price'] ); ?>" placeholder="No limit">
            </label>
            <label><?php esc_html_e( 'Rent / lease period', 'skelstem' ); ?>
                <select name="bos_property_price_period"><option value=""><?php esc_html_e( 'Any period', 'skelstem' ); ?></option><?php foreach ( [ 'week' => 'Weekly', 'month' => 'Monthly', 'year' => 'Yearly' ] as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filters['price_period'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
            </label>
            <input type="hidden" name="bos_property_page" value="1">
            <button type="submit"><?php esc_html_e( 'Search properties', 'skelstem' ); ?></button>
        </form>
        <?php
        return ob_get_clean();
    }

    /** Record-driven city cards for the homepage and landing pages. */
    public static function shortcode_cities( $atts = [] ) {
        $atts = shortcode_atts( [ 'limit' => 6 ], $atts, 'bos_property_cities' );
        $limit = min( 12, max( 1, absint( $atts['limit'] ) ) );
        $properties = get_posts( [
            'post_type' => self::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => -1,
            'orderby' => 'date', 'order' => 'DESC', 'no_found_rows' => true,
        ] );
        $cities = [];
        foreach ( $properties as $property ) {
            $id = (int) $property->ID;
            if ( ! self::is_public( $id ) ) continue;
            $city = trim( (string) self::meta( $id, 'city' ) );
            if ( $city === '' ) continue;
            $key = mb_strtolower( $city );
            if ( ! isset( $cities[ $key ] ) ) $cities[ $key ] = [ 'name' => $city, 'count' => 0, 'image_id' => 0 ];
            $cities[ $key ]['count']++;
            if ( ! $cities[ $key ]['image_id'] && has_post_thumbnail( $id ) ) $cities[ $key ]['image_id'] = (int) get_post_thumbnail_id( $id );
        }
        if ( ! $cities ) return '<p class="bos-city-empty">' . esc_html__( 'New locations will appear here as properties are added.', 'skelstem' ) . '</p>';
        uasort( $cities, static function ( $a, $b ) { return $b['count'] <=> $a['count'] ?: strcasecmp( $a['name'], $b['name'] ); } );
        $cities = array_slice( $cities, 0, $limit );
        self::enqueue_public_style();
        ob_start(); ?>
        <div class="bos-city-grid">
            <?php foreach ( $cities as $city ) : $url = add_query_arg( 'bos_property_city', $city['name'], home_url( '/properties/' ) ); ?>
                <a class="bos-city-card" href="<?php echo esc_url( $url ); ?>">
                    <?php if ( $city['image_id'] ) : ?><?php echo wp_get_attachment_image( $city['image_id'], 'large', false, [ 'loading' => 'lazy', 'decoding' => 'async' ] ); ?><?php else : ?><span class="bos-city-card-placeholder" aria-hidden="true"></span><?php endif; ?>
                    <span class="bos-city-card-copy"><strong><?php echo esc_html( $city['name'] ); ?></strong><span><?php printf( esc_html( _n( '%s available listing', '%s available listings', $city['count'], 'skelstem' ) ), number_format_i18n( $city['count'] ) ); ?></span></span>
                    <span class="bos-city-card-arrow" aria-hidden="true">↗</span>
                </a>
            <?php endforeach; ?>
        </div>
        <?php return ob_get_clean();
    }

    public static function shortcode_detail( $atts = [] ) {
        $atts = shortcode_atts( [ 'id' => 0 ], $atts, 'bos_property_detail' );
        $id = absint( $atts['id'] ) ?: get_the_ID();
        return self::render_detail( $id, true );
    }

    public static function shortcode_video( $atts = [] ) {
        $atts = shortcode_atts( [ 'id' => 0 ], $atts, 'bos_property_video' );
        $id = absint( $atts['id'] ) ?: get_the_ID();
        return self::render_video( $id );
    }

    public static function shortcode_inquiry( $atts = [] ) {
        $atts = shortcode_atts( [ 'id' => 0 ], $atts, 'bos_property_inquiry' );
        $id = absint( $atts['id'] ) ?: get_the_ID();
        return self::render_inquiry_form( $id );
    }

    public static function append_single_details( $content ) {
        if ( ! is_singular( self::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) return $content;
        if ( has_shortcode( $content, 'bos_property_detail' ) ) return $content;
        $id = get_the_ID();
        $description = trim( (string) self::meta( $id, 'long_description' ) );
        if ( $description === '' ) $description = trim( (string) $content );
        return self::render_detail( $id, true, false, $description );
    }

    public static function render_detail( $id, $with_inquiry = false, $include_description = true, $description_content = '' ) {
        $post = get_post( $id );
        if ( ! $post || $post->post_type !== self::POST_TYPE || $post->post_status !== 'publish'
            || ( ! self::is_public( $id ) && ! current_user_can( 'edit_post', $id ) ) ) return '';
        self::enqueue_public_style();
        wp_enqueue_script( 'bos-property-share', SKELSTEM_PLUGIN_URL . 'assets/js/property-share.js', [], SKELSTEM_VERSION, true );
        ob_start();
        ?>
        <section class="bos-property-detail">
            <header class="bos-property-detail-header">
                <div class="bos-property-detail-heading">
                    <p class="bos-property-eyebrow"><?php echo esc_html( self::purposes()[ self::meta( $id, 'purpose' ) ] ?? '' ); ?> <span aria-hidden="true">·</span> <?php echo esc_html( self::types()[ self::meta( $id, 'property_type' ) ] ?? '' ); ?></p>
                    <h1><?php echo esc_html( get_the_title( $id ) ); ?></h1>
                    <p class="bos-property-location"><span aria-hidden="true">⌖</span> <?php echo esc_html( self::location( $id ) ); ?></p>
                </div>
                <div class="bos-property-detail-summary">
                    <span class="bos-property-status bos-property-status-<?php echo esc_attr( sanitize_html_class( self::meta( $id, 'availability' ) ) ); ?>"><?php echo esc_html( self::availability()[ self::meta( $id, 'availability' ) ] ?? '' ); ?></span>
                    <p class="bos-property-price"><?php echo esc_html( self::price_label( $id ) ); ?></p>
                    <?php echo self::specifications_html( $id ); ?>
                </div>
            </header>
            <div class="bos-property-detail-actions">
                <?php if ( $with_inquiry && self::can_receive_inquiries( $id ) ) : ?>
                    <a class="bos-property-button bos-property-viewing-cta" href="#property-enquiry" data-bos-viewing-request data-viewing-message="<?php echo esc_attr( sprintf( __( 'Hello, I would like to arrange a viewing for %s. Please let me know what times are available.', 'skelstem' ), get_the_title( $id ) ) ); ?>"><?php esc_html_e( 'Request a viewing', 'skelstem' ); ?><span aria-hidden="true"> →</span></a>
                <?php endif; ?>
                <button type="button" class="bos-property-share-button" data-bos-share-open aria-label="<?php esc_attr_e( 'Share this property', 'skelstem' ); ?>" aria-haspopup="dialog" aria-controls="bos-property-share-dialog-<?php echo (int) $id; ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M18 16.08c-.76 0-1.44.3-1.96.77L8.91 12.7a3.27 3.27 0 0 0 0-1.39l7.05-4.11a3 3 0 1 0-.94-1.77L7.97 9.54a3 3 0 1 0 0 4.92l7.12 4.16a3 3 0 1 0 2.91-2.54Z"/></svg>
                </button>
                <dialog id="bos-property-share-dialog-<?php echo (int) $id; ?>" class="bos-property-share-dialog" data-bos-share-dialog aria-labelledby="bos-property-share-title-<?php echo (int) $id; ?>">
                    <div class="bos-property-share-dialog-head"><div><p class="bos-property-eyebrow"><?php esc_html_e( 'PASS IT ON', 'skelstem' ); ?></p><h2 id="bos-property-share-title-<?php echo (int) $id; ?>"><?php esc_html_e( 'Share this property', 'skelstem' ); ?></h2></div><button type="button" data-bos-share-close aria-label="<?php esc_attr_e( 'Close sharing options', 'skelstem' ); ?>">×</button></div>
                    <p class="bos-property-share-dialog-property"><?php echo esc_html( get_the_title( $id ) ); ?></p>
                    <div class="bos-property-share-options">
                        <a class="bos-share-option share-whatsapp" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( get_the_title( $id ) . ' ' . get_permalink( $id ) ) ); ?>" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">W</span><?php esc_html_e( 'WhatsApp', 'skelstem' ); ?></a>
                        <a class="bos-share-option share-facebook" href="<?php echo esc_url( add_query_arg( 'u', get_permalink( $id ), 'https://www.facebook.com/sharer/sharer.php' ) ); ?>" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">f</span><?php esc_html_e( 'Facebook', 'skelstem' ); ?></a>
                        <a class="bos-share-option share-email" href="<?php echo esc_url( 'mailto:?subject=' . rawurlencode( sprintf( __( 'Property listing: %s', 'skelstem' ), get_the_title( $id ) ) ) . '&body=' . rawurlencode( get_the_title( $id ) . "\n" . get_permalink( $id ) ) ); ?>"><span aria-hidden="true">✉</span><?php esc_html_e( 'Email', 'skelstem' ); ?></a>
                        <button type="button" class="bos-share-option share-copy" data-bos-share-copy data-share-url="<?php echo esc_url( get_permalink( $id ) ); ?>"><span aria-hidden="true">↗</span><?php esc_html_e( 'Copy link', 'skelstem' ); ?></button>
                    </div>
                    <p class="bos-property-share-status" data-bos-share-status aria-live="polite"></p>
                </dialog>
            </div>
            <?php $gallery = array_values( array_unique( array_filter( array_merge(
                [ (int) get_post_thumbnail_id( $id ) ],
                (array) self::meta( $id, 'gallery_ids' )
            ) ) ) );
            $gallery_items = [];
            foreach ( $gallery as $image_id ) {
                $large = wp_get_attachment_image_url( $image_id, 'large' );
                $full = wp_get_attachment_image_url( $image_id, 'full' );
                if ( ! $large || ! $full ) continue;
                $gallery_items[] = [
                    'id' => (int) $image_id,
                    'large' => $large,
                    'full' => $full,
                    'alt' => get_post_meta( $image_id, '_wp_attachment_image_alt', true ) ?: get_the_title( $id ) . ' — property photo',
                    'caption' => wp_get_attachment_caption( $image_id ),
                ];
            }
            if ( $gallery_items ) :
                wp_enqueue_script( 'bos-property-gallery', SKELSTEM_PLUGIN_URL . 'assets/js/property-gallery.js', [], SKELSTEM_VERSION, true ); ?>
                <div class="bos-property-gallery<?php echo count( $gallery_items ) < 2 ? ' is-single' : ''; ?>" role="group" aria-label="<?php esc_attr_e( 'Property photographs. Select a photo to view it larger.', 'skelstem' ); ?>">
                    <?php foreach ( $gallery_items as $index => $image ) : ?>
                        <button class="bos-property-gallery-item<?php echo $index === 0 ? ' is-primary' : ''; ?>" type="button" data-bos-gallery-open data-gallery-index="<?php echo (int) $index; ?>" data-gallery-full="<?php echo esc_url( $image['full'] ); ?>" data-gallery-alt="<?php echo esc_attr( $image['alt'] ); ?>" data-gallery-caption="<?php echo esc_attr( $image['caption'] ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'View photo %1$d of %2$d: %3$s', 'skelstem' ), $index + 1, count( $gallery_items ), $image['alt'] ) ); ?>" aria-haspopup="dialog" aria-controls="bos-property-gallery-dialog-<?php echo (int) $id; ?>">
                            <?php echo wp_get_attachment_image( $image['id'], 'large', false, [ 'loading' => 0 === $index ? 'eager' : 'lazy', 'decoding' => 'async' ] ); ?>
                            <span class="bos-property-gallery-zoom" aria-hidden="true"><?php echo $index === 0 && count( $gallery_items ) > 1 ? esc_html( sprintf( __( 'View all %d photos', 'skelstem' ), count( $gallery_items ) ) ) : esc_html__( 'View photo', 'skelstem' ); ?> <span>↗</span></span>
                        </button>
                    <?php endforeach; ?>
                </div>
                <dialog id="bos-property-gallery-dialog-<?php echo (int) $id; ?>" class="bos-property-lightbox" data-bos-gallery-dialog aria-labelledby="bos-property-gallery-dialog-title-<?php echo (int) $id; ?>">
                    <div class="bos-property-lightbox-head"><h2 id="bos-property-gallery-dialog-title-<?php echo (int) $id; ?>"><?php echo esc_html( get_the_title( $id ) ); ?> — <?php esc_html_e( 'Property photos', 'skelstem' ); ?></h2><button type="button" data-gallery-close aria-label="<?php esc_attr_e( 'Close photo viewer', 'skelstem' ); ?>">×</button></div>
                    <div class="bos-property-lightbox-stage"><button type="button" data-gallery-previous aria-label="<?php esc_attr_e( 'Previous photo', 'skelstem' ); ?>">‹</button><figure><img data-gallery-image src="" alt=""><figcaption data-gallery-caption></figcaption></figure><button type="button" data-gallery-next aria-label="<?php esc_attr_e( 'Next photo', 'skelstem' ); ?>">›</button></div>
                    <p class="bos-property-lightbox-count" data-gallery-count aria-live="polite"></p>
                </dialog>
            <?php endif; ?>
            <div class="bos-property-detail-layout">
                <main class="bos-property-detail-main">
                    <?php
                    $description = trim( (string) $description_content );
                    if ( $include_description && $description === '' ) $description = trim( (string) self::meta( $id, 'long_description' ) );
                    if ( $description !== '' ) :
                        $description_html = $description !== wp_strip_all_tags( $description ) ? wp_kses_post( $description ) : wpautop( wp_kses_post( $description ) ); ?>
                        <section class="bos-property-description" aria-labelledby="bos-property-description-title-<?php echo (int) $id; ?>"><p class="bos-property-eyebrow"><?php esc_html_e( 'THE PROPERTY', 'skelstem' ); ?></p><h2 id="bos-property-description-title-<?php echo (int) $id; ?>"><?php esc_html_e( 'About this property', 'skelstem' ); ?></h2><div class="bos-property-description-content"><?php echo $description_html; ?></div></section>
                    <?php endif; ?>
                    <?php echo self::render_video( $id ); ?>
                </main>
                <aside class="bos-property-detail-sidebar" aria-label="<?php esc_attr_e( 'Enquire about this property', 'skelstem' ); ?>">
                    <?php if ( $with_inquiry ) echo self::render_inquiry_form( $id ); ?>
                    <p class="bos-property-followup-note"><span aria-hidden="true">✓</span><?php esc_html_e( 'Ask for the details you need. Our team will follow up about availability and viewing arrangements.', 'skelstem' ); ?></p>
                </aside>
            </div>
            <?php echo self::render_related_properties( $id ); ?>
        </section>
        <?php
        return ob_get_clean();
    }

    /** Show public listings related by purpose, preferring matches by type or area. */
    private static function render_related_properties( $id ) {
        $purpose = self::meta( $id, 'purpose' );
        $type = self::meta( $id, 'property_type' );
        $area = self::meta( $id, 'area' );
        $similarity = [ 'relation' => 'OR' ];
        if ( $type !== '' ) $similarity[] = [ 'key' => 'skelstem_property_property_type', 'value' => $type ];
        if ( $area !== '' ) $similarity[] = [ 'key' => 'skelstem_property_area', 'value' => $area ];
        if ( count( $similarity ) < 2 ) return '';

        $shared_args = [
            'post_type' => self::POST_TYPE,
            'post_status' => 'publish',
            'posts_per_page' => 3,
            'post__not_in' => [ (int) $id ],
            'orderby' => 'date',
            'order' => 'DESC',
        ];
        $public_status = [ 'relation' => 'OR',
            [ 'key' => 'skelstem_property_availability', 'value' => [ 'available', 'under_offer' ], 'compare' => 'IN' ],
            [ 'key' => 'skelstem_property_availability', 'compare' => 'NOT EXISTS' ],
        ];
        $query = new \WP_Query( array_merge( $shared_args, [ 'meta_query' => [
                'relation' => 'AND',
                $public_status,
                [ 'key' => 'skelstem_property_purpose', 'value' => $purpose ],
                $similarity,
            ] ] ) );
        if ( ! $query->have_posts() ) {
            $query = new \WP_Query( array_merge( $shared_args, [ 'meta_query' => [
                'relation' => 'AND', $public_status,
                [ 'key' => 'skelstem_property_purpose', 'value' => $purpose ],
            ] ] ) );
        }
        if ( ! $query->have_posts() ) return '';
        self::enqueue_public_style();
        ob_start(); ?>
        <section class="bos-related-properties" aria-labelledby="bos-related-properties-title-<?php echo (int) $id; ?>">
            <div class="bos-related-properties-heading"><p class="bos-property-eyebrow"><?php esc_html_e( 'MORE TO EXPLORE', 'skelstem' ); ?></p><h2 id="bos-related-properties-title-<?php echo (int) $id; ?>"><?php esc_html_e( 'Similar properties', 'skelstem' ); ?></h2><p><?php esc_html_e( 'Explore other listings with similar goals or in the same area.', 'skelstem' ); ?></p></div>
            <div class="bos-property-grid">
                <?php while ( $query->have_posts() ) : $query->the_post(); $related_id = get_the_ID(); ?>
                    <article class="bos-property-card">
                        <a class="bos-property-card-image" href="<?php the_permalink(); ?>"><?php if ( has_post_thumbnail() ) the_post_thumbnail( 'large' ); else echo '<span class="bos-property-placeholder">Property image</span>'; ?></a>
                        <div class="bos-property-card-body"><p class="bos-property-eyebrow"><?php echo esc_html( self::types()[ self::meta( $related_id, 'property_type' ) ] ?? 'Property' ); ?> · <?php echo esc_html( self::purposes()[ self::meta( $related_id, 'purpose' ) ] ?? '' ); ?></p><p class="bos-property-status bos-property-status-<?php echo esc_attr( sanitize_html_class( self::meta( $related_id, 'availability' ) ) ); ?>"><?php echo esc_html( self::availability()[ self::meta( $related_id, 'availability' ) ] ?? '' ); ?></p><h3><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h3><p class="bos-property-location"><?php echo esc_html( self::location( $related_id ) ); ?></p><p class="bos-property-price"><?php echo esc_html( self::price_label( $related_id ) ); ?></p><?php echo self::specifications_html( $related_id ); ?><a class="bos-property-button" href="<?php the_permalink(); ?>"><?php esc_html_e( 'View property', 'skelstem' ); ?></a></div>
                    </article>
                <?php endwhile; wp_reset_postdata(); ?>
            </div>
        </section>
        <?php
        return ob_get_clean();
    }

    public static function render_video( $id ) {
        $post = get_post( $id );
        if ( ! $post || $post->post_type !== self::POST_TYPE || $post->post_status !== 'publish'
            || ( ! self::is_public( $id ) && ! current_user_can( 'edit_post', $id ) ) ) return '';
        $video = self::parse_video_url( self::meta( $id, 'video_url' ) );
        if ( ! $video ) return '';
        self::enqueue_public_style();
        $embed_url = $video['provider'] === 'youtube'
            ? 'https://www.youtube-nocookie.com/embed/' . rawurlencode( $video['id'] ) . '?rel=0'
            : 'https://player.vimeo.com/video/' . rawurlencode( $video['id'] ) . '?dnt=1';
        ob_start();
        ?>
        <section class="bos-property-video" aria-labelledby="bos-property-video-title-<?php echo (int) $id; ?>">
            <h2 id="bos-property-video-title-<?php echo (int) $id; ?>"><?php esc_html_e( 'Take a video tour', 'skelstem' ); ?></h2>
            <div class="bos-property-video-frame"><iframe src="<?php echo esc_url( $embed_url ); ?>" title="<?php echo esc_attr( sprintf( __( 'Video tour of %s', 'skelstem' ), get_the_title( $id ) ) ); ?>" loading="lazy" referrerpolicy="strict-origin-when-cross-origin" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe></div>
        </section>
        <?php
        return ob_get_clean();
    }

    private static function sanitize_video_url( $url ) {
        $video = self::parse_video_url( $url );
        if ( ! $video ) return '';
        return $video['provider'] === 'youtube'
            ? 'https://www.youtube.com/watch?v=' . rawurlencode( $video['id'] )
            : 'https://vimeo.com/' . rawurlencode( $video['id'] );
    }

    private static function parse_video_url( $url ) {
        if ( ! is_string( $url ) || ! $url ) return false;
        $parts = wp_parse_url( trim( $url ) );
        if ( ! is_array( $parts ) || strtolower( $parts['scheme'] ?? '' ) !== 'https' || empty( $parts['host'] ) || isset( $parts['port'] ) || isset( $parts['user'] ) ) return false;
        $host = strtolower( rtrim( $parts['host'], '.' ) );
        $path = trim( (string) ( $parts['path'] ?? '' ), '/' );
        if ( $host === 'youtu.be' && preg_match( '#^([A-Za-z0-9_-]{11})$#', $path, $match ) ) {
            return [ 'provider' => 'youtube', 'id' => $match[1] ];
        }
        if ( in_array( $host, [ 'youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com' ], true ) ) {
            $query = [];
            wp_parse_str( (string) ( $parts['query'] ?? '' ), $query );
            $raw_id = $query['v'] ?? '';
            $id = is_scalar( $raw_id ) ? sanitize_text_field( (string) $raw_id ) : '';
            if ( ! $id && preg_match( '#^(?:embed|shorts|live)/([A-Za-z0-9_-]{11})$#', $path, $match ) ) $id = $match[1];
            if ( preg_match( '/^[A-Za-z0-9_-]{11}$/', $id ) ) return [ 'provider' => 'youtube', 'id' => $id ];
        }
        if ( in_array( $host, [ 'vimeo.com', 'www.vimeo.com', 'player.vimeo.com' ], true )
            && preg_match( '#^(?:video/)?([0-9]{5,12})$#', $path, $match ) ) {
            return [ 'provider' => 'vimeo', 'id' => $match[1] ];
        }
        return false;
    }

    public static function render_inquiry_form( $id ) {
        if ( ! self::can_receive_inquiries( $id ) ) return '';
        self::enqueue_public_style();
        \SKELSTEM\Core\Plugin::enqueue_public_lead_form();
        $token_time = time();
        wp_enqueue_script( 'bos-property-viewing-request', SKELSTEM_PLUGIN_URL . 'assets/js/property-viewing-request.js', [ 'skelstem-public-lead-form' ], SKELSTEM_VERSION, true );
        $signature = hash_hmac( 'sha256', (string) $token_time, Leads_REST::form_secret() );
        ob_start();
        ?>
        <form id="property-enquiry" class="bos-property-inquiry" data-bos-property-inquiry>
            <h3>Ask about this property</h3>
            <p class="bos-property-inquiry-intro"><?php esc_html_e( 'Send a question or request a viewing. Our team will follow up to confirm a suitable time.', 'skelstem' ); ?></p>
            <input type="hidden" name="property_id" value="<?php echo (int) $id; ?>">
            <input type="hidden" name="source" value="website">
            <input type="hidden" name="sk_ts" value="<?php echo esc_attr( $token_time ); ?>">
            <input type="hidden" name="sk_sig" value="<?php echo esc_attr( $signature ); ?>">
            <input type="hidden" name="submission_id" value="">
            <div class="bos-property-honeypot" aria-hidden="true"><label>Website <input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label></div>
            <label>Your name <input type="text" name="name" required></label>
            <label>Phone <input type="tel" name="phone" required></label>
            <label>Email <input type="email" name="email"></label>
            <label>Referred by realtor? Name (optional) <input type="text" name="referral_agent" maxlength="120"></label>
            <label>Brokerage (optional) <input type="text" name="referral_brokerage" maxlength="120"></label>
            <label>Message <textarea name="message" placeholder="Ask a question or suggest a viewing time"></textarea></label>
            <button type="submit">Send enquiry</button><p class="bos-property-form-status" data-bos-property-status aria-live="polite"></p>
        </form>
        <?php
        return ob_get_clean();
    }

    public static function location( $id ) {
        $parts = [];
        if ( self::meta( $id, 'public_address' ) ) {
            $address = get_post_meta( $id, 'skelstem_property_address', true );
            if ( $address ) $parts[] = $address;
        }
        foreach ( [ 'area', 'city', 'state', 'country' ] as $field ) {
            $value = self::meta( $id, $field );
            if ( $value && ! in_array( $value, $parts, true ) ) $parts[] = $value;
        }
        return implode( ', ', $parts );
    }

    public static function price_label( $id ) {
        $amount = self::meta( $id, 'price' );
        if ( $amount === '' ) return 'Price on request';
        $currency = self::meta( $id, 'currency' );
        $symbols = [ 'NGN' => '₦', 'USD' => '$', 'GBP' => '£', 'EUR' => '€', 'GHS' => '₵' ];
        $label = ( $symbols[ $currency ] ?? $currency . ' ' ) . number_format_i18n( (float) $amount );
        if ( self::meta( $id, 'purpose' ) !== 'sale' ) $label .= ' per ' . self::meta( $id, 'price_period' );
        return $label;
    }

    private static function specifications_html( $id ) {
        $specs = [];
        foreach ( [ 'bedrooms' => 'Bedrooms', 'bathrooms' => 'Bathrooms', 'toilets' => 'Toilets', 'parking' => 'Parking' ] as $key => $label ) {
            $value = (int) self::meta( $id, $key );
            if ( $value > 0 ) $specs[] = '<span><strong>' . $value . '</strong> ' . esc_html( $label ) . '</span>';
        }
        $area = self::meta( $id, 'floor_area' );
        if ( $area !== '' ) $specs[] = '<span><strong>' . esc_html( $area ) . '</strong> ' . esc_html( self::meta( $id, 'area_unit' ) ) . '</span>';
        return $specs ? '<div class="bos-property-specs">' . implode( '', $specs ) . '</div>' : '';
    }

    public static function enqueue_public_style() {
        wp_enqueue_style( 'bos-property-catalog', SKELSTEM_PLUGIN_URL . 'assets/css/property-catalog.css', [], SKELSTEM_VERSION );
    }

    private static function query_text( $key ) {
        $value = wp_unslash( $_GET[ $key ] ?? '' );
        return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
    }

    private static function query_key( $key ) {
        $value = wp_unslash( $_GET[ $key ] ?? '' );
        return is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
    }

    private static function query_int( $key ) {
        $value = wp_unslash( $_GET[ $key ] ?? 0 );
        return is_scalar( $value ) ? absint( $value ) : 0;
    }

    public static function enqueue_assets() {
        if ( is_post_type_archive( self::POST_TYPE ) || is_singular( self::POST_TYPE ) ) {
            self::enqueue_public_style();
            return;
        }
        if ( ! is_singular() ) return;
        $post = get_queried_object();
        if ( ! $post || ! isset( $post->ID ) ) return;
        $content = (string) $post->post_content . ' ' . (string) get_post_meta( $post->ID, '_elementor_data', true );
        if ( strpos( $content, 'bos_property_' ) !== false ) self::enqueue_public_style();
    }
}

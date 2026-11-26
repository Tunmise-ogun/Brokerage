<?php
namespace SKELSTEM\Leads;

/** Safe public read API for published property listings. */
class Properties_REST {
    public function register_routes() {
        register_rest_route( SKELSTEM_REST_NS, '/properties', [
            'methods' => 'GET', 'callback' => [ $this, 'list_properties' ], 'permission_callback' => '__return_true',
        ] );
        register_rest_route( SKELSTEM_REST_NS, '/properties/(?P<id>\d+)', [
            'methods' => 'GET', 'callback' => [ $this, 'get_property' ], 'permission_callback' => '__return_true',
        ] );
    }

    public function list_properties( $request ) {
        $statuses = [ 'available' ];
        if ( self::bool_param( $request, 'include_under_offer' ) ) $statuses[] = 'under_offer';
        $meta = [ 'relation' => 'AND', [ 'relation' => 'OR',
            [ 'key' => 'skelstem_property_availability', 'value' => $statuses, 'compare' => 'IN' ],
            [ 'key' => 'skelstem_property_availability', 'compare' => 'NOT EXISTS' ],
        ] ];
        $purpose = self::text_param( $request, 'purpose', true );
        $type = self::text_param( $request, 'type', true );
        $currency = strtoupper( self::text_param( $request, 'currency', true ) );
        $price_period = self::text_param( $request, 'price_period', true );
        $city = self::text_param( $request, 'city' );
        if ( isset( Property_Catalog::purposes()[ $purpose ] ) ) $meta[] = [ 'key' => 'skelstem_property_purpose', 'value' => $purpose ];
        if ( isset( Property_Catalog::types()[ $type ] ) ) $meta[] = [ 'key' => 'skelstem_property_property_type', 'value' => $type ];
        if ( isset( Property_Catalog::currencies()[ $currency ] ) ) $meta[] = [ 'key' => 'skelstem_property_currency', 'value' => $currency ];
        if ( in_array( $price_period, [ 'week', 'month', 'year' ], true ) ) $meta[] = [ 'relation' => 'AND',
            [ 'key' => 'skelstem_property_purpose', 'value' => [ 'rent', 'lease' ], 'compare' => 'IN' ],
            [ 'key' => 'skelstem_property_price_period', 'value' => $price_period ],
        ];
        if ( $city !== '' ) $meta[] = [ 'relation' => 'OR', [ 'key' => 'skelstem_property_city', 'value' => $city, 'compare' => 'LIKE' ], [ 'key' => 'skelstem_property_area', 'value' => $city, 'compare' => 'LIKE' ] ];
        $min = self::int_param( $request, 'min_price' );
        $max = self::int_param( $request, 'max_price' );
        $beds = self::int_param( $request, 'bedrooms' );
        if ( $min ) $meta[] = [ 'key' => 'skelstem_property_price', 'value' => $min, 'compare' => '>=', 'type' => 'NUMERIC' ];
        if ( $max ) $meta[] = [ 'key' => 'skelstem_property_price', 'value' => $max, 'compare' => '<=', 'type' => 'NUMERIC' ];
        if ( $beds ) $meta[] = [ 'key' => 'skelstem_property_bedrooms', 'value' => $beds, 'compare' => '>=', 'type' => 'NUMERIC' ];
        $page = max( 1, self::int_param( $request, 'page', 1 ) );
        $per_page = min( 100, max( 1, self::int_param( $request, 'per_page', 12 ) ) );
        $query = new \WP_Query( [
            'post_type' => Property_Catalog::POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => $per_page,
            'paged' => $page, 's' => self::text_param( $request, 'search' ), 'meta_query' => $meta,
            'orderby' => 'date', 'order' => 'DESC',
        ] );
        $items = array_map( [ $this, 'format_property' ], $query->posts );
        return rest_ensure_response( [ 'items' => $items, 'total' => (int) $query->found_posts, 'total_pages' => (int) $query->max_num_pages ] );
    }

    public function get_property( $request ) {
        $post = get_post( absint( $request['id'] ) );
        if ( ! $post || ! Property_Catalog::is_public( $post->ID ) ) {
            return new \WP_Error( 'bos_property_not_found', __( 'Property not found.', 'skelstem' ), [ 'status' => 404 ] );
        }
        return rest_ensure_response( $this->format_property( $post ) );
    }

    public function format_property( $post ) {
        $id = (int) $post->ID;
        $gallery = Property_Catalog::meta( $id, 'gallery_ids' );
        $gallery_urls = [];
        foreach ( $gallery as $attachment_id ) {
            $url = wp_get_attachment_image_url( $attachment_id, 'large' );
            if ( $url ) $gallery_urls[] = $url;
        }
        $public_address = (bool) Property_Catalog::meta( $id, 'public_address' );
        return [
            'id' => $id, 'title' => get_the_title( $id ), 'description' => apply_filters( 'the_content', $post->post_content ),
            'excerpt' => get_the_excerpt( $post ), 'url' => get_permalink( $id ),
            'image' => get_the_post_thumbnail_url( $id, 'large' ) ?: '', 'gallery' => $gallery_urls,
            'video_url' => Property_Catalog::meta( $id, 'video_url' ),
            'price' => Property_Catalog::meta( $id, 'price' ), 'currency' => Property_Catalog::meta( $id, 'currency' ),
            'price_period' => Property_Catalog::meta( $id, 'price_period' ), 'price_label' => Property_Catalog::price_label( $id ),
            'purpose' => Property_Catalog::meta( $id, 'purpose' ), 'property_type' => Property_Catalog::meta( $id, 'property_type' ),
            'availability' => Property_Catalog::meta( $id, 'availability' ), 'area' => Property_Catalog::meta( $id, 'area' ),
            'city' => Property_Catalog::meta( $id, 'city' ), 'state' => Property_Catalog::meta( $id, 'state' ), 'country' => Property_Catalog::meta( $id, 'country' ),
            'address' => $public_address ? get_post_meta( $id, 'skelstem_property_address', true ) : '',
            'bedrooms' => (int) Property_Catalog::meta( $id, 'bedrooms' ), 'bathrooms' => (int) Property_Catalog::meta( $id, 'bathrooms' ),
            'toilets' => (int) Property_Catalog::meta( $id, 'toilets' ), 'parking' => (int) Property_Catalog::meta( $id, 'parking' ),
            'floor_area' => Property_Catalog::meta( $id, 'floor_area' ), 'area_unit' => Property_Catalog::meta( $id, 'area_unit' ),
            'inquiry_url' => get_permalink( $id ) . '#property-enquiry',
        ];
    }

    private static function text_param( $request, $key, $as_key = false ) {
        $value = $request->get_param( $key );
        if ( ! is_scalar( $value ) ) return '';
        return $as_key ? sanitize_key( (string) $value ) : sanitize_text_field( (string) $value );
    }

    private static function int_param( $request, $key, $default = 0 ) {
        $value = $request->get_param( $key );
        return is_scalar( $value ) ? absint( $value ) : absint( $default );
    }

    private static function bool_param( $request, $key ) {
        $value = $request->get_param( $key );
        return is_scalar( $value ) ? rest_sanitize_boolean( $value ) : false;
    }
}

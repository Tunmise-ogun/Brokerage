<?php
namespace SKELSTEM\Leads;

/** Opt-in fictional listings for previewing the public catalogue and workflow. */
class Property_Demo_Data {
    const META_KEY = '_bos_demo_property_key';

    public static function is_complete() {
        $ids = get_posts( [
            'post_type' => Property_Catalog::POST_TYPE,
            'post_status' => 'any',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_query' => [ [ 'key' => self::META_KEY, 'compare' => 'EXISTS' ] ],
        ] );
        $keys = [];
        foreach ( $ids as $id ) $keys[ get_post_meta( $id, self::META_KEY, true ) ] = true;
        return count( array_intersect_key( self::properties(), $keys ) ) === count( self::properties() );
    }

    public static function seed() {
        $existing = get_posts( [
            'post_type' => Property_Catalog::POST_TYPE,
            'post_status' => 'any',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'meta_query' => [ [ 'key' => self::META_KEY, 'compare' => 'EXISTS' ] ],
        ] );
        $existing_keys = [];
        foreach ( $existing as $id ) $existing_keys[ get_post_meta( $id, self::META_KEY, true ) ] = true;

        $created = 0;
        $errors = 0;
        foreach ( self::properties() as $key => $property ) {
            if ( isset( $existing_keys[ $key ] ) ) continue;
            $post_id = wp_insert_post( [
                'post_type' => Property_Catalog::POST_TYPE,
                'post_status' => 'draft',
                'post_title' => 'DEMO: ' . $property['title'],
                'post_excerpt' => 'SAMPLE LISTING — fictional details for LocalWP testing only; not a real property offer.',
                'post_content' => $property['description'] . "\n\nSAMPLE LISTING — fictional details for LocalWP testing only; not a real property offer.",
                'post_author' => get_current_user_id(),
                'comment_status' => 'closed',
                'ping_status' => 'closed',
            ], true );
            if ( is_wp_error( $post_id ) ) {
                $errors++;
                continue;
            }

            update_post_meta( $post_id, self::META_KEY, $key );
            foreach ( Property_Catalog::meta_fields() as $field => $schema ) {
                $value = $property[ $field ] ?? $schema['default'];
                update_post_meta( $post_id, 'skelstem_property_' . $field, Property_Catalog::sanitize_meta_value( $value, 'skelstem_property_' . $field ) );
            }
            update_post_meta( $post_id, 'skelstem_property_address', $property['address'] );

            $published = wp_update_post( [ 'ID' => $post_id, 'post_status' => 'publish' ], true );
            if ( is_wp_error( $published ) || ! $published ) {
                wp_delete_post( $post_id, true );
                $errors++;
                continue;
            }
            $created++;
        }

        return [ 'created' => $created, 'errors' => $errors ];
    }

    private static function properties() {
        return [
            'lekki-duplex' => [
                'title' => 'Four-Bedroom Duplex in Lekki Phase 1',
                'description' => 'A spacious family home with an open-plan living area, fitted kitchen, en-suite bedrooms, a small garden, and secure parking. The sample listing is set up for a property enquiry and inspection booking demonstration.',
                'price' => '185000000', 'currency' => 'NGN', 'purpose' => 'sale', 'price_period' => 'month',
                'property_type' => 'duplex', 'availability' => 'available', 'area' => 'Lekki Phase 1', 'city' => 'Lagos', 'state' => 'Lagos', 'country' => 'Nigeria',
                'bedrooms' => 4, 'bathrooms' => 4, 'toilets' => 5, 'parking' => 2, 'floor_area' => '300', 'area_unit' => 'sqm',
                'featured' => true, 'public_address' => false, 'gallery_ids' => [], 'address' => 'DEMO ONLY — fictional address; do not use for directions.',
            ],
            'yaba-apartment' => [
                'title' => 'Two-Bedroom Apartment in Yaba',
                'description' => 'A bright apartment close to local shops and transit, with a compact balcony, fitted kitchen, and shared estate security. Use this rental listing to preview currency, price-period, and bedroom filters.',
                'price' => '3600000', 'currency' => 'NGN', 'purpose' => 'rent', 'price_period' => 'year',
                'property_type' => 'flat', 'availability' => 'available', 'area' => 'Sabo', 'city' => 'Lagos', 'state' => 'Lagos', 'country' => 'Nigeria',
                'bedrooms' => 2, 'bathrooms' => 2, 'toilets' => 2, 'parking' => 1, 'floor_area' => '110', 'area_unit' => 'sqm',
                'featured' => true, 'public_address' => false, 'gallery_ids' => [], 'address' => 'DEMO ONLY — fictional address; do not use for directions.',
            ],
            'gwarinpa-bungalow' => [
                'title' => 'Three-Bedroom Bungalow in Gwarinpa',
                'description' => 'A single-storey home with a family lounge, three bedrooms, a private outdoor area, and room for two cars. The listing is fictional and intended to demonstrate the standard sale enquiry flow.',
                'price' => '98000000', 'currency' => 'NGN', 'purpose' => 'sale', 'price_period' => 'month',
                'property_type' => 'bungalow', 'availability' => 'available', 'area' => 'Gwarinpa', 'city' => 'Abuja', 'state' => 'FCT', 'country' => 'Nigeria',
                'bedrooms' => 3, 'bathrooms' => 3, 'toilets' => 4, 'parking' => 2, 'floor_area' => '220', 'area_unit' => 'sqm',
                'featured' => true, 'public_address' => false, 'gallery_ids' => [], 'address' => 'DEMO ONLY — fictional address; do not use for directions.',
            ],
            'ikeja-commercial-space' => [
                'title' => 'Commercial Office Space in Ikeja GRA',
                'description' => 'A sample office suite with a reception area, several private rooms, and a small meeting space. It is configured as a yearly lease so the public catalogue rent-period filter can be reviewed.',
                'price' => '18000000', 'currency' => 'NGN', 'purpose' => 'lease', 'price_period' => 'year',
                'property_type' => 'commercial', 'availability' => 'available', 'area' => 'Ikeja GRA', 'city' => 'Lagos', 'state' => 'Lagos', 'country' => 'Nigeria',
                'bedrooms' => 0, 'bathrooms' => 2, 'toilets' => 2, 'parking' => 4, 'floor_area' => '250', 'area_unit' => 'sqm',
                'featured' => false, 'public_address' => false, 'gallery_ids' => [], 'address' => 'DEMO ONLY — fictional address; do not use for directions.',
            ],
            'asokoro-detached-home' => [
                'title' => 'Five-Bedroom Detached Home in Asokoro',
                'description' => 'A sample detached residence with a study, family lounge, staff quarters, and a gated parking area. This listing is marked under offer to demonstrate how the public catalogue can show a listing while blocking new inspection bookings.',
                'price' => '320000000', 'currency' => 'NGN', 'purpose' => 'sale', 'price_period' => 'month',
                'property_type' => 'detached', 'availability' => 'under_offer', 'area' => 'Asokoro', 'city' => 'Abuja', 'state' => 'FCT', 'country' => 'Nigeria',
                'bedrooms' => 5, 'bathrooms' => 5, 'toilets' => 6, 'parking' => 3, 'floor_area' => '480', 'area_unit' => 'sqm',
                'featured' => false, 'public_address' => false, 'gallery_ids' => [], 'address' => 'DEMO ONLY — fictional address; do not use for directions.',
            ],
        ];
    }
}

<?php
namespace SKELSTEM\Leads;

class Activities {
    const CPT = 'skelstem_activity';

    public static function types() {
        return [
            'call'      => 'Call',
            'whatsapp'  => 'WhatsApp',
            'email'     => 'Email',
            'in_person' => 'In person',
            'other'     => 'Other',
            'system'    => 'System',
        ];
    }

    public static function contact_types() {
        return [ 'call', 'whatsapp', 'email', 'in_person' ];
    }

    public static function outcomes() {
        return [
            'reached'        => 'Reached / spoke',
            'no_answer'      => 'No answer',
            'busy'           => 'Busy / voicemail',
            'callback'       => 'Callback requested',
            'not_interested' => 'Not interested',
            'other'          => 'Other',
        ];
    }

    public function register() {
        register_post_type( self::CPT, [
            'public'       => false,
            'show_ui'      => false,
            'show_in_rest' => false,
            'supports'     => [ 'title' ],
            'rewrite'      => false,
        ] );
    }

    public static function log( $lead_id, $type, $note = '', $outcome = '', $user_id = null ) {
        if ( null === $user_id ) $user_id = get_current_user_id();
        $type    = array_key_exists( $type, self::types() ) ? $type : 'other';

        $id = wp_insert_post( [
            'post_type'   => self::CPT,
            'post_status' => 'publish',
            'post_title'  => $type . ' - lead ' . (int) $lead_id,
            'post_author' => (int) $user_id,
        ], true );
        if ( is_wp_error( $id ) ) return $id;

        update_post_meta( $id, 'skelstem_act_lead_id', (int) $lead_id );
        update_post_meta( $id, 'skelstem_act_type', $type );
        update_post_meta( $id, 'skelstem_act_note', sanitize_textarea_field( $note ) );
        update_post_meta( $id, 'skelstem_act_outcome', sanitize_text_field( $outcome ) );
        update_post_meta( $lead_id, 'skelstem_lead_last_activity_at', current_time( 'mysql' ) );
        return $id;
    }

    public static function for_lead( $lead_id, $limit = 50 ) {
        $q = new \WP_Query( [
            'post_type'      => self::CPT,
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'meta_query'     => [ [ 'key' => 'skelstem_act_lead_id', 'value' => (int) $lead_id ] ],
        ] );
        $out = [];
        foreach ( $q->posts as $p ) {
            $u = get_userdata( $p->post_author );
            $out[] = [
                'id'         => $p->ID,
                'user_id'    => (int) $p->post_author,
                'type'       => get_post_meta( $p->ID, 'skelstem_act_type', true ),
                'note'       => get_post_meta( $p->ID, 'skelstem_act_note', true ),
                'outcome'    => get_post_meta( $p->ID, 'skelstem_act_outcome', true ),
                'user'       => $u ? $u->display_name : 'System',
                'created_at' => $p->post_date,
            ];
        }
        return $out;
    }
}

<?php
namespace SKELSTEM\Notifications;

use SKELSTEM\Leads\Leads_Meta;
use SKELSTEM\Leads\Lead_View_Page;
use SKELSTEM\Leads\Leads_Service;

class Emails {

    public static function html_type() { return 'text/html'; }

    public static function send( $to, $subject, $body_html ) {
        $site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        add_filter( 'wp_mail_content_type', [ self::class, 'html_type' ] );
        $ok = wp_mail( $to, '[' . $site . '] ' . $subject, self::wrap( $subject, $body_html, $site ) );
        remove_filter( 'wp_mail_content_type', [ self::class, 'html_type' ] );
        return $ok;
    }

    public static function wrap( $title, $body, $site ) {
        return '<!doctype html><html><body style="margin:0;padding:0;background:#f4f5f7;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1d2327">'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="padding:24px 0"><tr><td align="center">'
            . '<table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;border-radius:10px;overflow:hidden;border:1px solid #e2e4e7">'
            . '<tr><td style="background:#1d2327;color:#fff;padding:16px 24px;font-weight:600;font-size:15px">' . esc_html( $site ) . ' &middot; Brokerage OS</td></tr>'
            . '<tr><td style="padding:24px"><h2 style="margin:0 0 14px;font-size:18px">' . esc_html( $title ) . '</h2>' . $body . '</td></tr>'
            . '<tr><td style="padding:14px 24px;color:#646970;font-size:12px;border-top:1px solid #f0f0f1">Sent by SKELSTEM Brokerage OS. Times shown in the site timezone (' . esc_html( wp_timezone_string() ) . ').</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    public static function button( $url, $label ) {
        return '<p style="margin:18px 0 0"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:#2271b1;color:#fff;text-decoration:none;padding:10px 18px;border-radius:6px;font-weight:600">' . esc_html( $label ) . '</a></p>';
    }

    public static function lead_card( $lead_id, $intro = '' ) {
        $m      = Leads_Meta::get_all( $lead_id );
        $stages = Leads_Service::stages();
        $property_id = absint( $m['property_id'] ?? 0 );
        $property = $property_id ? get_post( $property_id ) : null;
        $property_value = 'No specific property';
        if ( $property && $property->post_status === 'publish' ) {
            $property_value = '<a href="' . esc_url( get_permalink( $property_id ) ) . '">' . esc_html( $property->post_title ) . '</a>';
        }
        $rows   = [
            'Name'    => get_the_title( $lead_id ),
            'Phone'   => $m['phone'] ? '<a href="tel:' . esc_attr( $m['phone'] ) . '">' . esc_html( $m['phone'] ) . '</a>' : '—',
            'Email'   => $m['email'] ? esc_html( $m['email'] ) : '—',
            'Property' => $property_value,
            'Source'  => esc_html( \SKELSTEM\Leads\Leads_Service::source_label( $m['source'] ) ),
            'Stage'   => esc_html( $stages[ $m['status'] ] ?? ( $m['status'] ?: 'New' ) ),
            'Message' => $m['message'] ? nl2br( esc_html( wp_trim_words( $m['message'], 60 ) ) ) : '—',
        ];
        $html = $intro ? '<p>' . esc_html( $intro ) . '</p>' : '';
        $html .= '<table cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:14px">';
        foreach ( $rows as $k => $v ) {
            $html .= '<tr><td style="padding:7px 0;color:#646970;width:90px;vertical-align:top;border-bottom:1px solid #f0f0f1">' . esc_html( $k ) . '</td><td style="padding:7px 0;border-bottom:1px solid #f0f0f1">' . $v . '</td></tr>';
        }
        $html .= '</table>' . self::button( Lead_View_Page::url( $lead_id ), 'Open lead' );
        return $html;
    }
}

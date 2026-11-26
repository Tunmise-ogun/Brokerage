<?php
namespace SKELSTEM\Core;

class Conflict {
    /**
     * Field-level conflict detection.
     *
     * @param array $base   What the client had loaded (field => value).
     * @param array $yours  What the client wants to save (field => value).
     * @param array $server Current server values (field => value).
     * @return array { conflicts: [ {field, base, yours, server} ], safe: [ field => value ] }
     *
     * A field is a conflict only if ANOTHER user changed it (server != base)
     * AND your value differs from the server. Otherwise it's safe to apply.
     */
    public static function detect( $base, $yours, $server ) {
        $conflicts = [];
        $safe      = [];
        foreach ( $yours as $field => $mine ) {
            $srv      = (string) ( $server[ $field ] ?? '' );
            $has_base = array_key_exists( $field, $base );
            $bse      = $has_base ? (string) $base[ $field ] : null;

            $server_changed = $has_base ? ( $srv !== $bse ) : ( $srv !== (string) $mine );

            if ( $server_changed && $srv !== (string) $mine ) {
                $conflicts[] = [ 'field' => $field, 'base' => $bse, 'yours' => $mine, 'server' => $srv ];
            } else {
                $safe[ $field ] = $mine;
            }
        }
        return [ 'conflicts' => $conflicts, 'safe' => $safe ];
    }
}
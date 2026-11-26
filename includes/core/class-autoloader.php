<?php
namespace SKELSTEM\Core;

class Autoloader {
    public static function register() {
        spl_autoload_register( [ self::class, 'load' ] );
    }

    public static function load( $class ) {
        if ( strpos( $class, 'SKELSTEM\\' ) !== 0 ) {
            return;
        }
        $relative = substr( $class, strlen( 'SKELSTEM\\' ) );
        $parts    = explode( '\\', $relative );
        $file     = array_pop( $parts );
        $file     = 'class-' . strtolower( str_replace( '_', '-', $file ) ) . '.php';

        $subdir = '';
        if ( ! empty( $parts ) ) {
            $subdir = strtolower( $parts[0] ) . '/';
        }

        $dirs = [
            SKELSTEM_PLUGIN_DIR . 'includes/core/',
            SKELSTEM_PLUGIN_DIR . 'includes/' . $subdir,
        ];

        foreach ( $dirs as $dir ) {
            $path = $dir . $file;
            if ( file_exists( $path ) ) {
                require_once $path;
                return;
            }
        }
    }
}
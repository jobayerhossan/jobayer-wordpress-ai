<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class JAI_Abilities {
    private static function error( $code, $message, $status = 403 ) {
        return new WP_Error( $code, $message, array( 'status' => $status ) );
    }
    private static function available() {
        return function_exists( 'wp_get_abilities' ) && function_exists( 'wp_get_ability' );
    }
    private static function exposed( $ability ) {
        $meta = $ability->get_meta();
        return true === ( $meta['mcp']['public'] ?? false ) || true === ( $meta['show_in_rest'] ?? false );
    }
    private static function describe( $ability ) {
        return array(
            'name' => $ability->get_name(),
            'label' => $ability->get_label(),
            'description' => $ability->get_description(),
            'category' => $ability->get_category(),
            'input_schema' => $ability->get_input_schema(),
            'output_schema' => $ability->get_output_schema(),
            'annotations' => $ability->get_meta()['annotations'] ?? array(),
        );
    }
    private static function find( $name ) {
        if ( ! self::available() ) {
            return self::error( 'jai_abilities_unavailable', 'WordPress Abilities API is unavailable.', 501 );
        }
        if ( ! is_string( $name ) || ! preg_match( '~^[a-z0-9-]+/[a-z0-9-]+$~D', $name ) ) {
            return self::error( 'jai_invalid_ability', 'Invalid ability name.', 400 );
        }
        $ability = wp_get_ability( $name );
        return $ability && self::exposed( $ability ) ? $ability : self::error( 'jai_ability_not_found', 'Exposed ability not found.', 404 );
    }
    public static function listing() {
        if ( ! self::available() ) {
            return self::error( 'jai_abilities_unavailable', 'WordPress Abilities API is unavailable.', 501 );
        }
        $items = array();
        foreach ( wp_get_abilities() as $ability ) {
            if ( self::exposed( $ability ) ) { $items[] = self::describe( $ability ); }
        }
        return rest_ensure_response( array( 'abilities' => $items, 'execution_enabled' => (bool) get_option( 'jai_abilities_user' ) ) );
    }
    public static function info( $name ) {
        $ability = self::find( $name );
        return is_wp_error( $ability ) ? $ability : rest_ensure_response( self::describe( $ability ) );
    }
    public static function execute( $params ) {
        $ability = self::find( $params['ability_name'] ?? '' );
        if ( is_wp_error( $ability ) ) { return $ability; }
        $user_id = (int) get_option( 'jai_abilities_user', 0 );
        if ( ! $user_id || ! get_userdata( $user_id ) || ! user_can( $user_id, 'manage_options' ) ) {
            return self::error( 'jai_abilities_disabled', 'Enable ability execution in Tools > Jobayer AI Agent first.' );
        }
        $annotations = $ability->get_meta()['annotations'] ?? array();
        if ( ( true !== ( $annotations['readonly'] ?? false ) || true === ( $annotations['destructive'] ?? false ) ) && true !== ( $params['confirmed'] ?? false ) ) {
            return self::error( 'jai_confirmation_required', 'Explicit confirmation is required.' );
        }
        $previous = get_current_user_id();
        try {
            wp_set_current_user( $user_id );
            $result = $ability->execute( $params['input'] ?? null );
            return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'result' => $result ) );
        } finally {
            wp_set_current_user( $previous );
        }
    }
}

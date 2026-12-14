<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Bounded validation for owner-approved custom extension packages. Never execute archive code. */
class JAI_Extension_Zip {
    const MAX_DOWNLOAD = 20 * 1024 * 1024;
    const MAX_UNPACKED = 64 * 1024 * 1024;
    const MAX_ENTRY = 16 * 1024 * 1024;
    const MAX_ENTRIES = 4000;

    private static function error( $code, $message, $status = 400 ) {
        return new WP_Error( $code, $message, array( 'status' => $status ) );
    }

    public static function valid_source( $url ) {
        if ( ! is_string( $url ) || strlen( $url ) > 8192 || preg_match( '/[\x00-\x20\x7f]/', $url ) ) { return false; }
        $parts = wp_parse_url( $url );
        return is_array( $parts ) && 'https' === ( $parts['scheme'] ?? '' ) && ! empty( $parts['host'] ) &&
            ! isset( $parts['user'], $parts['pass'] ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) &&
            ! isset( $parts['port'] ) && ! isset( $parts['fragment'] ) && wp_http_validate_url( $url );
    }

    public static function download( $url ) {
        if ( ! self::valid_source( $url ) ) {
            return self::error( 'jai_zip_bad_source', 'A safe HTTPS URL without credentials, custom port or fragment is required.' );
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $tmp = wp_tempnam( 'jai-extension.zip' );
        if ( ! $tmp ) { return self::error( 'jai_zip_temp_failed', 'Could not allocate a temporary file.', 500 ); }
        // No redirects: the MCP server separately checks the exact source host.
        $response = wp_safe_remote_get( $url, array(
            'timeout' => 20, 'redirection' => 0, 'stream' => true, 'filename' => $tmp,
            'limit_response_size' => self::MAX_DOWNLOAD + 1, 'sslverify' => true,
        ) );
        clearstatcache( true, $tmp );
        $size = @filesize( $tmp );
        if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ||
            false === $size || $size < 1 || $size > self::MAX_DOWNLOAD ) {
            @unlink( $tmp );
            return self::error( 'jai_zip_download_failed', 'Package download failed, was redirected, or exceeded 20 MiB.', 502 );
        }
        return $tmp;
    }

    public static function safe_entry( $name, $slug ) {
        if ( ! is_string( $name ) || strlen( $name ) > 512 || ! preg_match( '~^[A-Za-z0-9_./ -]+$~D', $name ) ||
            false !== strpos( $name, '//' ) || 0 !== strpos( $name, $slug . '/' ) ) { return false; }
        $parts = explode( '/', rtrim( $name, '/' ) );
        foreach ( $parts as $part ) {
            if ( '' === $part || '.' === $part[0] || preg_match( '/[ .]$/D', $part ) ||
                preg_match( '/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i', $part ) ||
                in_array( strtolower( $part ), array( 'web.config', 'php.ini', 'user.ini' ), true ) ) { return false; }
        }
        return ! preg_match( '/\.(?:phtml|pht|phar|php[0-9]+|phps|cgi|fcgi|shtml|asp|aspx|jsp)(?:\/)?$/iD', $name );
    }

    private static function header( $text, $name ) {
        $text = substr( str_replace( "\r", "\n", $text ), 0, 8192 );
        return preg_match( '/^[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':[ \t]*(.+)$/mi', $text, $match )
            ? trim( preg_replace( '/\s*(?:\*\/|\?>).*$/', '', $match[1] ) ) : '';
    }

    public static function inspect( $path, $kind, $slug ) {
        if ( ! class_exists( 'ZipArchive' ) || ! function_exists( 'token_get_all' ) || ! defined( 'TOKEN_PARSE' ) ) {
            return self::error( 'jai_zip_validation_unavailable', 'ZipArchive and PHP tokenizer are required.', 503 );
        }
        $size = @filesize( $path );
        if ( false === $size || $size < 1 || $size > self::MAX_DOWNLOAD ) {
            return self::error( 'jai_zip_size', 'Invalid or oversized ZIP.');
        }
        $zip = new ZipArchive();
        if ( true !== $zip->open( $path, ZipArchive::CHECKCONS | ZipArchive::RDONLY ) ) {
            return self::error( 'jai_zip_invalid', 'Invalid ZIP archive.');
        }
        try {
            if ( $zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES ) {
                return self::error( 'jai_zip_entries', 'ZIP entry count exceeds the allowed limit.');
            }
            $seen = array();
            $directories = array();
            $files = array();
            $bytes = 0;
            $php_count = 0;
            $headers = array();
            $theme = array();
            for ( $i = 0; $i < $zip->numFiles; $i++ ) {
                $stat = $zip->statIndex( $i, ZipArchive::FL_UNCHANGED );
                $name = $stat['name'] ?? '';
                if ( ! self::safe_entry( $name, $slug ) ) {
                    return self::error( 'jai_zip_path', 'ZIP must have exactly the approved slug as its root and contain only safe file paths.');
                }
                $key = strtolower( rtrim( $name, '/' ) );
                if ( isset( $seen[$key] ) ) { return self::error( 'jai_zip_duplicate', 'Duplicate or case-colliding ZIP entries.'); }
                $seen[$key] = true;
                $directory = '/' === substr( $name, -1 );
                $opsys = 0; $attrs = 0;
                if ( ! $zip->getExternalAttributesIndex( $i, $opsys, $attrs ) ) {
                    return self::error( 'jai_zip_attributes', 'ZIP entry attributes could not be validated.' );
                }
                // Unix archive attributes may encode links, devices or other special files.
                $mode = ( $attrs >> 16 ) & 0170000;
                if ( ! in_array( $mode, array( 0, $directory ? 0040000 : 0100000 ), true ) ||
                    ( ! $directory && 0 !== ( $attrs & 0x10 ) ) || ( $stat['encryption_method'] ?? 0 ) !== 0 ) {
                    return self::error( 'jai_zip_special_entry', 'Symlink, special file, encrypted entry or inconsistent directory metadata.' );
                }
                $length = $stat['size'] ?? -1;
                if ( $length < 0 || $length > self::MAX_ENTRY || $length > self::MAX_UNPACKED - $bytes ||
                    ( $directory && 0 !== $length ) ) {
                    return self::error( 'jai_zip_expanded_size', 'ZIP expanded file or total size exceeds the allowed limit.' );
                }
                if ( $directory ) { $directories[$key] = true; continue; }
                $files[$key] = true;
                $bytes += $length;
                $data = $zip->getFromIndex( $i, $length + 1, ZipArchive::FL_UNCHANGED );
                if ( false === $data || strlen( $data ) !== $length ||
                    strtolower( hash( 'crc32b', $data ) ) !== sprintf( '%08x', $stat['crc'] & 0xffffffff ) ) {
                    return self::error( 'jai_zip_integrity', 'ZIP content is unreadable or failed integrity verification.' );
                }
                if ( preg_match( '/\.php$/iD', $name ) ) {
                    try { token_get_all( $data, TOKEN_PARSE ); }
                    catch ( Throwable $e ) { return self::error( 'jai_zip_php_syntax', 'PHP syntax validation failed in ' . $name . '.', 422 ); }
                    $php_count++;
                    if ( 'plugin' === $kind && 1 === substr_count( $name, '/' ) ) {
                        $label = self::header( $data, 'Plugin Name' );
                        if ( '' !== $label ) {
                            $headers[] = array( 'entry' => $name, 'name' => $label, 'version' => self::header( $data, 'Version' ) );
                        }
                    }
                }
                if ( 'theme' === $kind && $name === $slug . '/style.css' ) {
                    $theme = array( 'entry' => $name, 'name' => self::header( $data, 'Theme Name' ),
                        'version' => self::header( $data, 'Version' ), 'parent' => self::header( $data, 'Template' ) );
                }
                unset( $data );
            }
            foreach ( array_keys( $files + $directories ) as $entry ) {
                $parent = dirname( $entry );
                while ( '.' !== $parent ) {
                    if ( isset( $files[$parent] ) ) {
                        return self::error( 'jai_zip_path_collision', 'A ZIP file collides with a directory.' );
                    }
                    $parent = dirname( $parent );
                }
            }
            if ( 'plugin' === $kind ) {
                if ( 1 !== count( $headers ) ) {
                    return self::error( 'jai_zip_plugin_header', 'ZIP must contain exactly one root-level PHP plugin header.' );
                }
                $details = $headers[0];
            } else {
                if ( empty( $theme['name'] ) || ( empty( $theme['parent'] ) &&
                    ! isset( $files[$slug . '/index.php'] ) && ! isset( $files[$slug . '/templates/index.html'] ) ) ) {
                    return self::error( 'jai_zip_theme_header', 'Theme requires root style.css with Theme Name, plus an index template or parent theme.' );
                }
                $details = $theme;
            }
            $hash = hash_file( 'sha256', $path );
            if ( false === $hash ) { return self::error( 'jai_zip_hash_failed', 'Could not hash ZIP.', 500 ); }
            return array(
                'type' => $kind, 'slug' => $slug, 'sha256' => $hash, 'compressed_bytes' => $size,
                'unpacked_bytes' => $bytes, 'entries' => $zip->numFiles, 'php_files_checked' => $php_count,
                'details' => $details, 'validation' => 'archive_integrity_and_php_tokenizer_only',
            );
        } finally {
            $zip->close();
        }
    }
}

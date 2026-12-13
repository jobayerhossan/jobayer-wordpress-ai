<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Inactive-extension file transactions; no database migration or activation. */
class JAI_Extension_Updates {
    const LOCK = 'jai_custom_extension';

    private static function error( $code, $message, $status = 409, $extra = array() ) {
        return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) );
    }

    public static function missing_hash() { return hash( 'sha256', 'jai-extension-missing-v1' ); }

    public static function revision_hash( $snapshot ) {
        sort( $snapshot['directories'], SORT_STRING );
        ksort( $snapshot['files'], SORT_STRING );
        return hash( 'sha256', wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
    }

    private static function valid_hash( $hash ) {
        return is_string( $hash ) && preg_match( '/^[a-f0-9]{64}$/D', $hash );
    }

    private static function valid_id( $id ) {
        return is_string( $id ) && preg_match( '/^[0-9]{8}-[0-9]{6}-[a-z0-9]{8}$/D', $id );
    }

    public static function mark_after( $id, $hash, $rolled_back = false ) {
        if ( ! self::valid_id( $id ) || ! self::valid_hash( $hash ) ) {
            return self::error( 'jai_extension_backup_id', 'Invalid backup identifier or revision.' );
        }
        $file = JAI_BACKUP_DIR . '/' . $id . '/meta.json';
        $meta = json_decode( (string) @file_get_contents( $file ), true );
        if ( ! is_array( $meta ) || 'extension_files' !== ( $meta['resource_type'] ?? '' ) ) {
            return self::error( 'jai_extension_backup_meta', 'Extension backup metadata unavailable.', 500, array( 'backup_id' => $id ) );
        }
        $meta['extension_revision_after'] = $hash;
        if ( $rolled_back ) {
            $meta['rolled_back'] = true;
            $meta['rolled_back_at'] = gmdate( 'c' );
        }
        $json = wp_json_encode( $meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
        $tmp = @tempnam( dirname( $file ), 'meta-' );
        if ( ! $tmp || false === @file_put_contents( $tmp, $json, LOCK_EX ) || ! @rename( $tmp, $file ) ||
            (string) @file_get_contents( $file ) !== $json ) {
            if ( $tmp ) { @unlink( $tmp ); }
            return self::error( 'jai_extension_backup_meta', 'Could not verify extension backup metadata.', 500, array( 'backup_id' => $id ) );
        }
        return true;
    }

    private static function gate( $kind, $slug, $confirmed, $custom = false ) {
        $valid = JAI_Extensions::valid_kind( $kind );
        if ( is_wp_error( $valid ) ) { return $valid; }
        $valid = JAI_Extensions::valid_slug( $slug );
        if ( is_wp_error( $valid ) ) { return $valid; }
        $gate = JAI_Extensions::check_write_access( $kind, $confirmed, $kind . '_update' );
        if ( is_wp_error( $gate ) ) { return $gate; }
        if ( ! JAI_Extensions::update_enabled() ) {
            return self::error( 'jai_extension_update_disabled', 'Separate site update/rollback opt-in is required.', 403 );
        }
        if ( $custom ) {
            $gate = JAI_Extensions::custom_zip_gate( $kind, $slug, $confirmed );
            if ( is_wp_error( $gate ) ) { return $gate; }
        }
        return true;
    }

    private static function target( $kind, $slug, $allow_missing = false, $relative_hint = '' ) {
        JAI_Extensions::load_installer_files( $kind );
        $relative = $slug;
        $active = false;
        $version = '';
        $exists = false;
        $entry = '';
        if ( 'plugin' === $kind ) {
            $file = JAI_Extensions::plugin_file( $slug );
            if ( is_wp_error( $file ) ) { return $file; }
            $entry = $file ?: $relative_hint;
            if ( JAI_Extensions::protected_plugin( $file ?: $slug . '/placeholder.php', plugin_basename( JAI_AGENT_FILE ) ) ||
                JAI_Extensions::protected_plugin( $slug . '.php', plugin_basename( JAI_AGENT_FILE ) ) ) {
                return self::error( 'jai_agent_self_management', 'MCP connectors cannot be replaced or restored remotely.', 403 );
            }
            $root = WP_PLUGIN_DIR;
            if ( $file ) {
                $relative = '.' === dirname( $file ) ? $file : dirname( $file );
                $active = is_plugin_active( $file );
                $version = (string) ( get_plugins()[$file]['Version'] ?? '' );
                $exists = true;
            } elseif ( $relative_hint === $slug . '.php' ) {
                $relative = $relative_hint;
            }
            // Also guard stale active-plugin entries, including a missing extension that
            // would be loaded automatically if restored, and declared active dependents.
            foreach ( (array) get_option( 'active_plugins', array() ) as $active_file ) {
                if ( dirname( $active_file ) === $slug || $active_file === $slug . '.php' ) {
                    $active = true;
                }
            }
            foreach ( get_plugins() as $other => $data ) {
                if ( $other !== $file && is_plugin_active( $other ) &&
                    in_array( $slug, JAI_Extensions::dependency_slugs( $data['RequiresPlugins'] ?? '' ), true ) ) {
                    $active = true;
                }
            }
            // A missing target must not collide with another file or directory of the same slug.
            if ( ! $exists && ( file_exists( $root . '/' . $slug ) || is_link( $root . '/' . $slug ) ||
                file_exists( $root . '/' . $slug . '.php' ) || is_link( $root . '/' . $slug . '.php' ) ) ) {
                return self::error( 'jai_extension_unsafe_path', 'Unrecognized existing plugin destination.' );
            }
        } else {
            $theme = wp_get_theme( $slug );
            $root = get_theme_root( $slug );
            if ( realpath( $root ) !== realpath( get_theme_root() ) ) {
                return self::error( 'jai_extension_destination', 'Only the default theme root supports file rollback.' );
            }
            $exists = $theme->exists();
            $active = in_array( $slug, array( get_stylesheet(), get_template() ), true );
            $version = $exists ? (string) $theme->get( 'Version' ) : '';
            $entry = $slug . '/style.css';
            if ( ! $exists && ( file_exists( $root . '/' . $slug ) || is_link( $root . '/' . $slug ) ) ) {
                return self::error( 'jai_extension_unsafe_path', 'Unrecognized existing theme destination.' );
            }
        }
        if ( ! is_dir( $root ) || is_link( $root ) || ( ! $exists && ! $allow_missing ) ||
            ( $relative_hint && $relative_hint !== $relative ) ) {
            return self::error( 'jai_extension_destination', 'Expected extension destination is missing or has changed.' );
        }
        return compact( 'root', 'relative', 'active', 'version', 'exists', 'entry' );
    }

    private static function current( $kind, $target ) {
        if ( ! $target['exists'] ) { return self::missing_hash(); }
        $snapshot = JAI_Extensions::snapshot_extension( $kind, $target['relative'], $target['root'] );
        return is_wp_error( $snapshot ) ? $snapshot : self::revision_hash( $snapshot );
    }

    public static function revision( $kind, $slug ) {
        $valid = JAI_Extensions::valid_kind( $kind );
        if ( is_wp_error( $valid ) ) { return $valid; }
        $valid = JAI_Extensions::valid_slug( $slug );
        if ( is_wp_error( $valid ) ) { return $valid; }
        $target = self::target( $kind, $slug, true );
        if ( is_wp_error( $target ) ) { return $target; }
        $hash = self::current( $kind, $target );
        if ( is_wp_error( $hash ) ) { return $hash; }
        return rest_ensure_response( array( 'type' => $kind, 'slug' => $slug, 'installed' => $target['exists'],
            'active_or_required' => $target['active'], 'version' => $target['version'], 'revision_hash' => $hash,
            'update_enabled' => JAI_Extensions::update_enabled() ) );
    }

    private static function source( $kind, $slug, $mode, $url, $target ) {
        if ( 'custom' === $mode ) { return array( 'url' => $url, 'version' => '' ); }
        if ( 'official' !== $mode || $url ) { return self::error( 'jai_extension_update_source', 'Invalid update source.', 400 ); }
        $details = JAI_Extensions::api_details( $kind, $slug );
        if ( is_wp_error( $details ) ) { return $details; }
        if ( ! $target['version'] || ! $details['version'] || ! version_compare( $details['version'], $target['version'], '>' ) ) {
            return self::error( 'jai_extension_no_update', 'No newer official directory version found.' );
        }
        // Require WordPress's own update inventory to identify the same official package.
        $updates = get_site_transient( 'plugin' === $kind ? 'update_plugins' : 'update_themes' );
        $key = 'plugin' === $kind ? $target['entry'] : $slug;
        $item = (array) ( $updates->response[$key] ?? array() );
        if ( ( $item['new_version'] ?? '' ) !== $details['version'] || ( $item['package'] ?? '' ) !== $details['source'] ) {
            return self::error( 'jai_extension_update_inventory', 'WordPress update inventory does not match the official directory package. Refresh updates in WordPress first.' );
        }
        return array( 'url' => $details['source'], 'version' => $details['version'] );
    }

    private static function package( $tmp, $kind, $slug, $source, $target ) {
        $details = JAI_Extension_Zip::inspect( $tmp, $kind, $slug );
        if ( is_wp_error( $details ) ) { return $details; }
        if ( $details['unpacked_bytes'] > JAI_Extensions::MAX_BACKUP_BYTES ) {
            return self::error( 'jai_extension_backup_limit', 'Replacement exceeds the 16 MiB reversible file limit.' );
        }
        if ( $source['version'] && $source['version'] !== $details['details']['version'] ) {
            return self::error( 'jai_extension_version_mismatch', 'Official package version differs from the update inventory.' );
        }
        if ( $target['relative'] !== $slug || $details['details']['entry'] !== $target['entry'] ) {
            return self::error( 'jai_extension_entry_changed', 'Replacement requires the same directory and primary plugin/theme entry.' );
        }
        if ( 'theme' === $kind && ! empty( $details['details']['parent'] ) ) {
            $parent = $details['details']['parent'];
            if ( is_wp_error( JAI_Extensions::valid_slug( $parent ) ) || $parent === $slug || ! wp_get_theme( $parent )->exists() ) {
                return self::error( 'jai_zip_parent_missing', 'Replacement requires an installed, valid parent theme.' );
            }
        }
        return $details;
    }

    public static function preview( $kind, $slug, $mode, $url ) {
        $gate = self::gate( $kind, $slug, true, 'custom' === $mode );
        if ( is_wp_error( $gate ) ) { return $gate; }
        $target = self::target( $kind, $slug );
        if ( is_wp_error( $target ) ) { return $target; }
        $revision = self::current( $kind, $target );
        if ( is_wp_error( $revision ) ) { return $revision; }
        $source = self::source( $kind, $slug, $mode, $url, $target );
        if ( is_wp_error( $source ) ) { return $source; }
        $tmp = JAI_Extension_Zip::download( $source['url'] );
        if ( is_wp_error( $tmp ) ) { return $tmp; }
        try {
            $details = self::package( $tmp, $kind, $slug, $source, $target );
            if ( is_wp_error( $details ) ) { return $details; }
            return rest_ensure_response( array_merge( $details, array( 'source_mode' => $mode,
                'current_version' => $target['version'], 'current_revision_hash' => $revision,
                'can_replace' => ! $target['active'], 'active_or_required' => $target['active'], 'would_change_site' => false ) ) );
        } finally { @unlink( $tmp ); }
    }

    public static function safe_snapshot_path( $name, $relative ) {
        if ( ! is_string( $name ) || strlen( $name ) > 1024 || preg_match( '/[\x00-\x1f\x7f\\\\:]/', $name ) ||
            ( $name !== $relative && 0 !== strpos( $name, $relative . '/' ) ) ) { return false; }
        foreach ( explode( '/', $name ) as $part ) {
            if ( '' === $part || '.' === $part || '..' === $part ) { return false; }
        }
        return true;
    }

    private static function zip_snapshot( $tmp, $kind, $slug ) {
        $zip = new ZipArchive();
        if ( true !== $zip->open( $tmp, ZipArchive::RDONLY ) ) { return self::error( 'jai_zip_invalid', 'Cannot reopen validated ZIP.' ); }
        $files = array(); $dirs = array();
        try {
            for ( $i = 0; $i < $zip->numFiles; $i++ ) {
                $name = $zip->getNameIndex( $i );
                if ( ! JAI_Extension_Zip::safe_entry( $name, $slug ) ) { return self::error( 'jai_zip_path', 'Invalid package path.' ); }
                if ( '/' === substr( $name, -1 ) ) {
                    $dir = rtrim( $name, '/' );
                    if ( $dir !== $slug ) { $dirs[$dir] = true; }
                } else {
                    $data = $zip->getFromIndex( $i );
                    if ( false === $data ) { return self::error( 'jai_zip_integrity', 'Cannot read validated package.' ); }
                    $files[$name] = base64_encode( $data );
                }
                $parent = dirname( rtrim( $name, '/' ) );
                while ( $parent !== $slug && '.' !== $parent ) { $dirs[$parent] = true; $parent = dirname( $parent ); }
            }
            $dirs = array_keys( $dirs ); sort( $dirs, SORT_STRING ); ksort( $files, SORT_STRING );
            if ( count( $dirs ) + count( $files ) > JAI_Extensions::MAX_BACKUP_FILES ) {
                return self::error( 'jai_extension_backup_limit', 'Expanded package has too many entries to restore.' );
            }
            return array( 'kind' => $kind, 'relative' => $slug, 'directories' => $dirs, 'files' => $files );
        } finally { $zip->close(); }
    }

    private static function remove_tree( $path ) {
        if ( is_link( $path ) || is_file( $path ) ) { return @unlink( $path ); }
        if ( ! is_dir( $path ) ) { return true; }
        foreach ( new FilesystemIterator( $path, FilesystemIterator::SKIP_DOTS ) as $entry ) {
            if ( ! self::remove_tree( $entry->getPathname() ) ) { return false; }
        }
        return @rmdir( $path );
    }

    private static function stage( $root ) {
        $tmp = realpath( sys_get_temp_dir() );
        $base = realpath( $root );
        $doc = realpath( ABSPATH );
        $a = $tmp ? @stat( $tmp ) : false; $b = $base ? @stat( $base ) : false;
        if ( ! $tmp || ! $base || ! $doc || $tmp === $doc || 0 === strpos( $tmp, $doc . DIRECTORY_SEPARATOR ) ||
            ! $a || ! $b || $a['dev'] !== $b['dev'] ) {
            return self::error( 'jai_extension_stage_unavailable', 'A private system temporary directory on the same filesystem is required for reversible replacement.' );
        }
        $path = $tmp . '/jai-extension-' . bin2hex( random_bytes( 16 ) );
        return @mkdir( $path, 0700 ) ? $path : self::error( 'jai_extension_stage_unavailable', 'Cannot create private staging directory.' );
    }

    private static function materialize( $snapshot, $stage ) {
        $relative = $snapshot['relative'];
        $files = $snapshot['files']; $dirs = $snapshot['directories'];
        if ( ! is_array( $files ) || ! is_array( $dirs ) || ! count( $files ) ||
            count( $files ) + count( $dirs ) > JAI_Extensions::MAX_BACKUP_FILES ) { return false; }
        $total = 0;
        foreach ( $dirs as $dir ) {
            if ( ! self::safe_snapshot_path( $dir, $relative ) ) { return false; }
            $path = $stage . '/' . $dir;
            if ( ! is_dir( $path ) && ! @mkdir( $path, 0755, true ) ) { return false; }
        }
        foreach ( $files as $name => $encoded ) {
            if ( ! self::safe_snapshot_path( $name, $relative ) || ! is_string( $encoded ) ) { return false; }
            $data = base64_decode( $encoded, true );
            if ( false === $data || strlen( $data ) > JAI_Extensions::MAX_BACKUP_BYTES - $total ) { return false; }
            $total += strlen( $data );
            $path = $stage . '/' . $name;
            if ( ! is_dir( dirname( $path ) ) && ! @mkdir( dirname( $path ), 0755, true ) ) { return false; }
            if ( file_exists( $path ) || false === @file_put_contents( $path, $data, LOCK_EX ) ) { return false; }
            @chmod( $path, 0644 );
        }
        return true;
    }

    private static function clear_caches() {
        wp_clean_plugins_cache( true );
        wp_clean_themes_cache( true );
    }

    /** Stage and verify both trees, then swap by rename. Restore old tree if immediate verification fails. */
    private static function swap( $kind, $slug, $target, $snapshot, $expected, $backup_id ) {
        $stage = self::stage( $target['root'] );
        if ( is_wp_error( $stage ) ) { return $stage; }
        $relative = $target['relative']; $dest = $target['root'] . '/' . $relative;
        $new_root = $stage . '/new';
        $new = $new_root . '/' . $relative; $old = $stage . '/previous-tree';
        $moved = false; $installed = false; $keep_stage = false;
        try {
            if ( ! @mkdir( $new_root, 0700 ) || ! self::materialize( $snapshot, $new_root ) ) { return self::error( 'jai_extension_stage_failed', 'Could not materialize replacement files.' ); }
            $staged = JAI_Extensions::snapshot_extension( $kind, $relative, $new_root );
            $new_hash = self::revision_hash( $snapshot );
            if ( is_wp_error( $staged ) || self::revision_hash( $staged ) !== $new_hash ) {
                return self::error( 'jai_extension_stage_failed', 'Staged files did not match the verified snapshot.' );
            }
            $fresh = self::target( $kind, $slug, true, $relative );
            if ( is_wp_error( $fresh ) || $fresh['active'] || self::current( $kind, $fresh ) !== $expected ) {
                return self::error( 'jai_extension_revision_conflict', 'Extension changed or is active; inspect again.' );
            }
            if ( $backup_id ) {
                $mark = self::mark_after( $backup_id, $new_hash );
                if ( is_wp_error( $mark ) ) { return $mark; }
            }
            if ( $fresh['exists'] ) {
                if ( ! @rename( $dest, $old ) ) { return self::error( 'jai_extension_swap_failed', 'Could not move current extension to temporary recovery location.' ); }
                $moved = true;
            }
            if ( ! @rename( $new, $dest ) ) { throw new RuntimeException( 'Could not move verified replacement into place.' ); }
            $installed = true;
            self::clear_caches();
            $result = self::target( $kind, $slug, false, $relative );
            if ( is_wp_error( $result ) || $result['active'] || self::current( $kind, $result ) !== $new_hash ) {
                throw new RuntimeException( 'Replacement did not verify against the staged files.' );
            }
            return array( 'revision_hash' => $new_hash, 'version' => $result['version'], 'active' => false, 'backup_id' => $backup_id );
        } catch ( Throwable $e ) {
            $recovered = true;
            if ( $installed && ! @rename( $dest, $stage . '/failed-tree' ) ) { $recovered = false; }
            if ( $moved && ( ! $recovered || ! @rename( $old, $dest ) ) ) { $recovered = false; }
            self::clear_caches();
            $recovery = self::target( $kind, $slug, true, $relative );
            if ( is_wp_error( $recovery ) || self::current( $kind, $recovery ) !== $expected ) { $recovered = false; }
            $keep_stage = ! $recovered;
            return self::error( 'jai_extension_swap_failed', $recovered ? 'Replacement failed; previous file state verified restored.' :
                'Replacement failed and file recovery could not be verified. Stop and recover manually from the encrypted backup.', 500,
                array( 'backup_id' => $backup_id, 'recovered' => $recovered ) );
        } finally {
            if ( ! $keep_stage ) { try { self::remove_tree( $stage ); } catch ( Throwable $ignored ) {} }
        }
    }

    public static function replace( $kind, $slug, $mode, $url, $expected_hash, $expected_revision, $confirmed ) {
        $gate = self::gate( $kind, $slug, $confirmed, 'custom' === $mode );
        if ( is_wp_error( $gate ) ) { return $gate; }
        if ( ! self::valid_hash( $expected_hash ) || ! self::valid_hash( $expected_revision ) ) {
            return self::error( 'jai_extension_expected_hash', 'Both preview package and installed revision SHA-256 are required.', 400 );
        }
        $target = self::target( $kind, $slug );
        if ( is_wp_error( $target ) ) { return $target; }
        if ( $target['active'] ) { return self::error( 'jai_extension_active', 'Deactivate plugin or switch away from this theme and its children first.' ); }
        if ( self::current( $kind, $target ) !== $expected_revision ) { return self::error( 'jai_extension_revision_conflict', 'Installed files changed; inspect again.' ); }
        if ( 'direct' !== get_filesystem_method( array(), $target['root'] ) || ! WP_Filesystem() ||
            ! WP_Upgrader::create_lock( self::LOCK, 120 ) ) { return self::error( 'jai_extension_lock', 'Direct filesystem access and exclusive connector lock are required.' ); }
        $tmp = null;
        try {
            $source = self::source( $kind, $slug, $mode, $url, $target );
            if ( is_wp_error( $source ) ) { return $source; }
            $tmp = JAI_Extension_Zip::download( $source['url'] );
            if ( is_wp_error( $tmp ) ) { return $tmp; }
            if ( hash_file( 'sha256', $tmp ) !== $expected_hash ) { return self::error( 'jai_zip_hash_mismatch', 'Package bytes changed; inspect again.' ); }
            $details = self::package( $tmp, $kind, $slug, $source, $target );
            if ( is_wp_error( $details ) ) { return $details; }
            $snapshot = self::zip_snapshot( $tmp, $kind, $slug );
            if ( is_wp_error( $snapshot ) ) { return $snapshot; }
            $backup = JAI_Extensions::backup_extension( $kind, $target['relative'], $target['root'], 'extension_replace' );
            if ( is_wp_error( $backup ) ) { return $backup; }
            $saved = JAI_Backups::get_payload( $backup['change_id'], 'extension_files' );
            if ( is_wp_error( $saved ) || self::revision_hash( $saved['payload'] ) !== $expected_revision ) {
                return self::error( 'jai_extension_revision_conflict', 'Verified backup does not match approved revision.' );
            }
            $result = self::swap( $kind, $slug, $target, $snapshot, $expected_revision, $backup['change_id'] );
            if ( is_wp_error( $result ) ) { return $result; }
            return rest_ensure_response( array_merge( $result, array( 'type' => $kind, 'slug' => $slug, 'replaced' => true,
                'previous_version' => $target['version'], 'package_sha256' => $expected_hash, 'backup_scope' => 'files_only' ) ) );
        } finally {
            if ( is_string( $tmp ) ) { @unlink( $tmp ); }
            WP_Upgrader::release_lock( self::LOCK );
        }
    }

    public static function rollback( $kind, $slug, $id, $expected_revision, $confirmed ) {
        $gate = self::gate( $kind, $slug, $confirmed );
        if ( is_wp_error( $gate ) ) { return $gate; }
        if ( ! self::valid_id( $id ) || ! self::valid_hash( $expected_revision ) ) { return self::error( 'jai_extension_backup_id', 'Exact backup ID and current revision are required.', 400 ); }
        $saved = JAI_Backups::get_payload( $id, 'extension_files' );
        if ( is_wp_error( $saved ) ) { return $saved; }
        $meta = $saved['meta']; $snapshot = $saved['payload']; $relative = $snapshot['relative'] ?? '';
        if ( ! empty( $meta['rolled_back'] ) || ( $meta['extension_revision_after'] ?? '' ) !== $expected_revision ||
            ( $snapshot['kind'] ?? '' ) !== $kind || ! in_array( $relative, 'plugin' === $kind ? array( $slug, $slug . '.php' ) : array( $slug ), true ) ) {
            return self::error( 'jai_extension_rollback_conflict', 'Backup is consumed, unverified, belongs to another extension, or current revision is not its recorded post-change revision.' );
        }
        $target = self::target( $kind, $slug, true, $relative );
        if ( is_wp_error( $target ) ) { return $target; }
        if ( $target['active'] || self::current( $kind, $target ) !== $expected_revision ) { return self::error( 'jai_extension_revision_conflict', 'Current files changed or extension is active.' ); }
        if ( 'direct' !== get_filesystem_method( array(), $target['root'] ) || ! WP_Filesystem() ||
            ! WP_Upgrader::create_lock( self::LOCK, 120 ) ) { return self::error( 'jai_extension_lock', 'Direct filesystem access and exclusive connector lock required.' ); }
        try {
            $undo = null;
            if ( $target['exists'] ) {
                $backup = JAI_Extensions::backup_extension( $kind, $relative, $target['root'], 'extension_rollback' );
                if ( is_wp_error( $backup ) ) { return $backup; }
                $undo = $backup['change_id'];
                $verified = JAI_Backups::get_payload( $undo, 'extension_files' );
                if ( is_wp_error( $verified ) || self::revision_hash( $verified['payload'] ) !== $expected_revision ) {
                    return self::error( 'jai_extension_revision_conflict', 'Current rollback safety backup does not match approved revision.' );
                }
            }
            $result = self::swap( $kind, $slug, $target, $snapshot, $expected_revision, $undo );
            if ( is_wp_error( $result ) ) { return $result; }
            $marked = self::mark_after( $id, $expected_revision, true );
            if ( is_wp_error( $marked ) ) { return $marked; }
            return rest_ensure_response( array_merge( $result, array( 'type' => $kind, 'slug' => $slug, 'restored' => true,
                'restored_backup_id' => $id, 'backup_scope' => 'files_only' ) ) );
        } finally { WP_Upgrader::release_lock( self::LOCK ); }
    }
}

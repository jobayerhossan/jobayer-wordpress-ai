<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Site-owner opt-in for narrowly scoped plugin/theme management.
 * The REST permission callback also requires a fresh HMAC signature.
 *
 * Custom packages require an independent opt-in and validated SHA-256. No updates here.
 */
class JAI_Extensions {
    const OPTION = 'jai_extension_management_enabled';
    const MAX_ITEMS = 250;
    const REMOVAL_OPTION = 'jai_extension_removal_enabled';
    const ZIP_OPTION = 'jai_extension_zip_enabled';
    const UPDATE_OPTION = 'jai_extension_update_enabled';
    const MAX_BACKUP_BYTES = 16 * 1024 * 1024;
    const MAX_BACKUP_FILES = 4000;

    public static function removal_enabled() {
        return self::enabled() && 'yes' === get_option( self::REMOVAL_OPTION, 'no' );
    }

    public static function zip_enabled() {
        return self::enabled() && 'yes' === get_option( self::ZIP_OPTION, 'no' );
    }

    public static function update_enabled() {
        return self::enabled() && 'yes' === get_option( self::UPDATE_OPTION, 'no' );
    }

    public static function protected_plugin( $file, $agent_file ) {
        $dir = dirname( $file );
        return $file === $agent_file ||
            ( '.' !== dirname( $agent_file ) && $dir === dirname( $agent_file ) ) ||
            in_array( $dir, array( 'onemcp', 'onemcp-pro', 'jobayer-ai-agent', 'jobayer-wordpress-ai', 'jobayer-wordpress-ai-main' ), true ) ||
            in_array( $file, array( 'onemcp.php', 'onemcp-pro.php', 'jobayer-ai-agent.php' ), true );
    }

    public static function dependency_slugs( $header ) {
        return array_filter( array_map( 'trim', explode( ',', (string) $header ) ) );
    }


    public static function enabled() {
        return 'yes' === get_option( self::OPTION, 'no' );
    }

    public static function valid_slug( $slug ) {
        if ( ! is_string( $slug ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,99}$/D', $slug ) ) {
            return new WP_Error( 'jai_bad_extension_slug', 'Use the exact WordPress.org slug: lowercase letters, numbers and hyphens only.', array( 'status' => 400 ) );
        }
        return $slug;
    }

    public static function valid_kind( $kind ) {
        if ( 'plugin' !== $kind && 'theme' !== $kind ) {
            return new WP_Error( 'jai_bad_extension_kind', 'Extension type must be plugin or theme.', array( 'status' => 400 ) );
        }
        return $kind;
    }

    public static function load_installer_files( $kind ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        if ( 'plugin' === $kind ) {
            require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        } else {
            require_once ABSPATH . 'wp-admin/includes/theme.php';
            require_once ABSPATH . 'wp-admin/includes/theme-install.php';
        }
    }

    public static function check_write_access( $kind, $confirmed, $operation ) {
        if ( true !== $confirmed ) {
            return new WP_Error( 'jai_extension_confirmation_required', 'Explicit confirmation of this site and extension is required.', array( 'status' => 403 ) );
        }
        if ( ! self::enabled() ) {
            return new WP_Error( 'jai_extension_management_disabled', 'Extension management is disabled on this site. A WordPress administrator must enable it under Tools > Jobayer AI Agent.', array( 'status' => 403 ) );
        }
        if ( is_multisite() ) {
            return new WP_Error( 'jai_extension_multisite_unsupported', 'Remote extension management is disabled on multisite installations.', array( 'status' => 403 ) );
        }
        if ( ! wp_is_file_mod_allowed( $operation ) ) {
            return new WP_Error( 'jai_extension_file_mods_disabled', 'WordPress does not allow this extension operation (DISALLOW_FILE_MODS or file-mod policy).', array( 'status' => 403 ) );
        }
        return true;
    }

    public static function plugin_file( $slug ) {
        self::load_installer_files( 'plugin' );
        $found = array();
        foreach ( get_plugins() as $file => $data ) {
            if ( dirname( $file ) === $slug || $file === $slug . '.php' ) {
                $found[] = $file;
            }
        }
        if ( count( $found ) > 1 ) {
            return new WP_Error( 'jai_ambiguous_plugin', 'More than one plugin entry matches this directory. Activate it manually in WordPress.', array( 'status' => 409 ) );
        }
        return count( $found ) ? $found[0] : '';
    }

    private static function official_package( $link, $kind, $slug ) {
        $parts = is_string( $link ) ? wp_parse_url( $link ) : false;
        if ( ! is_array( $parts ) || ( $parts['scheme'] ?? '' ) !== 'https' ||
            strtolower( $parts['host'] ?? '' ) !== 'downloads.wordpress.org' ||
            isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ||
            isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
            return new WP_Error( 'jai_nonofficial_extension_source', 'Only packages from the official WordPress.org download host are supported.', array( 'status' => 400 ) );
        }
        $path = (string) ( $parts['path'] ?? '' );
        if ( ! preg_match( '~^/' . preg_quote( $kind, '~' ) . '/' . preg_quote( $slug, '~' ) . '(?:\.[a-zA-Z0-9._-]+)?\.zip$~D', $path ) ) {
            return new WP_Error( 'jai_nonofficial_extension_source', 'WordPress.org returned an unexpected package path. Installation refused.', array( 'status' => 400 ) );
        }
        return $link;
    }

    public static function api_details( $kind, $slug ) {
        self::load_installer_files( $kind );
        if ( 'plugin' === $kind ) {
            $api = plugins_api( 'plugin_information', array( 'slug' => $slug, 'fields' => array( 'sections' => false ) ) );
        } else {
            $api = themes_api( 'theme_information', array( 'slug' => $slug ) );
        }
        if ( is_wp_error( $api ) || ! is_object( $api ) ) {
            return new WP_Error( 'jai_extension_not_found', 'Could not resolve this slug in the WordPress.org directory.', array( 'status' => 404 ) );
        }
        if ( empty( $api->slug ) || $slug !== $api->slug ) {
            return new WP_Error( 'jai_extension_slug_mismatch', 'WordPress.org returned a different slug; installation refused.', array( 'status' => 400 ) );
        }
        $source = self::official_package( $api->download_link ?? '', $kind, $slug );
        if ( is_wp_error( $source ) ) { return $source; }

        return array(
            'name' => sanitize_text_field( $api->name ?? $slug ),
            'version' => sanitize_text_field( $api->version ?? '' ),
            'requires' => sanitize_text_field( $api->requires ?? '' ),
            'requires_php' => sanitize_text_field( $api->requires_php ?? '' ),
            'source' => $source,
        );
    }

    public static function status() {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugin_updates = get_site_transient( 'update_plugins' );
        $theme_updates = get_site_transient( 'update_themes' );
        $installed_plugins = array();
        foreach ( get_plugins() as $file => $plugin ) {
            $installed_plugins[] = array(
                'slug' => '.' === dirname( $file ) ? basename( $file, '.php' ) : dirname( $file ),
                'file' => $file,
                'name' => sanitize_text_field( $plugin['Name'] ?? '' ),
                'version' => sanitize_text_field( $plugin['Version'] ?? '' ),
                'active' => is_plugin_active( $file ),
                'protected' => self::protected_plugin( $file, plugin_basename( JAI_AGENT_FILE ) ),
                'requires_plugins' => array_values( self::dependency_slugs( $plugin['RequiresPlugins'] ?? '' ) ),
                'available_update' => $plugin_updates->response[$file]->new_version ?? null,
            );
        }
        $installed_themes = array();
        $active_theme = get_stylesheet();
        foreach ( wp_get_themes() as $slug => $theme ) {
            $installed_themes[] = array(
                'slug' => $slug,
                'name' => $theme->get( 'Name' ),
                'version' => $theme->get( 'Version' ),
                'active' => $active_theme === $slug,
                'parent' => $theme->get( 'Template' ),
                'available_update' => $theme_updates->response[$slug]['new_version'] ?? null,
            );
        }
        return rest_ensure_response( array(
            'site_url' => site_url(),
            'enabled_by_site_admin' => self::enabled(),
            'removal_enabled_by_site_admin' => self::removal_enabled(),
            'custom_zip_enabled_by_site_admin' => self::zip_enabled(),
            'update_enabled_by_site_admin' => self::update_enabled(),
            'multisite_supported' => ! is_multisite(),
            'plugins' => array_slice( $installed_plugins, 0, self::MAX_ITEMS ),
            'themes' => array_slice( $installed_themes, 0, self::MAX_ITEMS ),
            'capabilities' => array(
                'wordpress_org_install' => true,
                'activate_installed' => true,
                'delete' => true,
                'deactivate' => true,
                'update' => true,
                'rollback' => true,
                'custom_zip' => true,
                'custom_url' => false,
            ),
        ) );
    }

    public static function inspect( $kind, $slug ) {
        $type = self::valid_kind( $kind );
        if ( is_wp_error( $type ) ) { return $type; }
        $slug = self::valid_slug( $slug );
        if ( is_wp_error( $slug ) ) { return $slug; }
        $info = self::api_details( $kind, $slug );
        if ( is_wp_error( $info ) ) { return $info; }
        unset( $info['source'] );

        if ( 'plugin' === $kind ) {
            $file = self::plugin_file( $slug );
            if ( is_wp_error( $file ) ) { return $file; }
            $installed = '' !== $file;
            $active = $installed && is_plugin_active( $file );
        } else {
            $theme = wp_get_theme( $slug );
            $installed = $theme->exists();
            $active = $installed && get_stylesheet() === $slug;
        }

        return rest_ensure_response( array(
            'site_url' => site_url(), 'type' => $kind, 'slug' => $slug,
            'official_directory' => 'wordpress.org', 'details' => $info,
            'installed' => $installed, 'active' => $active,
            'management_enabled' => self::enabled(),
            'would_change_site' => false,
        ) );
    }

    private static function activate_installed( $kind, $slug ) {
        if ( 'plugin' === $kind ) {
            $file = self::plugin_file( $slug );
            if ( is_wp_error( $file ) ) { return $file; }
            if ( '' === $file ) {
                return new WP_Error( 'jai_extension_not_installed', 'Plugin must be installed before activation.', array( 'status' => 404 ) );
            }
            if ( is_plugin_active( $file ) ) {
                return array( 'changed' => false, 'active' => true, 'file' => $file );
            }
            $error = activate_plugin( $file );
            if ( is_wp_error( $error ) ) { return $error; }
            if ( ! is_plugin_active( $file ) ) {
                return new WP_Error( 'jai_extension_activate_failed', 'WordPress did not activate the plugin.', array( 'status' => 500 ) );
            }
            return array( 'changed' => true, 'active' => true, 'file' => $file );
        }

        $theme = wp_get_theme( $slug );
        if ( ! $theme->exists() || $theme->errors() ) {
            return new WP_Error( 'jai_extension_not_installed', 'Theme is missing, incomplete or invalid.', array( 'status' => 404 ) );
        }
        if ( get_stylesheet() === $slug ) {
            return array( 'changed' => false, 'active' => true );
        }
        switch_theme( $slug );
        if ( get_stylesheet() !== $slug ) {
            return new WP_Error( 'jai_extension_activate_failed', 'WordPress did not switch to the requested theme.', array( 'status' => 500 ) );
        }
        return array( 'changed' => true, 'active' => true );
    }

    public static function activate( $kind, $slug, $confirmed ) {
        $type = self::valid_kind( $kind );
        if ( is_wp_error( $type ) ) { return $type; }
        $slug = self::valid_slug( $slug );
        if ( is_wp_error( $slug ) ) { return $slug; }
        $gate = self::check_write_access( $kind, $confirmed, 'plugin' === $kind ? 'plugin_activate' : 'theme_activate' );
        if ( is_wp_error( $gate ) ) { return $gate; }

        if ( 'plugin' === $kind && 'jobayer-ai-agent' === $slug ) {
            return new WP_Error( 'jai_agent_self_management', 'Manage Jobayer AI Agent from its own WordPress Updates screen.', array( 'status' => 403 ) );
        }
        $activation = self::activate_installed( $kind, $slug );
        if ( is_wp_error( $activation ) ) { return $activation; }
        return rest_ensure_response( array_merge( array(
            'site_url' => site_url(), 'type' => $kind, 'slug' => $slug,
        ), $activation ) );
    }

    private static function removal_gate( $kind, $confirmed, $operation ) {
        $gate = self::check_write_access( $kind, $confirmed, $operation );
        if ( is_wp_error( $gate ) ) { return $gate; }
        if ( ! self::removal_enabled() ) {
            return new WP_Error( 'jai_extension_removal_disabled', 'Separate site administrator opt-in for removal is required.', array( 'status' => 403 ) );
        }
        return true;
    }

    private static function removable_plugin( $slug, $deactivate ) {
        $file = self::plugin_file( $slug );
        if ( is_wp_error( $file ) ) { return $file; }
        if ( '' === $file ) {
            return new WP_Error( 'jai_extension_not_installed', 'Plugin is not installed.', array( 'status' => 404 ) );
        }
        if ( self::protected_plugin( $file, plugin_basename( JAI_AGENT_FILE ) ) ) {
            return new WP_Error( 'jai_agent_self_management', 'MCP connectors are protected from remote removal.', array( 'status' => 403 ) );
        }
        foreach ( get_plugins() as $other => $data ) {
            if ( $file === $other || ( $deactivate && ! is_plugin_active( $other ) ) ) { continue; }
            if ( in_array( $slug, self::dependency_slugs( $data['RequiresPlugins'] ?? '' ), true ) ) {
                return new WP_Error( 'jai_extension_dependency', 'Another plugin declares this dependency: ' . $other, array( 'status' => 409 ) );
            }
        }
        return $file;
    }

    public static function deactivate( $slug, $confirmed ) {
        $slug = self::valid_slug( $slug );
        if ( is_wp_error( $slug ) ) { return $slug; }
        $gate = self::removal_gate( 'plugin', $confirmed, 'plugin_deactivate' );
        if ( is_wp_error( $gate ) ) { return $gate; }
        $file = self::removable_plugin( $slug, true );
        if ( is_wp_error( $file ) ) { return $file; }
        if ( ! is_plugin_active( $file ) ) {
            return rest_ensure_response( array( 'file' => $file, 'active' => false, 'changed' => false ) );
        }
        $backup = JAI_Backups::create_payload( 'extension_state', 0, array( 'file' => $file, 'active' => true ), 'extension_deactivate' );
        if ( is_wp_error( $backup ) ) { return $backup; }
        $verified = JAI_Backups::get_payload( $backup['change_id'], 'extension_state' );
        if ( is_wp_error( $verified ) ) { return $verified; }
        if ( $verified['payload'] !== array( 'file' => $file, 'active' => true ) ) {
            return new WP_Error( 'jai_extension_backup_mismatch', 'Activation state backup did not verify.', array( 'status' => 500 ) );
        }
        // Native deactivation may execute third-party hooks. No automatic retry.
        deactivate_plugins( $file, false, false );
        if ( is_plugin_active( $file ) ) {
            return new WP_Error( 'jai_extension_deactivate_failed', 'Plugin remains active; inspect before retrying.', array( 'status' => 502 ) );
        }
        return rest_ensure_response( array( 'file' => $file, 'active' => false, 'changed' => true, 'backup_id' => $backup['change_id'] ) );
    }

    public static function snapshot_extension( $kind, $relative, $root ) {
        $base = realpath( $root );
        $target = $root . '/' . $relative;
        $real = realpath( $target );
        if ( ! $base || ! $real || is_link( $target ) || $real !== $base . DIRECTORY_SEPARATOR . $relative ) {
            return new WP_Error( 'jai_extension_unsafe_path', 'Extension path is unsafe or symlinked.', array( 'status' => 409 ) );
        }
        $files = array();
        $dirs = array();
        $bytes = 0;
        try {
            $items = is_dir( $real ) ? new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST
            ) : array( new SplFileInfo( $real ) );
            foreach ( $items as $item ) {
                if ( $item->isLink() || ( ! $item->isDir() && ! $item->isFile() ) ) {
                    throw new RuntimeException( 'Symlink or special file in extension.' );
                }
                $path = $item->getPathname();
                $name = substr( $path, strlen( $base ) + 1 );
                if ( count( $dirs ) + count( $files ) >= self::MAX_BACKUP_FILES ) {
                    throw new RuntimeException( 'Extension exceeds bounded backup item limit.' );
                }
                if ( $item->isDir() ) { $dirs[] = $name; continue; }
                $size = $item->getSize();
                if ( $size < 0 || $size > self::MAX_BACKUP_BYTES - $bytes || count( $files ) >= self::MAX_BACKUP_FILES ) {
                    throw new RuntimeException( 'Extension exceeds bounded backup limits.' );
                }
                $contents = file_get_contents( $path, false, null, 0, $size + 1 );
                if ( false === $contents || strlen( $contents ) !== $size ) {
                    throw new RuntimeException( 'Extension changed or file is unreadable.' );
                }
                $bytes += $size;
                $files[$name] = base64_encode( $contents );
            }
        } catch ( Throwable $e ) {
            return new WP_Error( 'jai_extension_backup_failed', $e->getMessage(), array( 'status' => 409 ) );
        }
        if ( ! count( $files ) ) {
            return new WP_Error( 'jai_extension_backup_empty', 'No extension files could be backed up.', array( 'status' => 409 ) );
        }
        sort( $dirs, SORT_STRING );
        ksort( $files, SORT_STRING );
        return array( 'kind' => $kind, 'relative' => $relative, 'directories' => $dirs, 'files' => $files );
    }

    public static function backup_extension( $kind, $relative, $root, $operation = 'extension_delete' ) {
        $payload = self::snapshot_extension( $kind, $relative, $root );
        if ( is_wp_error( $payload ) ) { return $payload; }
        $backup = JAI_Backups::create_payload( 'extension_files', 0, $payload, $operation );
        if ( is_wp_error( $backup ) ) { return $backup; }
        $verified = JAI_Backups::get_payload( $backup['change_id'], 'extension_files' );
        if ( is_wp_error( $verified ) ) { return $verified; }
        if ( $verified['payload'] !== $payload ) {
            return new WP_Error( 'jai_extension_backup_mismatch', 'Encrypted backup did not verify.', array( 'status' => 500 ) );
        }
        return $backup;
    }

    public static function delete( $kind, $slug, $confirmed ) {
        $type = self::valid_kind( $kind );
        if ( is_wp_error( $type ) ) { return $type; }
        $slug = self::valid_slug( $slug );
        if ( is_wp_error( $slug ) ) { return $slug; }
        $gate = self::removal_gate( $kind, $confirmed, 'plugin' === $kind ? 'plugin_delete' : 'theme_delete' );
        if ( is_wp_error( $gate ) ) { return $gate; }
        self::load_installer_files( $kind );
        if ( 'plugin' === $kind ) {
            $file = self::removable_plugin( $slug, false );
            if ( is_wp_error( $file ) ) { return $file; }
            if ( is_plugin_active( $file ) ) {
                return new WP_Error( 'jai_extension_active', 'Deactivate the plugin separately before deleting.', array( 'status' => 409 ) );
            }
            // Do not execute uninstall code: encrypted file backup is not a database backup.
            if ( is_uninstallable_plugin( $file ) ) {
                return new WP_Error( 'jai_extension_uninstall_unsupported', 'Plugin has uninstall code; use WordPress admin after taking a full database backup.', array( 'status' => 409 ) );
            }
            $relative = '.' === dirname( $file ) ? $file : dirname( $file );
            $root = WP_PLUGIN_DIR;
        } else {
            $theme = wp_get_theme( $slug );
            if ( ! $theme->exists() ) {
                return new WP_Error( 'jai_extension_not_installed', 'Theme is not installed.', array( 'status' => 404 ) );
            }
            if ( in_array( $slug, array( get_stylesheet(), get_template() ), true ) ) {
                return new WP_Error( 'jai_extension_active', 'Cannot delete the active theme or its parent.', array( 'status' => 409 ) );
            }
            foreach ( wp_get_themes() as $other => $candidate ) {
                if ( $other !== $slug && $candidate->get( 'Template' ) === $slug ) {
                    return new WP_Error( 'jai_extension_dependency', 'An installed child theme requires this parent: ' . $other, array( 'status' => 409 ) );
                }
            }
            $relative = $slug;
            $root = get_theme_root( $slug );
            if ( realpath( $root ) !== realpath( get_theme_root() ) ) {
                return new WP_Error( 'jai_extension_destination', 'Only the default theme root supports file rollback.', array( 'status' => 409 ) );
            }
        }
        // Only direct filesystem mode: no credential prompts in an authenticated REST call.
        if ( 'direct' !== get_filesystem_method( array(), $root ) || ! WP_Filesystem() ) {
            return new WP_Error( 'jai_extension_filesystem', 'Direct WordPress filesystem access is required.', array( 'status' => 409 ) );
        }
        $backup = self::backup_extension( $kind, $relative, $root );
        if ( is_wp_error( $backup ) ) { return $backup; }
        // Native delete APIs can have third-party hooks; do not retry ambiguous writes.
        $result = 'plugin' === $kind ? delete_plugins( array( $file ) ) : delete_theme( $slug );
        if ( is_wp_error( $result ) || true !== $result || file_exists( $root . '/' . $relative ) ) {
            return new WP_Error( 'jai_extension_delete_failed', 'Deletion not verified; inspect current state before retrying.', array( 'status' => 502, 'backup_id' => $backup['change_id'] ) );
        }
        $marked = JAI_Extension_Updates::mark_after( $backup['change_id'], JAI_Extension_Updates::missing_hash() );
        if ( is_wp_error( $marked ) ) { return $marked; }
        return rest_ensure_response( array( 'type' => $kind, 'slug' => $slug, 'deleted' => true, 'backup_id' => $backup['change_id'], 'backup_scope' => 'files_only', 'revision_hash' => JAI_Extension_Updates::missing_hash() ) );
    }

    public static function custom_zip_gate( $kind, $slug, $confirmed ) {
        $type = self::valid_kind( $kind );
        if ( is_wp_error( $type ) ) { return $type; }
        $slug = self::valid_slug( $slug );
        if ( is_wp_error( $slug ) ) { return $slug; }
        $gate = self::check_write_access( $kind, $confirmed, 'plugin' === $kind ? 'plugin_install' : 'theme_install' );
        if ( is_wp_error( $gate ) ) { return $gate; }
        if ( ! self::zip_enabled() ) {
            return new WP_Error( 'jai_extension_zip_disabled', 'Separate site administrator opt-in for custom ZIP packages is required.', array( 'status' => 403 ) );
        }
        if ( 'plugin' === $kind && self::protected_plugin( $slug . '/placeholder.php', plugin_basename( JAI_AGENT_FILE ) ) ) {
            return new WP_Error( 'jai_agent_self_management', 'Cannot install a package into a protected MCP connector directory.', array( 'status' => 403 ) );
        }
        return true;
    }

    private static function custom_destination( $kind, $slug ) {
        self::load_installer_files( $kind );
        $root = 'plugin' === $kind ? WP_PLUGIN_DIR : get_theme_root();
        $target = $root . '/' . $slug;
        if ( ! is_dir( $root ) || is_link( $root ) || ! is_writable( $root ) ) {
            return new WP_Error( 'jai_zip_destination', 'Extension root is not a writable, non-symlink directory.', array( 'status' => 409 ) );
        }
        if ( file_exists( $target ) || is_link( $target ) ||
            ( 'plugin' === $kind && ( file_exists( $root . '/' . $slug . '.php' ) || is_link( $root . '/' . $slug . '.php' ) ) ) ||
            ( 'theme' === $kind && wp_get_theme( $slug )->exists() ) ) {
            return new WP_Error( 'jai_extension_already_installed', 'Destination already exists. Custom ZIP installation cannot replace files.', array( 'status' => 409 ) );
        }
        if ( 'plugin' === $kind ) {
            $existing = self::plugin_file( $slug );
            if ( is_wp_error( $existing ) ) { return $existing; }
            if ( '' !== $existing ) {
                return new WP_Error( 'jai_extension_already_installed', 'Plugin already exists.', array( 'status' => 409 ) );
            }
        }
        return $root;
    }

    public static function inspect_custom_zip( $kind, $slug, $url ) {
        // Preview downloads into a temporary file only; it does not install or execute code.
        $gate = self::custom_zip_gate( $kind, $slug, true );
        if ( is_wp_error( $gate ) ) { return $gate; }
        $tmp = JAI_Extension_Zip::download( $url );
        if ( is_wp_error( $tmp ) ) { return $tmp; }
        try {
            $details = JAI_Extension_Zip::inspect( $tmp, $kind, $slug );
            if ( is_wp_error( $details ) ) { return $details; }
            $destination = self::custom_destination( $kind, $slug );
            $details['can_install_new'] = ! is_wp_error( $destination );
            $details['destination_status'] = is_wp_error( $destination ) ? $destination->get_error_code() : 'available';
            $details['would_change_site'] = false;
            return rest_ensure_response( $details );
        } finally {
            @unlink( $tmp );
        }
    }

    public static function install_custom_zip( $kind, $slug, $url, $expected_hash, $confirmed ) {
        $gate = self::custom_zip_gate( $kind, $slug, $confirmed );
        if ( is_wp_error( $gate ) ) { return $gate; }
        if ( ! is_string( $expected_hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $expected_hash ) ) {
            return new WP_Error( 'jai_zip_expected_hash', 'A previously inspected SHA-256 is required.', array( 'status' => 400 ) );
        }
        $root = self::custom_destination( $kind, $slug );
        if ( is_wp_error( $root ) ) { return $root; }
        if ( 'direct' !== get_filesystem_method( array(), $root ) || ! WP_Filesystem() ) {
            return new WP_Error( 'jai_extension_filesystem', 'Direct WordPress filesystem access is required.', array( 'status' => 409 ) );
        }
        if ( ! WP_Upgrader::create_lock( 'jai_custom_extension', 120 ) ) {
            return new WP_Error( 'jai_zip_install_locked', 'Another custom extension installation is in progress.', array( 'status' => 409 ) );
        }
        $tmp = null;
        try {
            $tmp = JAI_Extension_Zip::download( $url );
            if ( is_wp_error( $tmp ) ) { return $tmp; }
            $actual_hash = hash_file( 'sha256', $tmp );
            if ( ! is_string( $actual_hash ) || ! hash_equals( $expected_hash, $actual_hash ) ) {
                return new WP_Error( 'jai_zip_hash_mismatch', 'The downloaded ZIP differs from the approved SHA-256; installation refused.', array( 'status' => 409 ) );
            }
            $details = JAI_Extension_Zip::inspect( $tmp, $kind, $slug );
            if ( is_wp_error( $details ) ) { return $details; }
            if ( 'theme' === $kind && ! empty( $details['details']['parent'] ) ) {
                $parent = $details['details']['parent'];
                if ( is_wp_error( self::valid_slug( $parent ) ) || $parent === $slug || ! wp_get_theme( $parent )->exists() ) {
                    return new WP_Error( 'jai_zip_parent_missing', 'Install the valid parent theme separately first.', array( 'status' => 409 ) );
                }
            }
            $root = self::custom_destination( $kind, $slug );
            if ( is_wp_error( $root ) ) { return $root; }
            // Core installer uses the inspected local file, never re-downloads the package.
            // Do not request overwrite or activation.
            $skin = new WP_Ajax_Upgrader_Skin();
            $upgrader = 'plugin' === $kind ? new Plugin_Upgrader( $skin ) : new Theme_Upgrader( $skin );
            $ok = $upgrader->install( $tmp, array( 'overwrite_package' => false ) );
            if ( is_wp_error( $ok ) ) { return $ok; }
            if ( is_wp_error( $skin->result ) ) { return $skin->result; }
            if ( $skin->get_errors()->has_errors() || ! $ok ) {
                return new WP_Error( 'jai_zip_install_failed', 'WordPress installer failed; inspect installed extensions before retrying.', array( 'status' => 502 ) );
            }
            if ( 'plugin' === $kind ) {
                wp_clean_plugins_cache( true );
                $file = self::plugin_file( $slug );
                $installed = ! is_wp_error( $file ) && '' !== $file && $file === $details['details']['entry'];
                $active = $installed && is_plugin_active( $file );
            } else {
                wp_clean_themes_cache( true );
                $theme = wp_get_theme( $slug );
                $installed = $theme->exists() && ! $theme->errors();
                $active = get_stylesheet() === $slug;
            }
            if ( ! $installed || $active ) {
                return new WP_Error( 'jai_zip_install_unverified', 'Expected inactive extension could not be verified. Inspect the site; do not automatically retry.', array( 'status' => 502 ) );
            }
            return rest_ensure_response( array_merge( $details, array( 'installed' => true, 'active' => false, 'site_url' => site_url() ) ) );
        } finally {
            if ( is_string( $tmp ) ) { @unlink( $tmp ); }
            WP_Upgrader::release_lock( 'jai_custom_extension' );
        }
    }

    public static function install( $kind, $slug, $activate, $confirmed ) {
        $type = self::valid_kind( $kind );
        if ( is_wp_error( $type ) ) { return $type; }
        $slug = self::valid_slug( $slug );
        if ( is_wp_error( $slug ) ) { return $slug; }
        $gate = self::check_write_access( $kind, $confirmed, 'plugin' === $kind ? 'plugin_install' : 'theme_install' );
        if ( is_wp_error( $gate ) ) { return $gate; }

        if ( 'plugin' === $kind && 'jobayer-ai-agent' === $slug ) {
            return new WP_Error( 'jai_agent_self_management', 'Use the Agent GitHub updater rather than reinstalling itself.', array( 'status' => 403 ) );
        }
        if ( 'plugin' === $kind ) {
            $file = self::plugin_file( $slug );
            if ( is_wp_error( $file ) ) { return $file; }
            if ( '' !== $file ) {
                return new WP_Error( 'jai_extension_already_installed', 'This plugin is already installed. Use activate_extension if needed.', array( 'status' => 409 ) );
            }
        } else {
            if ( wp_get_theme( $slug )->exists() ) {
                return new WP_Error( 'jai_extension_already_installed', 'This theme is already installed. Use activate_extension if needed.', array( 'status' => 409 ) );
            }
        }

        $info = self::api_details( $kind, $slug );
        if ( is_wp_error( $info ) ) { return $info; }
        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = 'plugin' === $kind ? new Plugin_Upgrader( $skin ) : new Theme_Upgrader( $skin );

        // WordPress's native upgrader handles archive verification and filesystem access.
        // No retries: a timeout may occur AFTER an extension was installed.
        $ok = $upgrader->install( $info['source'] );
        if ( is_wp_error( $ok ) ) { return $ok; }
        if ( is_wp_error( $skin->result ) ) { return $skin->result; }
        if ( $skin->get_errors()->has_errors() || ! $ok ) {
            return new WP_Error( 'jai_extension_install_failed', 'WordPress installer failed. Check filesystem permissions and plugin/theme installation logs before retrying.', array( 'status' => 502 ) );
        }

        if ( 'plugin' === $kind ) {
            wp_clean_plugins_cache( true );
            $file = self::plugin_file( $slug );
            $installed = ! is_wp_error( $file ) && '' !== $file;
        } else {
            wp_clean_themes_cache( true );
            $installed = wp_get_theme( $slug )->exists();
        }
        if ( ! $installed ) {
            return new WP_Error( 'jai_extension_install_unverified', 'The installer returned success but the extension was not detected. Check the WordPress dashboard before retrying.', array( 'status' => 502 ) );
        }
        $activation = array( 'active' => false, 'changed' => false );
        if ( true === $activate ) {
            $activation = self::activate_installed( $kind, $slug );
            if ( is_wp_error( $activation ) ) { return $activation; }
        }
        return rest_ensure_response( array(
            'site_url' => site_url(), 'type' => $kind, 'slug' => $slug,
            'name' => $info['name'], 'version' => $info['version'],
            'installed' => true, 'activation' => $activation,
            'note' => 'Installation is complete; verify active status and site health via site_info.',
        ) );
    }
}

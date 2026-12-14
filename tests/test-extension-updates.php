<?php
// Offline filesystem transaction fixtures. No real WordPress site or network.
$fixture = sys_get_temp_dir() . '/jai-update-test-' . bin2hex( random_bytes( 8 ) );
mkdir( $fixture, 0700 );
mkdir( $fixture . '/wp/wp-admin/includes', 0700, true );
mkdir( $fixture . '/wp/plugins', 0700, true );
foreach ( array( 'plugin.php', 'file.php', 'class-wp-upgrader.php', 'plugin-install.php' ) as $file ) {
    file_put_contents( $fixture . '/wp/wp-admin/includes/' . $file, '<?php' );
}
define( 'ABSPATH', $fixture . '/wp/' );
define( 'WP_PLUGIN_DIR', ABSPATH . 'plugins' );
define( 'JAI_AGENT_FILE', WP_PLUGIN_DIR . '/agent/jobayer-ai-agent.php' );
define( 'JAI_BACKUP_DIR', $fixture . '/backups' );
class WP_Error {
    private $code;
    public function __construct( $code, $message = '', $data = null ) { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
$GLOBALS['jai_options'] = array( 'jai_extension_management_enabled' => 'yes', 'jai_extension_update_enabled' => 'yes' );
$GLOBALS['jai_active'] = array();
function get_option( $key, $default = false ) { return 'active_plugins' === $key ? $GLOBALS['jai_active'] : ( $GLOBALS['jai_options'][$key] ?? $default ); }
function update_option( $key, $value, $autoload = false ) { $GLOBALS['jai_options'][$key] = $value; return true; }
function is_multisite() { return false; }
function wp_is_file_mod_allowed( $context ) { return true; }
function wp_mkdir_p( $path ) { return is_dir( $path ) || mkdir( $path, 0700, true ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_generate_password( $length, $special = false, $extra = false ) { return substr( bin2hex( random_bytes( $length ) ), 0, $length ); }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) ); }
function absint( $value ) { return abs( (int) $value ); }
function plugin_basename( $file ) { return str_replace( WP_PLUGIN_DIR . '/', '', $file ); }
function get_plugins() {
    $plugins = array();
    foreach ( glob( WP_PLUGIN_DIR . '/*/*.php' ) as $file ) {
        $text = file_get_contents( $file );
        if ( preg_match( '/Plugin Name:\s*([^\r\n]+)/', $text ) ) {
            preg_match( '/Version:\s*([^\r\n]+)/', $text, $version );
            $plugins[plugin_basename( $file )] = array( 'Version' => trim( $version[1] ?? '' ), 'RequiresPlugins' => '' );
        }
    }
    return $plugins;
}
function is_plugin_active( $file ) { return in_array( $file, $GLOBALS['jai_active'], true ); }
function wp_clean_plugins_cache( $clear = true ) {}
function wp_clean_themes_cache( $clear = true ) {}
function get_filesystem_method( $args, $root ) { return 'direct'; }
function WP_Filesystem() { return true; }
function rest_ensure_response( $data ) { return $data; }
class WP_Upgrader {
    private static $locked = false;
    public static function create_lock( $name, $timeout ) {
        if ( self::$locked ) { return false; }
        self::$locked = true;
        return true;
    }
    public static function release_lock( $name ) { self::$locked = false; }
}
require __DIR__ . '/../includes/class-jai-backups.php';
require __DIR__ . '/../includes/class-jai-extensions.php';
require __DIR__ . '/../includes/class-jai-extension-updates.php';

function clean( $path ) {
    if ( is_link( $path ) || is_file( $path ) ) { unlink( $path ); return; }
    if ( ! is_dir( $path ) ) { return; }
    foreach ( new FilesystemIterator( $path, FilesystemIterator::SKIP_DOTS ) as $entry ) { clean( $entry->getPathname() ); }
    rmdir( $path );
}
register_shutdown_function( function () use ( $fixture ) { clean( $fixture ); } );
function check( $condition, $label ) {
    if ( ! $condition ) { fwrite( STDERR, "FAIL: $label\n" ); exit( 1 ); }
    echo "PASS: $label\n";
}
function plugin_source( $version ) { return "<?php\n/*\nPlugin Name: Demo\nVersion: $version\n*/\n"; }
$slug = 'demo-plugin';
$relative = $slug . '/demo.php';
mkdir( WP_PLUGIN_DIR . '/' . $slug );
file_put_contents( WP_PLUGIN_DIR . '/' . $relative, plugin_source( '1.0' ) );
mkdir( WP_PLUGIN_DIR . '/' . $slug . '/assets' );
file_put_contents( WP_PLUGIN_DIR . '/' . $slug . '/assets/data.txt', 'original' );
$initial = JAI_Extensions::snapshot_extension( 'plugin', $slug, WP_PLUGIN_DIR );
check( is_array( $initial ), 'Snapshot existing files' );
$old_hash = JAI_Extension_Updates::revision_hash( $initial );
$reordered = $initial; $reordered['files'] = array_reverse( $reordered['files'], true );
check( $old_hash === JAI_Extension_Updates::revision_hash( $reordered ), 'Canonical revision is order independent' );
check( JAI_Extension_Updates::safe_snapshot_path( $relative, $slug ), 'Safe snapshot path accepted' );
foreach ( array( '../evil.php', 'demo-plugin/../evil.php', 'demo-plugin/./evil.php', '/demo-plugin/file.php', 'demo-plugin/evil\\path.php', 'demo-plugin2/file.php', 'demo-plugin/a:b.php' ) as $bad ) {
    check( ! JAI_Extension_Updates::safe_snapshot_path( $bad, $slug ), 'Reject unsafe snapshot path' );
}
$revision = JAI_Extension_Updates::revision( 'plugin', $slug );
check( $revision['revision_hash'] === $old_hash && '1.0' === $revision['version'], 'Read installed revision/version' );
$GLOBALS['jai_options']['jai_extension_update_enabled'] = 'no';
$v = JAI_Extension_Updates::replace( 'plugin', $slug, 'official', '', str_repeat( 'a', 64 ), $old_hash, true );
check( is_wp_error( $v ) && 'jai_extension_update_disabled' === $v->get_error_code(), 'Independent update permission required' );
$GLOBALS['jai_options']['jai_extension_update_enabled'] = 'yes';
$v = JAI_Extension_Updates::replace( 'plugin', $slug, 'official', '', str_repeat( 'a', 64 ), $old_hash, false );
check( is_wp_error( $v ) && 'jai_extension_confirmation_required' === $v->get_error_code(), 'Explicit confirmation required' );
$GLOBALS['jai_active'] = array( $relative );
$v = JAI_Extension_Updates::replace( 'plugin', $slug, 'official', '', str_repeat( 'a', 64 ), $old_hash, true );
check( is_wp_error( $v ) && 'jai_extension_active' === $v->get_error_code(), 'Active plugin replacement refused' );
$GLOBALS['jai_active'] = array();
$v = JAI_Extension_Updates::replace( 'plugin', $slug, 'official', '', str_repeat( 'a', 64 ), str_repeat( 'b', 64 ), true );
check( is_wp_error( $v ) && 'jai_extension_revision_conflict' === $v->get_error_code(), 'Stale revision refused' );

// Exercise the exact file swap used by replacement, with a validated in-memory fixture.
$backup = JAI_Extensions::backup_extension( 'plugin', $slug, WP_PLUGIN_DIR, 'extension_replace' );
check( is_array( $backup ), 'Encrypted backup written and verified' );
$new = $initial; $new['files'][$relative] = base64_encode( plugin_source( '2.0' ) );
$new['files'][$slug . '/assets/data.txt'] = base64_encode( 'updated' );
$new_hash = JAI_Extension_Updates::revision_hash( $new );
$target_method = new ReflectionMethod( 'JAI_Extension_Updates', 'target' );
$target_method->setAccessible( true );
$swap_method = new ReflectionMethod( 'JAI_Extension_Updates', 'swap' );
$swap_method->setAccessible( true );
$target = $target_method->invoke( null, 'plugin', $slug );
$result = $swap_method->invoke( null, 'plugin', $slug, $target, $new, $old_hash, $backup['change_id'] );
check( is_array( $result ) && $result['revision_hash'] === $new_hash && '2.0' === $result['version'], 'Verified filesystem replacement' );
check( 'updated' === file_get_contents( WP_PLUGIN_DIR . '/' . $slug . '/assets/data.txt' ), 'Replacement bytes verified' );
$v = JAI_Extension_Updates::rollback( 'plugin', $slug, $backup['change_id'], $old_hash, true );
check( is_wp_error( $v ) && 'jai_extension_rollback_conflict' === $v->get_error_code(), 'Rollback rejects stale revision' );
$v = JAI_Extension_Updates::rollback( 'plugin', $slug, $backup['change_id'], $new_hash, true );
check( is_array( $v ) && $v['restored'] && $v['revision_hash'] === $old_hash && '1.0' === $v['version'], 'Restore encrypted backup' );
check( 'original' === file_get_contents( WP_PLUGIN_DIR . '/' . $slug . '/assets/data.txt' ), 'Rollback bytes verified' );
$v = JAI_Extension_Updates::rollback( 'plugin', $slug, $backup['change_id'], $new_hash, true );
check( is_wp_error( $v ) && 'jai_extension_rollback_conflict' === $v->get_error_code(), 'Consumed backup cannot be replayed' );

// Simulate verified deletion, then restore into a missing destination.
$deleted = JAI_Extensions::backup_extension( 'plugin', $slug, WP_PLUGIN_DIR, 'extension_delete' );
clean( WP_PLUGIN_DIR . '/' . $slug );
check( true === JAI_Extension_Updates::mark_after( $deleted['change_id'], JAI_Extension_Updates::missing_hash() ), 'Record verified deletion state' );
$GLOBALS['jai_active'] = array( $relative );
$v = JAI_Extension_Updates::rollback( 'plugin', $slug, $deleted['change_id'], JAI_Extension_Updates::missing_hash(), true );
check( is_wp_error( $v ) && 'jai_extension_revision_conflict' === $v->get_error_code(), 'Stale active-plugin entry blocks restoration' );
$GLOBALS['jai_active'] = array();
$v = JAI_Extension_Updates::rollback( 'plugin', $slug, $deleted['change_id'], JAI_Extension_Updates::missing_hash(), true );
check( is_array( $v ) && $v['restored'] && $v['revision_hash'] === $old_hash, 'Restore deleted extension files' );
echo "All extension update transaction fixtures passed.\n";

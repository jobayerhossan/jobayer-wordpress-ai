<?php
// Offline unit checks: no real WordPress instance or installation occurs.
define( 'ABSPATH', __DIR__ . '/fake-wordpress/' );
class WP_Error {
    private $code;
    public function __construct( $code, $message = '', $data = null ) { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
$GLOBALS['jai_test_enabled'] = 'no';
$GLOBALS['jai_test_removal'] = 'no';
$GLOBALS['jai_test_zip'] = 'no';
function get_option( $key, $default = false ) {
    if ( 'jai_extension_management_enabled' === $key ) { return $GLOBALS['jai_test_enabled']; }
    if ( 'jai_extension_removal_enabled' === $key ) { return $GLOBALS['jai_test_removal']; }
    if ( 'jai_extension_zip_enabled' === $key ) { return $GLOBALS['jai_test_zip']; }
    return $default;
}
function is_multisite() { return false; }
function wp_is_file_mod_allowed( $context ) { return true; }
require __DIR__ . '/../includes/class-jai-extensions.php';

function check( $condition, $label ) {
    if ( ! $condition ) { fwrite( STDERR, "FAIL: $label\n" ); exit( 1 ); }
    echo "PASS: $label\n";
}
check( ! JAI_Extensions::enabled(), 'Opt-in disabled by default' );
check( 'woocommerce' === JAI_Extensions::valid_slug( 'woocommerce' ), 'Lowercase slug accepted' );
foreach ( array( '', 'WooCommerce', '../woocommerce', 'zip/file', 'hello.zip', 'bad_name', 'http://evil', str_repeat( 'x', 101 ) ) as $slug ) {
    check( is_wp_error( JAI_Extensions::valid_slug( $slug ) ), "Unsafe slug rejected: $slug" );
}
$v = JAI_Extensions::install( 'plugin', 'woocommerce', true, true );
check( is_wp_error( $v ) && 'jai_extension_management_disabled' === $v->get_error_code(), 'Install requires site opt-in' );
$v = JAI_Extensions::activate( 'theme', 'astra', true );
check( is_wp_error( $v ) && 'jai_extension_management_disabled' === $v->get_error_code(), 'Theme activation requires site opt-in' );
$GLOBALS['jai_test_enabled'] = 'yes';
$v = JAI_Extensions::install( 'plugin', 'woocommerce', true, false );
check( is_wp_error( $v ) && 'jai_extension_confirmation_required' === $v->get_error_code(), 'Install requires explicit confirmation' );
$v = JAI_Extensions::activate( 'theme', 'astra', false );
check( is_wp_error( $v ) && 'jai_extension_confirmation_required' === $v->get_error_code(), 'Theme switch requires explicit confirmation' );
check( ! JAI_Extensions::removal_enabled(), 'Removal disabled separately' );
$v = JAI_Extensions::deactivate( 'woocommerce', true );
check( is_wp_error( $v ) && 'jai_extension_removal_disabled' === $v->get_error_code(), 'Deactivation requires separate opt-in' );
$v = JAI_Extensions::delete( 'theme', 'astra', true );
check( is_wp_error( $v ) && 'jai_extension_removal_disabled' === $v->get_error_code(), 'Deletion requires separate opt-in' );
$GLOBALS['jai_test_removal'] = 'yes';
check( JAI_Extensions::removal_enabled(), 'Separate opt-in enabled' );
$v = JAI_Extensions::delete( 'plugin', 'woocommerce', false );
check( is_wp_error( $v ) && 'jai_extension_confirmation_required' === $v->get_error_code(), 'Deletion requires explicit approval' );
$v = JAI_Extensions::deactivate( '../woocommerce', true );
check( is_wp_error( $v ) && 'jai_bad_extension_slug' === $v->get_error_code(), 'Removal rejects traversal' );
check( JAI_Extensions::protected_plugin( 'custom-agent/jobayer-ai-agent.php', 'custom-agent/jobayer-ai-agent.php' ), 'Protect exact agent file' );
check( JAI_Extensions::protected_plugin( 'custom-agent/secondary.php', 'custom-agent/jobayer-ai-agent.php' ), 'Protect entire agent directory' );
check( JAI_Extensions::protected_plugin( 'onemcp-pro/onemcp-pro.php', 'custom-agent/jobayer-ai-agent.php' ), 'Protect other known MCP connector' );
check( ! JAI_Extensions::protected_plugin( 'woocommerce/woocommerce.php', 'custom-agent/jobayer-ai-agent.php' ), 'Unrelated plugin not protected by name' );
check( array_values( JAI_Extensions::dependency_slugs( 'woocommerce, elementor, ' ) ) === array( 'woocommerce', 'elementor' ), 'Parse declared dependencies' );
check( ! JAI_Extensions::zip_enabled(), 'Custom ZIP disabled separately' );
$v = JAI_Extensions::inspect_custom_zip( 'theme', 'custom-demo', 'https://downloads.example.com/demo.zip' );
check( is_wp_error( $v ) && 'jai_extension_zip_disabled' === $v->get_error_code(), 'ZIP preview requires independent opt-in' );
$v = JAI_Extensions::install_custom_zip( 'theme', 'custom-demo', 'https://downloads.example.com/demo.zip', str_repeat( 'a', 64 ), false );
check( is_wp_error( $v ) && 'jai_extension_confirmation_required' === $v->get_error_code(), 'ZIP install requires confirmation' );
$GLOBALS['jai_test_zip'] = 'yes';
check( JAI_Extensions::zip_enabled(), 'Custom ZIP separately enabled' );
$v = JAI_Extensions::install_custom_zip( 'theme', 'custom-demo', 'https://downloads.example.com/demo.zip', 'invalid', true );
check( is_wp_error( $v ) && 'jai_zip_expected_hash' === $v->get_error_code(), 'ZIP requires SHA-256 before installation' );
$GLOBALS['jai_test_enabled'] = 'no';
check( ! JAI_Extensions::removal_enabled(), 'Primary opt-in still required' );
check( ! JAI_Extensions::zip_enabled(), 'Primary opt-in still required for ZIP' );
echo "All guardrail tests passed.\n";

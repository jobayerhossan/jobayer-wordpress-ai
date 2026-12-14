<?php
// Offline archive fixtures; no WordPress site or network required.
define( 'ABSPATH', __DIR__ . '/fake-wordpress/' );
class WP_Error {
    private $code;
    public function __construct( $code, $message = '', $data = null ) { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_parse_url( $url ) { return parse_url( $url ); }
function wp_http_validate_url( $url ) { return filter_var( $url, FILTER_VALIDATE_URL ); }
require __DIR__ . '/../includes/class-jai-extension-zip.php';

function check( $condition, $label ) {
    if ( ! $condition ) { fwrite( STDERR, "FAIL: $label\n" ); exit( 1 ); }
    echo "PASS: $label\n";
}
function fixture( $files, $type, $expected = '', $special = null ) {
    $tmp = tempnam( sys_get_temp_dir(), 'jai_zip_' );
    try {
        $zip = new ZipArchive();
        check( true === $zip->open( $tmp, ZipArchive::OVERWRITE ), 'Create test ZIP' );
        foreach ( $files as $name => $data ) {
            if ( '/' === substr( $name, -1 ) ) { $zip->addEmptyDir( rtrim( $name, '/' ) ); }
            else { $zip->addFromString( $name, $data ); }
        }
        if ( $special ) { $zip->setExternalAttributesName( $special, ZipArchive::OPSYS_UNIX, 0120777 << 16 ); }
        check( $zip->close(), 'Close test ZIP' );
        $result = JAI_Extension_Zip::inspect( $tmp, $type, 'custom-demo' );
        if ( $expected ) {
            check( is_wp_error( $result ) && $expected === $result->get_error_code(),
                'Reject ' . $expected . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() : ': unexpectedly accepted' ) );
        } else {
            check( is_array( $result ), 'Accept valid ' . $type . ' ZIP' );
            check( $result['sha256'] === hash_file( 'sha256', $tmp ), 'Checksum matches inspected bytes' );
            check( 'custom-demo' === $result['slug'], 'Approved slug preserved' );
        }
    } finally { @unlink( $tmp ); }
}
check( class_exists( 'ZipArchive' ), 'ZipArchive available' );
check( JAI_Extension_Zip::valid_source( 'https://downloads.example.com/package.zip?signature=abc' ), 'HTTPS signed URL accepted' );
foreach ( array( 'http://downloads.example.com/package.zip', 'https://user@downloads.example.com/package.zip', 'https://downloads.example.com:444/package.zip', 'https://downloads.example.com/package.zip#frag', 'https://downloads.example.com/ a.zip' ) as $url ) {
    check( ! JAI_Extension_Zip::valid_source( $url ), 'Unsafe URL rejected' );
}
check( JAI_Extension_Zip::safe_entry( 'custom-demo/assets/site.css', 'custom-demo' ), 'Nested safe entry' );
foreach ( array( '../evil.php', '/custom-demo/main.php', 'custom-demo/../evil.php', 'custom-demo/.htaccess', 'custom-demo/.user.ini', 'custom-demo/php.ini', 'custom-demo/web.config', 'custom-demo/a.phar', 'custom-demo/a.php5', 'custom-demo//a.php', 'custom-demo/CON.txt', 'custom-demo/test. ', 'other/main.php', 'custom-demo/..\\evil.php' ) as $path ) {
    check( ! JAI_Extension_Zip::safe_entry( $path, 'custom-demo' ), 'Reject unsafe path ' . $path );
}
$plugin = array( 'custom-demo/' => '', 'custom-demo/main.php' => "<?php\n/*\nPlugin Name: Custom Demo\nVersion: 1.0\n*/\n", 'custom-demo/assets/style.css' => 'body{}', 'custom-demo/empty.txt' => '' );
fixture( $plugin, 'plugin' );
$theme = array( 'custom-demo/style.css' => "/*\nTheme Name: Custom Demo\nVersion: 1.0\n*/\n", 'custom-demo/index.php' => "<?php\n", 'custom-demo/functions.php' => "<?php\nfunction demo_ok() {}\n" );
fixture( $theme, 'theme' );
fixture( array( 'custom-demo/style.css' => "/*\nTheme Name: Child Demo\nTemplate: parent-demo\n*/" ), 'theme' );
fixture( $plugin + array( 'custom-demo/../outside.php' => '<?php' ), 'plugin', 'jai_zip_path' );
fixture( $plugin + array( 'custom-demo/MAIN.php' => '<?php' ), 'plugin', 'jai_zip_duplicate' );
fixture( $plugin + array( 'custom-demo/link.txt' => '/etc/passwd' ), 'plugin', 'jai_zip_special_entry', 'custom-demo/link.txt' );
fixture( $plugin + array( 'custom-demo/broken.php' => '<?php function broken( {' ), 'plugin', 'jai_zip_php_syntax' );
fixture( array( 'custom-demo/main.php' => '<?php // no plugin header' ), 'plugin', 'jai_zip_plugin_header' );
fixture( $plugin + array( 'custom-demo/second.php' => "<?php\n/* Plugin Name: Second */" ), 'plugin', 'jai_zip_plugin_header' );
fixture( array( 'custom-demo/style.css' => "/*\nTheme Name: Missing index\n*/" ), 'theme', 'jai_zip_theme_header' );
fixture( $plugin + array( 'custom-demo/folder' => 'file', 'custom-demo/folder/child.txt' => 'child' ), 'plugin', 'jai_zip_path_collision' );
fixture( $plugin + array( 'custom-demo/oversized.txt' => str_repeat( 'x', JAI_Extension_Zip::MAX_ENTRY + 1 ) ), 'plugin', 'jai_zip_expanded_size' );
echo "All ZIP fixture checks passed.\n";

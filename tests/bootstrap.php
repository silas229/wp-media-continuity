<?php
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 'This test can only be run from the command line.' );
}

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['hooks'] = array();
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void { $GLOBALS['hooks'][ $hook ][] = $callback; }
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void { $GLOBALS['hooks'][ $hook ][] = $callback; }
function load_plugin_textdomain( string $domain, bool $deprecated, string $path ): void {
	throw new RuntimeException( 'The plugin must use WordPress.org translation loading.' );
}
class WP_REST_Attachments_Controller {
	public function __construct( string $type ) {}
}
require __DIR__ . '/../media-continuity.php';
if ( isset( $GLOBALS['media_replacement'] ) ) {
	throw new RuntimeException( 'Plugin initialization must not expose a generic global variable.' );
}
if ( empty( $GLOBALS['hooks']['wp_handle_upload_prefilter'] ) || empty( $GLOBALS['hooks']['rest_api_init'] ) ) {
	throw new RuntimeException( 'The active plugin must register upload and REST hooks.' );
}
foreach ( $GLOBALS['hooks']['init'] ?? array() as $callback ) { $callback(); }
foreach ( $GLOBALS['hooks']['rest_api_init'] as $callback ) { $callback(); }
if ( empty( $GLOBALS['hooks']['rest_dispatch_request'] ) ) {
	throw new RuntimeException( 'REST media replacement must be registered automatically.' );
}
echo "Plugin bootstrap checks passed\n";

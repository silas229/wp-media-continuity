<?php
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit;
}

$tests_dir = getenv( 'WP_TESTS_DIR' );
if ( 'tests-wordpress' !== getenv( 'WORDPRESS_DB_NAME' ) || ! $tests_dir || ! is_file( $tests_dir . '/includes/functions.php' ) ) {
	throw new RuntimeException( 'Run integration tests inside the isolated wp-env environment.' );
}

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once $tests_dir . '/includes/functions.php';
tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__, 2 ) . '/media-continuity.php';
	}
);
require $tests_dir . '/includes/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

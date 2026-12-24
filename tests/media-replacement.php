<?php
// phpcs:ignoreFile -- Standalone upload regression harness using an isolated filesystem.
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 'This test can only be run from the command line.' );
}

define( 'ABSPATH', __DIR__ . '/' );
$test_dir = sys_get_temp_dir() . '/media-replacement-' . bin2hex( random_bytes( 6 ) );
mkdir( $test_dir );
$test_dir = realpath( $test_dir );
$GLOBALS['replacement_dir'] = $test_dir;
$GLOBALS['replacement_posts'] = array();
$GLOBALS['replacement_meta'] = array();
$GLOBALS['replacement_allowed'] = true;
$GLOBALS['replacement_logs'] = array();
$GLOBALS['replacement_stage'] = 0;
$GLOBALS['pagenow'] = 'async-upload.php';
$_REQUEST = array( 'action' => 'upload-attachment' );

class Test_Replacement_Response extends RuntimeException {
	public function __construct( public array $data ) { parent::__construct( 'Upload response' ); }
}
class WP_Filesystem_Base {
	public function copy( string $source, string $target, bool $overwrite = false ): bool {
		if ( $target === ( $GLOBALS['replacement_copy_error'] ?? null ) && str_contains( basename( $source ), 'staged-' ) ) { return false; }
		return copy( $source, $target );
	}
	public function delete( string $path ): bool { return ! file_exists( $path ) || unlink( $path ); }
	public function exists( string $path ): bool { return file_exists( $path ); }
}
$GLOBALS['wp_filesystem'] = new WP_Filesystem_Base();
function add_filter( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): void { $GLOBALS['replacement_hooks'][ $hook ][] = $callback; }
function remove_filter( string $hook, mixed $callback, int $priority = 10 ): void {
	$GLOBALS['replacement_hooks'][ $hook ] = array_filter( $GLOBALS['replacement_hooks'][ $hook ] ?? array(), static fn( mixed $existing ): bool => $existing !== $callback );
}
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	foreach ( $GLOBALS['replacement_hooks'][ $hook ] ?? array() as $callback ) { $value = $callback( $value, ...$args ); }
	return $value;
}
function image_resize_dimensions( int $width, int $height, int $new_width, int $new_height, mixed $crop ): array|false {
	return $width > $new_width && $height > $new_height ? array( 1 ) : false;
}
function current_user_can( string $capability, mixed ...$args ): bool { return $GLOBALS['replacement_allowed']; }
function check_ajax_referer( string $action ): void { $GLOBALS['replacement_nonce'] = $action; }
function check_admin_referer( string $action ): void { $GLOBALS['replacement_nonce'] = $action; }
function admin_url( string $path ): string { return 'https://example.test/wp-admin/' . $path; }
function wp_safe_redirect( string $url ): never { throw new Test_Replacement_Response( array( 'redirect' => $url ) ); }
function absint( mixed $value ): int { return abs( (int) $value ); }
function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
function sanitize_file_name( string $name ): string { return str_replace( ' ', '-', basename( $name ) ); }
function wp_unslash( mixed $value ): mixed { return $value; }
function sanitize_key( string $value ): string { return strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', $value ) ); }
function get_posts( array $args ): array { return array_keys( $GLOBALS['replacement_posts'] ); }
function get_post_mime_type( int $id ): string { return $GLOBALS['replacement_posts'][ $id ]['mime']; }
function get_post_meta( int $id, string $key, bool $single = false ): mixed { return $GLOBALS['replacement_meta'][ $id ][ $key ] ?? ''; }
function update_post_meta( int $id, string $key, mixed $value ): bool { $GLOBALS['replacement_meta'][ $id ][ $key ] = $value; return true; }
function delete_post_meta( int $id, string $key ): bool { unset( $GLOBALS['replacement_meta'][ $id ][ $key ] ); return true; }
function get_attached_file( int $id, bool $unfiltered = false ): string { return $GLOBALS['replacement_dir'] . '/' . get_post_meta( $id, '_wp_attached_file', true ); }
function update_attached_file( int $id, string $file ): bool { return update_post_meta( $id, '_wp_attached_file', basename( $file ) ); }
function wp_get_attachment_metadata( int $id, bool $unfiltered = false ): array|false { return get_post_meta( $id, '_wp_attachment_metadata', true ) ?: false; }
function wp_update_attachment_metadata( int $id, array $meta ): bool { return update_post_meta( $id, '_wp_attachment_metadata', $meta ); }
function wp_get_upload_dir(): array { return array( 'basedir' => $GLOBALS['replacement_dir'], 'error' => false ); }
function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
function wp_tempnam( string $filename = '' ): string { return tempnam( $GLOBALS['replacement_dir'], 'backup-' ); }
function wp_handle_upload( array &$file, array $overrides ): array {
	$file = apply_filters( 'wp_handle_upload_prefilter', $file );
	if ( isset( $GLOBALS['replacement_upload_error'] ) ) { return array( 'error' => $GLOBALS['replacement_upload_error'] ); }
	$path = $GLOBALS['replacement_dir'] . '/staged-' . ++$GLOBALS['replacement_stage'] . '-' . $file['name'];
	copy( $file['tmp_name'], $path );
	return array( 'file' => $path, 'type' => $file['type'], 'url' => 'https://example.test/' . basename( $path ) );
}
function wp_attachment_is_image( int $id ): bool { return str_starts_with( get_post_mime_type( $id ), 'image/' ); }
function wp_generate_attachment_metadata( int $id, string $path ): array {
	if ( ! wp_attachment_is_image( $id ) ) { return array( 'filesize' => filesize( $path ) ); }
	$thumb = pathinfo( $path, PATHINFO_FILENAME ) . '-150x150.png';
	$thumb_path = dirname( $path ) . '/' . $thumb;
	$number = 1;
	while ( file_exists( $thumb_path ) ) {
		$thumb = pathinfo( $path, PATHINFO_FILENAME ) . '-150x150-' . $number++ . '.png';
		$thumb_path = dirname( $path ) . '/' . $thumb;
	}
	file_put_contents( $thumb_path, 'new thumbnail' );
	$meta = array( 'file' => basename( $path ), 'width' => 600, 'height' => 600, 'sizes' => array( 'thumbnail' => array( 'file' => $thumb ) ) );
	apply_filters( 'intermediate_image_sizes_advanced', array( 'thumbnail' => array( 'width' => 150, 'height' => 150, 'crop' => true ) ), $meta, $id );
	if ( $GLOBALS['replacement_missing_size'] ?? false ) { $meta['sizes'] = array(); }
	wp_update_attachment_metadata( $id, $meta );
	if ( $GLOBALS['replacement_metadata_error'] ?? false ) { throw new RuntimeException( 'Bildgrößen konnten nicht erstellt werden.' ); }
	return $meta;
}
function clean_post_cache( int $id ): void {}
function wp_prepare_attachment_for_js( int $id ): array { return array( 'id' => $id ); }
function wp_send_json_success( array $data ): never { throw new Test_Replacement_Response( $data ); }
function wp_die( string $message = '' ): never { throw new Test_Replacement_Response( array( 'legacy_id' => $message ) ); }
function __( string $text, string $domain = '' ): string { return $text; }

function expect_replacement( mixed $expected, mixed $actual, string $message ): void {
	if ( $expected !== $actual ) { throw new RuntimeException( $message . ': ' . var_export( $actual, true ) ); }
}
function replacement_attachment( int $id, string $filename, string $mime = 'image/png', array $extra_meta = array() ): void {
	$GLOBALS['replacement_posts'][ $id ] = array( 'mime' => $mime, 'title' => 'Titel bleibt erhalten' );
	$GLOBALS['replacement_meta'][ $id ] = array(
		'_wp_attached_file' => $filename,
		'_wp_attachment_metadata' => array_merge( array( 'file' => $filename, 'sizes' => array() ), $extra_meta ),
		'_wp_attachment_image_alt' => 'Alternativtext bleibt erhalten',
		'_example_product_id' => 123,
	);
	file_put_contents( $GLOBALS['replacement_dir'] . '/' . $filename, 'old content' );
}
function replacement_error( callable $callback, string $fragment ): void {
	try { $callback(); } catch ( RuntimeException $error ) {
		if ( ! str_contains( $error->getMessage(), $fragment ) ) { throw $error; }
		return;
	}
	throw new RuntimeException( 'Expected explicit replacement error: ' . $fragment );
}

try {
	ini_set( 'error_log', $test_dir . '/errors.log' );
	require __DIR__ . '/../includes/class-media-continuity.php';
	$replacement = new Media_Continuity();
	$replacement->register();
	expect_replacement( true, isset( $GLOBALS['replacement_hooks']['wp_handle_upload_prefilter'] ), 'Replacement must run in the standard WordPress uploader' );
	replacement_attachment( 1, 'BOARD-1.png', 'image/png', array( 'sizes' => array( 'thumbnail' => array( 'file' => 'BOARD-1-150x150.png' ) ) ) );
	file_put_contents( $test_dir . '/BOARD-1-150x150.png', 'old thumbnail' );
	file_put_contents( $test_dir . '/incoming.tmp', 'new content' );
	$file = array( 'name' => 'BOARD-1.png', 'tmp_name' => $test_dir . '/incoming.tmp', 'type' => 'image/png', 'error' => 0, 'size' => 11 );
	$_REQUEST['action'] = 'csv_preview';
	expect_replacement( $file, $replacement->filter_upload( $file ), 'Imports and other upload contexts must not replace attachments' );
	$_REQUEST['action'] = 'upload-attachment';
	try { $replacement->filter_upload( $file ); } catch ( Test_Replacement_Response $response ) {
		expect_replacement( array( 'id' => 1 ), $response->data, 'The upload response must return the existing attachment ID' );
	}
	expect_replacement( 'media-form', $GLOBALS['replacement_nonce'], 'Replacement must verify the media upload nonce' );
	expect_replacement( 'new content', file_get_contents( $test_dir . '/BOARD-1.png' ), 'The old file must be replaced' );
	expect_replacement( array(), glob( $test_dir . '/BOARD-1-150x150-*.png' ), 'Regenerated image sizes must not receive collision suffixes' );
	expect_replacement( 'BOARD-1-150x150.png', $GLOBALS['replacement_meta'][1]['_wp_attachment_metadata']['sizes']['thumbnail']['file'], 'Attachment metadata must reference the unsuffixed regenerated image size' );
	expect_replacement( 'new thumbnail', file_get_contents( $test_dir . '/BOARD-1-150x150.png' ), 'Image sizes must be regenerated' );
	expect_replacement( 1, count( $GLOBALS['replacement_posts'] ), 'Replacement must not create another attachment' );
	expect_replacement( 123, get_post_meta( 1, '_example_product_id', true ), 'Product assignments must remain unchanged' );
	expect_replacement( 'Alternativtext bleibt erhalten', get_post_meta( 1, '_wp_attachment_image_alt', true ), 'Alternative text must remain unchanged' );
	expect_replacement( 'Titel bleibt erhalten', $GLOBALS['replacement_posts'][1]['title'], 'The attachment title must remain unchanged' );
	$GLOBALS['pagenow'] = 'media-new.php';
	$_POST['html-upload'] = '1';
	try {
		$replacement->filter_upload( $file );
		throw new RuntimeException( 'The browser uploader must return to the media library after replacing the file.' );
	} catch ( Test_Replacement_Response $response ) {
		expect_replacement( 'https://example.test/wp-admin/upload.php', $response->data['redirect'], 'Browser uploader must return to the media library.' );
	}
	$GLOBALS['pagenow'] = 'media-upload.php';
	$_REQUEST['post_id'] = '42';
	try {
		$replacement->filter_upload( $file );
		throw new RuntimeException( 'The legacy editor uploader must return to the media library after replacing the file.' );
	} catch ( Test_Replacement_Response $response ) {
		expect_replacement( 'https://example.test/wp-admin/media-upload.php?tab=library&post_id=42', $response->data['redirect'], 'The legacy uploader must retain the editor context.' );
	}
	unset( $_REQUEST['post_id'] );
	unset( $_POST['html-upload'] );
	$GLOBALS['pagenow'] = 'async-upload.php';

	expect_replacement( null, $replacement->replace_upload( array_merge( $file, array( 'name' => 'different.png' ) ) ), 'Different filenames must use the normal upload path' );
	replacement_attachment( 2, 'BOARD-1.png' );
	replacement_error( fn() => $replacement->replace_upload( $file ), 'Multiple' );
	unset( $GLOBALS['replacement_posts'][2] );
	$GLOBALS['replacement_allowed'] = false;
	replacement_error( fn() => $replacement->replace_upload( $file ), 'not allowed' );
	$GLOBALS['replacement_allowed'] = true;
	$GLOBALS['replacement_upload_error'] = 'Dateityp nicht erlaubt.';
	replacement_error( fn() => $replacement->replace_upload( $file ), 'Dateityp' );
	unset( $GLOBALS['replacement_upload_error'] );
	expect_replacement( 'old content', file_get_contents( $test_dir . '/BOARD-1.png' ), 'Rejected uploads must not touch the previous file' );

	$GLOBALS['replacement_metadata_error'] = true;
	file_put_contents( $test_dir . '/BOARD-1-150x150.png', 'old thumbnail' );
	$old_meta = $GLOBALS['replacement_meta'][1];
	replacement_error( fn() => $replacement->replace_upload( $file ), 'Bildgrößen' );
	expect_replacement( 'old content', file_get_contents( $test_dir . '/BOARD-1.png' ), 'A metadata failure must restore the original file' );
	expect_replacement( $old_meta, $GLOBALS['replacement_meta'][1], 'A metadata failure must restore the original attachment metadata' );
	expect_replacement( 'old thumbnail', file_get_contents( $test_dir . '/BOARD-1-150x150.png' ), 'A metadata failure must restore overwritten thumbnails' );
	$GLOBALS['replacement_metadata_error'] = false;
	$GLOBALS['replacement_missing_size'] = true;
	replacement_error( fn() => $replacement->replace_upload( $file ), 'image sizes' );
	expect_replacement( 'old content', file_get_contents( $test_dir . '/BOARD-1.png' ), 'Missing image sizes must also restore the old file' );
	$GLOBALS['replacement_missing_size'] = false;
	$GLOBALS['replacement_copy_error'] = $test_dir . '/BOARD-1.png';
	replacement_error( fn() => $replacement->replace_upload( $file ), 'replaced' );
	expect_replacement( 'old content', file_get_contents( $test_dir . '/BOARD-1.png' ), 'A file write failure must preserve the previous content' );
	unset( $GLOBALS['replacement_copy_error'] );

	replacement_attachment( 6, 'SECOND-BOARD.png' );
	$bulk_ids = array();
	foreach ( array( $file, array_merge( $file, array( 'name' => 'SECOND BOARD.png' ) ) ) as $bulk_file ) {
		try { $replacement->filter_upload( $bulk_file ); } catch ( Test_Replacement_Response $response ) { $bulk_ids[] = $response->data['id']; }
	}
	expect_replacement( array( 1, 6 ), $bulk_ids, 'Multiple bulk-upload requests must return their respective existing IDs, including normalized filenames' );
	expect_replacement( 'new content', file_get_contents( $test_dir . '/SECOND-BOARD.png' ), 'The second bulk-upload file must also replace its existing content' );
	expect_replacement( array(), glob( $test_dir . '/backup-*' ), 'Completed replacements must clean up temporary backups' );
	expect_replacement( array(), glob( $test_dir . '/staged-*' ), 'Completed replacements must clean up staged uploads' );

	replacement_attachment( 3, 'large-scaled.png', 'image/png', array( 'original_image' => 'large.png' ) );
	file_put_contents( $test_dir . '/large.png', 'old original' );
	expect_replacement( 3, $replacement->replace_upload( array_merge( $file, array( 'name' => 'large.png' ) ) ), 'Scaled images must also be found by the original upload filename' );
	expect_replacement( 'new content', file_get_contents( $test_dir . '/large.png' ), 'The original of a scaled image must be replaced' );

	replacement_attachment( 4, 'certificate.pdf', 'application/pdf' );
	expect_replacement( 4, $replacement->replace_upload( array_merge( $file, array( 'name' => 'certificate.pdf', 'type' => 'application/pdf' ) ) ), 'Document replacements must also preserve the attachment ID' );
	replacement_error( fn() => $replacement->replace_upload( array_merge( $file, array( 'type' => 'application/pdf' ) ) ), 'file type' );

	$lock = fopen( $test_dir . '/BOARD-1.png', 'rb' );
	flock( $lock, LOCK_EX | LOCK_NB );
	replacement_error( fn() => $replacement->replace_upload( $file ), 'replaced' );
	flock( $lock, LOCK_UN );
	fclose( $lock );

	$GLOBALS['replacement_posts'][5] = array( 'mime' => 'image/png', 'title' => 'External' );
	$GLOBALS['replacement_meta'][5] = array( '_wp_attached_file' => '../outside.png' );
	replacement_error( fn() => $replacement->replace_upload( array_merge( $file, array( 'name' => 'outside.png' ) ) ), 'uploads directory' );

	$GLOBALS['replacement_metadata_error'] = true;
	$result = $replacement->filter_upload( $file );
	expect_replacement( true, isset( $result['error'] ) && str_contains( $result['error'], 'Bildgrößen' ), 'Bulk upload failures must be returned to the normal upload UI' );
	expect_replacement( true, str_contains( file_get_contents( $test_dir . '/errors.log' ), 'Bildgrößen' ), 'Replacement failures must be logged explicitly' );
	echo "Media replacement checks passed\n";
} finally {
	foreach ( glob( $test_dir . '/*' ) as $path ) { unlink( $path ); }
	rmdir( $test_dir );
}

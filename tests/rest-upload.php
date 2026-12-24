<?php
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 'This test can only be run from the command line.' );
}

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = array() ) {}
}
class WP_REST_Response {
	public int $status = 200;
	public function __construct( public mixed $data = null ) {}
	public function set_status( int $status ): void { $this->status = $status; }
	public function header( string $name, string $value ): void {}
}
class WP_REST_Request implements ArrayAccess {
	public function __construct( public string $method, public string $route, public array $files = array(), public array $headers = array(), public string $body = '', public array $params = array() ) {}
	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function get_file_params(): array { return $this->files; }
	public function get_headers(): array { return $this->headers; }
	public function get_body(): string { return $this->body; }
	public function set_param( string $key, mixed $value ): void { $this->params[ $key ] = $value; }
	public function offsetExists( mixed $offset ): bool { return isset( $this->params[ $offset ] ); }
	public function offsetGet( mixed $offset ): mixed { return $this->params[ $offset ] ?? null; }
	public function offsetSet( mixed $offset, mixed $value ): void { $this->params[ $offset ] = $value; }
	public function offsetUnset( mixed $offset ): void { unset( $this->params[ $offset ] ); }
}
class WP_REST_Attachments_Controller {
	protected string $namespace = 'wp/v2';
	protected string $rest_base = 'media';
	public function __construct( string $type ) {}
	public static function get_filename_from_disposition( array $header ): ?string { return $header[0] ?? null; }
	protected function upload_from_file( array $files, array $headers ): array|WP_Error {
		$GLOBALS['stage_kind'] = 'multipart';
		return $GLOBALS['stage_result'];
	}
	protected function upload_from_data( string $data, array $headers ): array|WP_Error {
		$GLOBALS['stage_kind'] = 'raw';
		return $GLOBALS['stage_result'];
	}
	public function prepare_item_for_response( object $post, WP_REST_Request $request ): WP_REST_Response { return new WP_REST_Response( array( 'id' => $post->ID ) ); }
}
class Media_Continuity {
	public array $matches = array( 7 );
	public array $calls = array();
	public function find_attachments( string $name ): array { return $this->matches; }
	public function replace_upload( array $file, ?array $upload = null ): ?int { $this->calls[] = array( $file, $upload ); return 7; }
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function sanitize_file_name( string $name ): string { return basename( $name ); }
function __( string $message, string $domain = '' ): string { return $message; }
function get_post( int $id ): object { return (object) array( 'ID' => $id ); }
function get_post_type( int $id ): string { return 'post'; }
function current_user_can( string $capability, mixed ...$args ): bool { return $GLOBALS['allowed'] ?? true; }
function wp_generate_attachment_metadata(): array { return array(); }
function wp_read_audio_metadata(): array { return array(); }
function wp_delete_file( string $file ): void { unlink( $file ); }
function rest_ensure_response( mixed $response ): WP_REST_Response { return $response; }
function rest_url( string $path ): string { return 'https://example.test/wp-json/' . $path; }
function assert_rest( bool $condition, string $message ): void { if ( ! $condition ) { throw new RuntimeException( $message ); } }

require __DIR__ . '/../includes/class-media-continuity-rest.php';
$replacement = new Media_Continuity();
$rest = new Media_Continuity_Rest( $replacement );
$temp = tempnam( sys_get_temp_dir(), 'media-rest-test-' );
file_put_contents( $temp, 'test' );
$GLOBALS['stage_result'] = array( 'file' => $temp, 'type' => 'image/png', 'url' => 'https://example.test/a.png' );
$multipart = new WP_REST_Request( 'POST', '/wp/v2/media', array( 'file' => array( 'name' => 'a.png' ) ) );
$response = $rest->dispatch( null, $multipart, '/wp/v2/media', array() );
assert_rest( $response instanceof WP_REST_Response && 7 === $response->data['id'], 'Multipart uploads must return the original attachment ID.' );
assert_rest( 'multipart' === $GLOBALS['stage_kind'], 'Multipart uploads must use WordPress validation.' );
assert_rest( 201 === $response->status && 'a.png' === $replacement->calls[0][0]['name'] && $temp === $replacement->calls[0][1]['file'], 'The replacement must receive the validated multipart file and return the normal REST status.' );
assert_rest( ! file_exists( $temp ), 'Staged REST files must be removed after replacement.' );
$temp = tempnam( sys_get_temp_dir(), 'media-rest-test-' );
file_put_contents( $temp, 'test' );
$GLOBALS['stage_result']['file'] = $temp;
$raw = new WP_REST_Request( 'POST', '/wp/v2/media', array(), array( 'content_disposition' => array( 'a.png' ) ), 'payload' );
$response = $rest->dispatch( null, $raw, '/wp/v2/media', array() );
assert_rest( $response instanceof WP_REST_Response && 7 === $response->data['id'], 'Raw uploads must return the original attachment ID.' );
assert_rest( 'raw' === $GLOBALS['stage_kind'], 'Raw uploads must use WordPress validation.' );
assert_rest( ! file_exists( $temp ), 'Staged raw uploads must be removed after replacement.' );
$GLOBALS['allowed'] = false;
assert_rest( is_wp_error( $rest->dispatch( null, $raw, '/wp/v2/media', array() ) ), 'Unauthorized replacement must be denied before staging.' );
$GLOBALS['allowed'] = true;
$GLOBALS['stage_result'] = new WP_Error( 'invalid_upload', 'Ungültige Datei' );
assert_rest( is_wp_error( $rest->dispatch( null, $raw, '/wp/v2/media', array() ) ), 'WordPress upload validation errors must be preserved.' );
$replacement->matches = array();
assert_rest( null === $rest->dispatch( null, $raw, '/wp/v2/media', array() ), 'A new filename must continue through WordPress.' );
$replacement->matches = array( 7, 8 );
assert_rest( is_wp_error( $rest->dispatch( null, $raw, '/wp/v2/media', array() ) ), 'Ambiguous filenames must fail explicitly.' );
assert_rest( null === $rest->dispatch( null, $raw, '/wp/v2/posts', array() ), 'Non-media requests must be left alone.' );
echo "REST media replacement checks passed\n";

<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Continuity_Rest extends WP_REST_Attachments_Controller {
	public function __construct( private Media_Continuity $replacement ) {
		parent::__construct( 'attachment' );
	}

	public function dispatch( mixed $result, WP_REST_Request $request, string $route, array $handler ): mixed {
		if ( null !== $result || 'POST' !== $request->get_method() || '/wp/v2/media' !== $route || ! empty( $request['url'] ) ) {
			return $result;
		}
		if ( ! empty( $request['post'] ) && in_array( get_post_type( (int) $request['post'] ), array( 'revision', 'attachment' ), true ) ) {
			return $result;
		}
		$files   = $request->get_file_params();
		$headers = $request->get_headers();
		if ( ! empty( $files ) && empty( $files['file']['name'] ) ) {
			return $result;
		}
		$name    = ! empty( $files['file']['name'] )
			? (string) $files['file']['name']
			: (string) self::get_filename_from_disposition( $headers['content_disposition'] ?? array() );
		if ( '' === $name ) {
			return $result;
		}
		$filename = sanitize_file_name( $name );
		if ( '' === $filename ) {
			return $result;
		}
		$matches = $this->replacement->find_attachments( $filename );
		if ( array() === $matches ) {
			return $result;
		}
		if ( 1 !== count( $matches ) ) {
			return new WP_Error( 'media_replacement_ambiguous', __( 'Multiple media items have this filename. No file was replaced.', 'media-continuity' ), array( 'status' => 409 ) );
		}
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $matches[0] ) ) {
			return new WP_Error( 'media_replacement_forbidden', __( 'You are not allowed to replace this media item.', 'media-continuity' ), array( 'status' => 403 ) );
		}
		$upload = ! empty( $files )
			? $this->upload_from_file( $files, $headers )
			: $this->upload_from_data( $request->get_body(), $headers );
		if ( is_wp_error( $upload ) ) {
			return $upload;
		}
		try {
			if ( ! function_exists( 'wp_read_audio_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/media.php';
			}
			if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}
			$id = $this->replacement->replace_upload( array( 'name' => $name ), $upload );
			if ( null === $id ) {
				throw new RuntimeException( __( 'The media match has changed. Please upload the file again.', 'media-continuity' ) );
			}
			$request->set_param( 'context', 'edit' );
			$response = $this->prepare_item_for_response( get_post( $id ), $request );
			$response = rest_ensure_response( $response );
			$response->set_status( 201 );
			$response->header( 'Location', rest_url( sprintf( '%s/%s/%d', $this->namespace, $this->rest_base, $id ) ) );
			return $response;
		} catch ( Throwable $error ) {
			error_log( 'Media Continuity: ' . $error->getMessage() );
			return new WP_Error( 'media_replacement_failed', $error->getMessage(), array( 'status' => 500 ) );
		} finally {
			if ( file_exists( $upload['file'] ) ) {
				wp_delete_file( $upload['file'] );
				if ( file_exists( $upload['file'] ) ) {
					error_log( 'Media Continuity: Could not remove temporary file: ' . $upload['file'] );
				}
			}
		}
	}
}

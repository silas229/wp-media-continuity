<?php
/**
 * Replaces existing local media during standard WordPress uploads.
 *
 * @package media_upload_replacer
 */

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WordPress escapes the upload error response, not the exception.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- WP_Filesystem cannot provide flock() handles.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Preserves attachment identity when replacing an uploaded file.
 */
final class Media_Continuity {
	/**
	 * Prevents recursion while WordPress validates and stages the replacement.
	 *
	 * @var bool
	 */
	private bool $uploading = false;

	/**
	 * Hooks into the standard WordPress upload flow.
	 */
	public function register(): void {
		add_filter( 'wp_handle_upload_prefilter', array( $this, 'filter_upload' ) );
	}

	/**
	 * Leaves new uploads to WordPress and returns the existing ID for replacements.
	 *
	 * @param array $file PHP upload data.
	 * @return array Unchanged upload data or an explicit upload error.
	 */
	public function filter_upload( array $file ): array {
		global $pagenow;
		if ( $this->uploading ) {
			return $file;
		}
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		$browser_upload = in_array( $pagenow, array( 'media-new.php', 'media-upload.php' ), true ) && isset( $_POST['html-upload'] );
		if ( ! $browser_upload && ( ! is_string( $action )
			|| ! in_array( $pagenow, array( 'async-upload.php', 'admin-ajax.php' ), true )
			|| ( 'upload-attachment' !== $action && ! ( 'async-upload.php' === $pagenow && '' === $action ) ) ) ) {
			return $file;
		}
		if ( $browser_upload ) {
			check_admin_referer( 'media-form' );
		} else {
			check_ajax_referer( 'media-form' );
		}

		try {
			$attachment_id = $this->replace_upload( $file );
		} catch ( Throwable $error ) {
			error_log( 'Media Continuity: ' . $error->getMessage() );
			$file['error'] = $error->getMessage();
			return $file;
		}
		if ( null === $attachment_id ) {
			return $file;
		}
		if ( $browser_upload ) {
			$redirect = 'media-upload.php' === $pagenow
				? add_query_arg( array( 'tab' => 'library', 'post_id' => absint( $_REQUEST['post_id'] ?? 0 ) ), admin_url( 'media-upload.php' ) )
				: admin_url( 'upload.php' );
			wp_safe_redirect( $redirect );
			exit;
		}
		if ( 'upload-attachment' !== $action ) {
			exit( esc_html( (string) $attachment_id ) );
		}
		$attachment = wp_prepare_attachment_for_js( $attachment_id );
		if ( ! $attachment ) {
			$file['error'] = __( 'The file was replaced, but the media response could not be created. Please reload the media library.', 'media-continuity' );
			error_log( 'Media Continuity: ' . $file['error'] . ' Attachment ID: ' . $attachment_id );
			return $file;
		}
		wp_send_json_success( $attachment );
	}

	/**
	 * Replaces a unique filename match without inserting or deleting attachments.
	 *
	 * @param array $file PHP upload data.
	 * @return int|null Existing attachment ID, or null for a new filename.
	 * @throws RuntimeException When replacement is unsafe or cannot be completed.
	 * @throws Throwable The original processing error after restoring the old files.
	 */
	public function replace_upload( array $file, ?array $staged_upload = null ): ?int {
		$filename = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
		$matches  = $this->find_attachments( $filename );
		if ( array() === $matches ) {
			return null;
		}
		if ( 1 !== count( $matches ) ) {
			throw new RuntimeException( __( 'Multiple media items have this filename. No file was replaced.', 'media-continuity' ) );
		}
		$attachment_id = $matches[0];
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $attachment_id ) ) {
			throw new RuntimeException( __( 'You are not allowed to replace this media item.', 'media-continuity' ) );
		}
		$filesystem = $this->filesystem();
		$metadata   = wp_get_attachment_metadata( $attachment_id, true );
		$metadata   = is_array( $metadata ) ? $metadata : array();
		$attached   = $this->local_file( get_attached_file( $attachment_id, true ) );
		$target     = empty( $metadata['original_image'] ) ? $attached : $this->local_file( dirname( $attached ) . '/' . $metadata['original_image'] );

		// The original stays at this path, so concurrent replacements lock the same inode.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report lock failures as upload errors.
		$lock = @fopen( $target, 'rb' );
		if ( false === $lock ) {
			throw new RuntimeException( __( 'The existing file could not be locked.', 'media-continuity' ) );
		}
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock );
			throw new RuntimeException( __( 'This file is already being replaced. Please upload it again later.', 'media-continuity' ) );
		}

		$staged         = '';
		$backups        = array();
		$changed        = false;
		$restore_failed = false;
		try {
			clean_post_cache( $attachment_id );
			if ( array( $attachment_id ) !== $this->find_attachments( $filename ) ) {
				throw new RuntimeException( __( 'The media match has changed. Please upload the file again.', 'media-continuity' ) );
			}
			$old_meta = array();
			foreach ( array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ) as $key ) {
				$old_meta[ $key ] = get_post_meta( $attachment_id, $key, true );
			}
			$metadata       = is_array( $old_meta['_wp_attachment_metadata'] ) ? $old_meta['_wp_attachment_metadata'] : array();
			$attached       = $this->local_file( get_attached_file( $attachment_id, true ) );
			$current_target = empty( $metadata['original_image'] ) ? $attached : $this->local_file( dirname( $attached ) . '/' . $metadata['original_image'] );
			if ( $target !== $current_target ) {
				throw new RuntimeException( __( 'The media file has changed. Please upload it again.', 'media-continuity' ) );
			}
			if ( null === $staged_upload ) {
				$this->uploading = true;
				try {
					$upload = wp_handle_upload( $file, array( 'test_form' => false ) );
				} finally {
					$this->uploading = false;
				}
			} else {
				$upload = $staged_upload;
			}
			if ( isset( $upload['error'] ) ) {
				throw new RuntimeException( $upload['error'] );
			}
			$staged = $this->local_file( $upload['file'] );
			if ( get_post_mime_type( $attachment_id ) !== $upload['type'] ) {
				throw new RuntimeException( __( 'The file type does not match the existing media item.', 'media-continuity' ) );
			}
			foreach ( $this->attachment_files( $attached, $metadata, $old_meta['_wp_attachment_backup_sizes'] ) as $path ) {
				$backup = wp_tempnam( basename( $path ) );
				if ( ! $backup ) {
					throw new RuntimeException( __( 'A backup for the existing media files could not be created.', 'media-continuity' ) );
				}
				$backups[ $path ] = $backup;
				if ( ! $filesystem->copy( $path, $backup, true ) ) {
					throw new RuntimeException( __( 'The existing media files could not be backed up.', 'media-continuity' ) );
				}
			}
			$changed = true;
			if ( ! $filesystem->copy( $staged, $target, true ) ) {
				throw new RuntimeException( __( 'The existing media file could not be replaced.', 'media-continuity' ) );
			}
			clearstatcache( true, $target );
			update_attached_file( $attachment_id, $target );
			foreach ( array_keys( $backups ) as $path ) {
				if ( $target !== $path && ! $filesystem->delete( $path ) ) {
					throw new RuntimeException( __( 'Old image sizes could not be removed before regeneration.', 'media-continuity' ) );
				}
			}
			$expected_sizes = array();
			$capture_sizes  = static function ( array $sizes, array $image_meta, int $id ) use ( $attachment_id, &$expected_sizes ): array {
				if ( $id === $attachment_id ) {
					foreach ( $sizes as $name => $size ) {
						if ( image_resize_dimensions( $image_meta['width'], $image_meta['height'], $size['width'], $size['height'], $size['crop'] ) ) {
							$expected_sizes[ $name ] = true;
						}
					}
				}
				return $sizes;
			};
			add_filter( 'intermediate_image_sizes_advanced', $capture_sizes, PHP_INT_MAX, 3 );
			try {
				$new_metadata = wp_generate_attachment_metadata( $attachment_id, $target );
			} finally {
				remove_filter( 'intermediate_image_sizes_advanced', $capture_sizes, PHP_INT_MAX );
			}
			if ( wp_attachment_is_image( $attachment_id ) && ( empty( $new_metadata['width'] ) || empty( $new_metadata['height'] ) ) ) {
				throw new RuntimeException( __( 'The image metadata could not be regenerated.', 'media-continuity' ) );
			}
			if ( array_diff_key( $expected_sizes, $new_metadata['sizes'] ?? array() ) ) {
				throw new RuntimeException( __( 'Not all required image sizes could be regenerated.', 'media-continuity' ) );
			}
			wp_update_attachment_metadata( $attachment_id, $new_metadata );
			if ( wp_get_attachment_metadata( $attachment_id, true ) !== $new_metadata ) {
				throw new RuntimeException( __( 'The new media metadata could not be saved.', 'media-continuity' ) );
			}
			delete_post_meta( $attachment_id, '_wp_attachment_backup_sizes' );
			clean_post_cache( $attachment_id );
			return $attachment_id;
		} catch ( Throwable $error ) {
			if ( $changed ) {
				foreach ( $backups as $path => $backup ) {
					if ( ! $filesystem->copy( $backup, $path, true ) ) {
						$restore_failed = true;
					}
				}
				foreach ( $old_meta as $key => $value ) {
					if ( '' === $value ) {
						delete_post_meta( $attachment_id, $key );
					} else {
						update_post_meta( $attachment_id, $key, $value );
					}
					if ( get_post_meta( $attachment_id, $key, true ) !== $value ) {
						$restore_failed = true;
					}
				}
				clean_post_cache( $attachment_id );
			}
			if ( $restore_failed ) {
				error_log( 'Media Continuity: Rollback failed for attachment ' . $attachment_id . '. Backups: ' . wp_json_encode( $backups ) );
				throw new RuntimeException( $error->getMessage() . ' ' . __( 'The restore was incomplete. Backups have been retained; please check the error log.', 'media-continuity' ), 0, $error );
			}
			throw $error;
		} finally {
			foreach ( array_merge( $restore_failed ? array() : array_values( $backups ), '' === $staged ? array() : array( $staged ) ) as $temporary ) {
				if ( ! $filesystem->delete( $temporary ) ) {
					error_log( 'Media Continuity: Could not remove temporary file: ' . $temporary );
				}
			}
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/**
	 * Matches actual filenames, including WordPress's unscaled original filename.
	 *
	 * @param string $filename Sanitized filename including extension.
	 * @return int[] Matching attachment IDs.
	 * @throws RuntimeException When the filename is empty.
	 */
	public function find_attachments( string $filename ): array {
		if ( '' === $filename ) {
			throw new RuntimeException( __( 'The upload does not contain a valid filename.', 'media-continuity' ) );
		}
		$ids     = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'cache_results'  => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Narrow candidates before comparing exact basenames.
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'     => '_wp_attached_file',
						'value'   => $filename,
						'compare' => 'LIKE',
					),
					array(
						'key'     => '_wp_attachment_metadata',
						'value'   => $filename,
						'compare' => 'LIKE',
					),
				),
			)
		);
		$matches = array();
		foreach ( $ids as $id ) {
			$metadata = wp_get_attachment_metadata( (int) $id, true );
			if ( basename( (string) get_attached_file( (int) $id, true ) ) === $filename
				|| ( $metadata['original_image'] ?? '' ) === $filename ) {
				$matches[] = (int) $id;
			}
		}
		return array_values( array_unique( $matches ) );
	}

	/**
	 * Rejects remote storage, symlinks and paths outside the upload directory.
	 *
	 * @param string $path Existing local file.
	 * @return string Canonical path.
	 * @throws RuntimeException When the file is missing or outside local uploads.
	 */
	private function local_file( string $path ): string {
		$root     = realpath( wp_get_upload_dir()['basedir'] );
		$resolved = realpath( $path );
		if ( false === $root || false === $resolved || is_link( $path ) || ! is_file( $resolved )
			|| ! str_starts_with( wp_normalize_path( $resolved ), wp_normalize_path( $root ) . '/' ) ) {
			throw new RuntimeException( __( 'The media file is not available as a local file in the uploads directory.', 'media-continuity' ) );
		}
		return $resolved;
	}

	/**
	 * Lists only this attachment's existing originals, sizes and edit backups.
	 *
	 * @param string $attached Current main file.
	 * @param array  $metadata Attachment metadata.
	 * @param mixed  $backup_sizes Previous image-edit sizes.
	 * @return string[] Validated existing files.
	 * @throws RuntimeException When metadata contains a non-local filename.
	 */
	private function attachment_files( string $attached, array $metadata, mixed $backup_sizes ): array {
		$names = array( basename( $attached ) );
		foreach ( array( 'original_image', 'thumb', 'source_image', 'animated_video', 'animated_video_poster' ) as $key ) {
			if ( ! empty( $metadata[ $key ] ) ) {
				$names[] = $metadata[ $key ];
			}
		}
		foreach ( array_merge( $metadata['sizes'] ?? array(), is_array( $backup_sizes ) ? $backup_sizes : array() ) as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$names[] = $size['file'];
			}
		}
		$files = array();
		foreach ( array_unique( $names ) as $name ) {
			if ( basename( $name ) !== $name ) {
				throw new RuntimeException( __( 'Invalid file path in the media metadata.', 'media-continuity' ) );
			}
			$path = dirname( $attached ) . '/' . $name;
			if ( file_exists( $path ) ) {
				$files[] = $this->local_file( $path );
			}
		}
		return $files;
	}

	/**
	 * Gets the initialized WordPress filesystem.
	 *
	 * @return WP_Filesystem_Base Filesystem used for copying and cleanup.
	 * @throws RuntimeException When filesystem access cannot be initialized.
	 */
	private function filesystem(): WP_Filesystem_Base {
		global $wp_filesystem;
		if ( ! $wp_filesystem instanceof WP_Filesystem_Base && ! WP_Filesystem() ) {
			throw new RuntimeException( __( 'The WordPress filesystem could not be initialized.', 'media-continuity' ) );
		}
		return $wp_filesystem;
	}
}

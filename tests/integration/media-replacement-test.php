<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Continuity_Integration_Test extends WP_UnitTestCase {
	private Media_Continuity $replacement;
	private array $attachments = array();
	private Closure $upload_filter;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->replacement = new Media_Continuity();
		$subdir = '/media-continuity-tests-' . wp_generate_uuid4();
		$this->upload_filter = static function ( array $uploads ) use ( $subdir ): array {
			$uploads['subdir'] = $subdir;
			$uploads['path'] = $uploads['basedir'] . $subdir;
			$uploads['url'] = $uploads['baseurl'] . $subdir;
			return $uploads;
		};
		add_filter( 'upload_dir', $this->upload_filter );
	}

	public function tear_down(): void {
		foreach ( $this->attachments as $id ) {
			wp_delete_attachment( $id, true );
		}
		$directory = wp_get_upload_dir()['path'];
		foreach ( glob( $directory . '/*' ) as $path ) {
			wp_delete_file( $path );
		}
		if ( is_dir( $directory ) ) {
			rmdir( $directory );
		}
		remove_filter( 'upload_dir', $this->upload_filter );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function png( int $width, int $height ): string {
		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, imagecolorallocate( $image, $width % 255, $height % 255, 100 ) );
		ob_start();
		imagepng( $image );
		return ob_get_clean();
	}

	private function stage( string $name, string $contents, string $mime = 'image/png' ): array {
		$upload = wp_upload_bits( $name, null, $contents );
		$this->assertFalse( $upload['error'] );
		unset( $upload['error'] );
		$upload['type'] = $mime;
		return $upload;
	}

	private function attachment( string $name, string $contents, string $mime = 'image/png' ): int {
		$upload = $this->stage( $name, $contents, $mime );
		$id = wp_insert_attachment(
			array(
				'post_title' => 'Original title',
				'post_mime_type' => $mime,
				'post_status' => 'inherit',
			),
			$upload['file'],
			0,
			true
		);
		$this->assertNotWPError( $id );
		$this->attachments[] = $id;
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
		return $id;
	}

	public function test_image_replacement_preserves_identity_and_regenerates_real_sizes(): void {
		$name = 'integration-image.png';
		$id = $this->attachment( $name, $this->png( 640, 480 ) );
		$parent = self::factory()->post->create();
		wp_update_post( array( 'ID' => $id, 'post_parent' => $parent ) );
		update_post_meta( $id, '_wp_attachment_image_alt', 'Original alt text' );
		$old = wp_get_attachment_metadata( $id );
		$thumbnail = dirname( get_attached_file( $id ) ) . '/' . $old['sizes']['thumbnail']['file'];
		$old_hash = hash_file( 'sha256', $thumbnail );
		$contents = $this->png( 480, 640 );

		$this->assertSame( $id, $this->replacement->replace_upload( array( 'name' => $name ), $this->stage( $name, $contents ) ) );

		$meta = wp_get_attachment_metadata( $id );
		$this->assertSame( array( 480, 640 ), array( $meta['width'], $meta['height'] ) );
		$this->assertSame( $contents, file_get_contents( get_attached_file( $id ) ) );
		$this->assertSame( 'Original title', get_the_title( $id ) );
		$this->assertSame( 'Original alt text', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( $parent, wp_get_post_parent_id( $id ) );
		$this->assertSame( basename( $thumbnail ), $meta['sizes']['thumbnail']['file'] );
		$this->assertNotSame( $old_hash, hash_file( 'sha256', $thumbnail ) );
		foreach ( $meta['sizes'] as $size ) {
			$dimensions = getimagesize( dirname( get_attached_file( $id ) ) . '/' . $size['file'] );
			$this->assertSame( array( $size['width'], $size['height'] ), array( $dimensions[0], $dimensions[1] ) );
		}
		$this->assertSame( array( $id ), $this->replacement->find_attachments( $name ) );
	}

	public function test_document_replacement_keeps_the_existing_attachment(): void {
		$objects = array(
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Resources << >> >>',
		);
		$contents = "%PDF-1.4\n";
		$xref = "xref\n0 4\n0000000000 65535 f \n";
		foreach ( $objects as $index => $object ) {
			$xref .= sprintf( "%010d 00000 n \n", strlen( $contents ) );
			$contents .= ( $index + 1 ) . " 0 obj\n" . $object . "\nendobj\n";
		}
		$contents .= $xref . "trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n" . strlen( $contents ) . "\n%%EOF\n";
		$id = $this->attachment( 'integration-document.pdf', $contents, 'application/pdf' );
		$replacement = $contents . "% Replacement\n";

		$this->assertSame( $id, $this->replacement->replace_upload( array( 'name' => 'integration-document.pdf' ), $this->stage( 'integration-document.pdf', $replacement, 'application/pdf' ) ) );
		$this->assertSame( $replacement, file_get_contents( get_attached_file( $id ) ) );
		$this->assertSame( array( $id ), $this->replacement->find_attachments( 'integration-document.pdf' ) );
	}

	public function test_replacement_checks_real_wordpress_capabilities(): void {
		$id = $this->attachment( 'integration-permissions.png', $this->png( 400, 300 ) );
		$before = hash_file( 'sha256', get_attached_file( $id ) );
		$staged = $this->stage( 'integration-permissions.png', $this->png( 300, 400 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		try {
			$this->replacement->replace_upload( array( 'name' => 'integration-permissions.png' ), $staged );
			$this->fail( 'An author must not replace another user’s attachment.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( 'not allowed', $error->getMessage() );
		}
		$this->assertSame( $before, hash_file( 'sha256', get_attached_file( $id ) ) );
	}

	public function test_matching_is_exact_and_rejects_ambiguous_basenames(): void {
		$name = 'integration-match.png';
		$id = $this->attachment( $name, $this->png( 400, 300 ) );
		$this->assertSame( array(), $this->replacement->find_attachments( 'INTEGRATION-MATCH.png' ) );
		$this->assertNull( $this->replacement->replace_upload( array( 'name' => 'new-file.png' ) ) );
		$duplicate = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), get_attached_file( $id ) );
		$this->attachments[] = $duplicate;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Multiple media items' );
		$this->replacement->replace_upload( array( 'name' => $name ) );
	}

	public function test_processing_failure_restores_original_files_and_metadata(): void {
		$name = 'integration-rollback.png';
		$id = $this->attachment( $name, $this->png( 640, 480 ) );
		$meta = wp_get_attachment_metadata( $id );
		$path = get_attached_file( $id );
		$files = array( $path );
		foreach ( $meta['sizes'] as $size ) {
			$files[] = dirname( $path ) . '/' . $size['file'];
		}
		$hashes = array_map( static fn( string $file ): string => hash_file( 'sha256', $file ), $files );
		$fail = static function ( array $metadata, int $attachment_id ) use ( $id ): array {
			if ( $attachment_id === $id ) {
				throw new RuntimeException( 'Intentional image-processing failure.' );
			}
			return $metadata;
		};
		add_filter( 'wp_generate_attachment_metadata', $fail, 10, 2 );
		try {
			$this->replacement->replace_upload( array( 'name' => $name ), $this->stage( $name, $this->png( 480, 640 ) ) );
			$this->fail( 'Processing errors must be propagated.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Intentional image-processing failure.', $error->getMessage() );
		} finally {
			remove_filter( 'wp_generate_attachment_metadata', $fail, 10 );
		}
		$this->assertSame( $meta, wp_get_attachment_metadata( $id ) );
		$this->assertSame( $path, get_attached_file( $id ) );
		$this->assertSame( $hashes, array_map( static fn( string $file ): string => hash_file( 'sha256', $file ), $files ) );
	}
}

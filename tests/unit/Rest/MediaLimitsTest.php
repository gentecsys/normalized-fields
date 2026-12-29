<?php
/**
 * Tests for the image, file and gallery limits.
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Rest\MediaLimits;

/**
 * Pixel, size and type limits of media fields.
 */
class MediaLimitsTest extends WP_UnitTestCase {

	/**
	 * Create an attachment with a file of the given size and image metadata.
	 *
	 * @param string $name   File name.
	 * @param int    $bytes  File size.
	 * @param int    $width  Width in px.
	 * @param int    $height Height in px.
	 * @return int Attachment ID.
	 */
	private function attachment( string $name, int $bytes, int $width, int $height ): int {
		$dir  = wp_upload_dir();
		$file = $dir['path'] . '/' . $name;
		file_put_contents( $file, str_repeat( 'x', $bytes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$id = self::factory()->attachment->create_object( $file, 0, array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata(
			$id,
			array(
				'width'  => $width,
				'height' => $height,
				'file'   => $dir['subdir'] . '/' . $name,
			)
		);
		return $id;
	}

	/**
	 * Pixel limits on an image, both directions.
	 */
	public function test_pixel_limits(): void {
		$id    = $this->attachment( 'p.jpg', 10, 800, 600 );
		$check = new MediaLimits();
		$base  = array( 'type' => 'image' );

		$this->assertNull( $check->check( $base + array( 'min_width' => 800, 'max_width' => 800, 'min_height' => 600, 'max_height' => 600 ), $id ) );
		$this->assertSame( 'p.jpg is narrower than the minimum width of 801 px.', $check->check( $base + array( 'min_width' => 801 ), $id ) );
		$this->assertSame( 'p.jpg is wider than the maximum width of 799 px.', $check->check( $base + array( 'max_width' => 799 ), $id ) );
		$this->assertSame( 'p.jpg is shorter than the minimum height of 700 px.', $check->check( $base + array( 'min_height' => '700' ), $id ) );
		$this->assertSame( 'p.jpg is taller than the maximum height of 500 px.', $check->check( $base + array( 'max_height' => 500 ), $id ) );
	}

	/**
	 * File size and type, on a gallery list; a plain file ignores pixels.
	 */
	public function test_size_type_and_lists(): void {
		$small = $this->attachment( 's.jpg', 10, 10, 10 );
		$big   = $this->attachment( 'b.png', 2 * 1048576, 4000, 3000 );
		$check = new MediaLimits();

		$gallery = array( 'type' => 'gallery', 'max_size' => 1, 'max_width' => 100 );
		$this->assertNull( $check->check( $gallery, array( $small ) ) );
		$this->assertSame( 'b.png is larger than the maximum file size of 1 MB.', $check->check( $gallery, array( $small, $big ) ) );
		$this->assertSame( 's.jpg is smaller than the minimum file size of 1 MB.', $check->check( array( 'type' => 'file', 'min_size' => 1 ), $small ) );
		$this->assertSame( 'b.png is not an allowed file type (jpg, jpeg).', $check->check( array( 'type' => 'image', 'mime_types' => 'jpg, .jpeg' ), $big ) );
		$this->assertNull( $check->check( array( 'type' => 'file', 'max_width' => 1 ), $big ) );
		$this->assertNull( $check->check( array( 'type' => 'text', 'max_size' => 1 ), $big ) );
		$this->assertNull( $check->check( $gallery, null ) );
	}
}

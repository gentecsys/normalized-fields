<?php
/**
 * Image, file and gallery limits: pixel size, file size and file type.
 *
 * @package NormalizedFields
 */

declare( strict_types=1 );

namespace NFields\Rest;

/**
 * Checks attachment IDs against a media field's restrictions (`min_width`, `max_width`, `min_height`,
 * `max_height`, `min_size` and `max_size` in MB, `mime_types` as a comma-separated list of extensions).
 */
final class MediaLimits {

	/**
	 * Media field types the limits apply to.
	 */
	private const TYPES = array( 'image', 'file', 'gallery' );

	/**
	 * First broken limit across the attachment IDs of a value.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Submitted value: an ID or a list of IDs.
	 * @return string|null Error message, or null when every file is within the limits.
	 */
	public function check( array $field, mixed $value ): ?string {
		if ( ! in_array( (string) ( $field['type'] ?? '' ), self::TYPES, true ) ) {
			return null;
		}
		foreach ( array_unique( array_filter( array_map( 'absint', array_filter( (array) $value, 'is_scalar' ) ) ) ) as $id ) {
			$message = $this->checkFile( $field, $id );
			if ( null !== $message ) {
				return $message;
			}
		}
		return null;
	}

	/**
	 * Check one attachment.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param int                 $id    Attachment ID.
	 * @return string|null Error message, or null when within the limits.
	 */
	private function checkFile( array $field, int $id ): ?string {
		$path = get_attached_file( $id );
		$name = is_string( $path ) && '' !== $path ? wp_basename( $path ) : '#' . $id;

		$types = array_filter( array_map( static fn( $t ) => strtolower( ltrim( trim( $t ), '.' ) ), explode( ',', (string) ( $field['mime_types'] ?? '' ) ) ) );
		if ( $types && ! in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), $types, true ) ) {
			/* translators: 1: file name, 2: allowed file types. */
			return sprintf( __( '%1$s is not an allowed file type (%2$s).', 'normalized-fields' ), $name, implode( ', ', $types ) );
		}

		$bytes = ( is_string( $path ) && is_file( $path ) ) ? (int) filesize( $path ) : 0;
		$min   = (float) ( $field['min_size'] ?? 0 );
		$max   = (float) ( $field['max_size'] ?? 0 );
		if ( $min > 0 && $bytes < $min * 1048576 ) {
			/* translators: 1: file name, 2: minimum size in MB. */
			return sprintf( __( '%1$s is smaller than the minimum file size of %2$s MB.', 'normalized-fields' ), $name, (string) $min );
		}
		if ( $max > 0 && $bytes > $max * 1048576 ) {
			/* translators: 1: file name, 2: maximum size in MB. */
			return sprintf( __( '%1$s is larger than the maximum file size of %2$s MB.', 'normalized-fields' ), $name, (string) $max );
		}

		if ( 'file' === $field['type'] ) {
			return null;
		}
		$meta   = wp_get_attachment_metadata( $id );
		$width  = is_array( $meta ) ? (int) ( $meta['width'] ?? 0 ) : 0;
		$height = is_array( $meta ) ? (int) ( $meta['height'] ?? 0 ) : 0;
		$rules  = array(
			array(
				'min_width',
				$width,
				true,
				/* translators: 1: file name, 2: minimum width in px. */
				__( '%1$s is narrower than the minimum width of %2$d px.', 'normalized-fields' ),
			),
			array(
				'max_width',
				$width,
				false,
				/* translators: 1: file name, 2: maximum width in px. */
				__( '%1$s is wider than the maximum width of %2$d px.', 'normalized-fields' ),
			),
			array(
				'min_height',
				$height,
				true,
				/* translators: 1: file name, 2: minimum height in px. */
				__( '%1$s is shorter than the minimum height of %2$d px.', 'normalized-fields' ),
			),
			array(
				'max_height',
				$height,
				false,
				/* translators: 1: file name, 2: maximum height in px. */
				__( '%1$s is taller than the maximum height of %2$d px.', 'normalized-fields' ),
			),
		);
		foreach ( $rules as list( $key, $actual, $is_min, $text ) ) {
			$limit = (int) ( $field[ $key ] ?? 0 );
			if ( $limit > 0 && $actual > 0 && ( $is_min ? $actual < $limit : $actual > $limit ) ) {
				return sprintf( $text, $name, $limit );
			}
		}
		return null;
	}
}

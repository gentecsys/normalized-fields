<?php
/**
 * Link field values: external URLs and internal links to a post.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * An internal link keeps the post ID (`post_id`, `type` = internal) next to the ACF link parts, and its URL and
 * title are resolved when the value is read, so the link follows a slug change. An external link is ACF's plain
 * `url`, `title` and `target` array.
 */
final class LinkValue {

	/**
	 * Value to store: ACF's parts, plus `type` and `post_id` for an internal link to an existing post.
	 *
	 * @param array<string,mixed> $value Submitted link.
	 * @return array<string,mixed>
	 */
	public static function normalize( array $value ): array {
		$out            = $value;
		$out['type']    = null; // Given as null, so a save over an internal link clears the stored target.
		$out['post_id'] = null;

		$id = absint( $value['post_id'] ?? 0 );
		if ( 'internal' === ( $value['type'] ?? '' ) && $id > 0 ) {
			$url = get_permalink( $id );
			if ( false !== $url ) {
				$out['url']     = $url;
				$out['type']    = 'internal';
				$out['post_id'] = $id;
			}
		}
		return $out;
	}

	/**
	 * Value to show: an internal link gets its current permalink, and the post title when it has no text of its own.
	 *
	 * @param array<string,mixed> $value Stored link.
	 * @return array<string,mixed>
	 */
	public static function resolve( array $value ): array {
		$id = absint( $value['post_id'] ?? 0 );
		if ( 'internal' !== ( $value['type'] ?? '' ) || $id <= 0 ) {
			unset( $value['type'], $value['post_id'] );
			return $value;
		}
		$url = 'publish' === get_post_status( $id ) ? get_permalink( $id ) : false; // Unpublished posts keep the stored URL and show no title.
		if ( false !== $url ) {
			$value['url'] = $url;
			if ( '' === (string) ( $value['title'] ?? '' ) ) {
				$value['title'] = get_the_title( $id );
			}
		}
		$value['post_id'] = $id;
		return $value;
	}

	/**
	 * Why a submitted link breaks the field's "Link to" and post type settings, or null when it is fine.
	 *
	 * @param array<string,mixed> $field Link field.
	 * @param mixed               $value Submitted value.
	 * @return string|null Error message.
	 */
	public static function error( array $field, mixed $value ): ?string {
		if ( ! is_array( $value ) || ( empty( $value['url'] ) && empty( $value['post_id'] ) ) ) {
			return null;
		}
		$mode     = (string) ( $field['link_to'] ?? 'both' );
		$internal = 'internal' === ( $value['type'] ?? '' );
		if ( $internal && 'external' === $mode ) {
			return __( 'This field only takes an external URL.', 'normalized-fields' );
		}
		if ( ! $internal && 'internal' === $mode ) {
			return __( 'Pick a page or post for this link.', 'normalized-fields' );
		}
		if ( ! $internal ) {
			return null;
		}
		$post = get_post( absint( $value['post_id'] ?? 0 ) );
		if ( ! $post ) {
			return __( 'The linked post does not exist.', 'normalized-fields' );
		}
		$types = array_filter( array_map( 'strval', (array) ( $field['post_type'] ?? array() ) ) );
		if ( array() !== $types && ! in_array( $post->post_type, $types, true ) ) {
			return __( 'The linked post is not an allowed post type.', 'normalized-fields' );
		}
		return null;
	}
}

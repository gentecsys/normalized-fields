<?php
/**
 * Return formats of the relational and media field types in standalone mode.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Acf;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- filter signatures.

/**
 * Registers `acf/format_value/type=...` callbacks for image, file, gallery, post_object, page_link, relationship,
 * taxonomy, user and link fields, with ACF's return formats.
 */
final class ComplexFormatters {

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		$formats = array(
			'image'        => 'media',
			'file'         => 'media',
			'gallery'      => 'gallery',
			'post_object'  => 'postObject',
			'page_link'    => 'pageLink',
			'relationship' => 'relationship',
			'taxonomy'     => 'taxonomy',
			'user'         => 'user',
			'link'         => 'link',
		);
		foreach ( $formats as $type => $method ) {
			add_filter( 'acf/format_value/type=' . $type, array( $this, $method ), 10, 3 );
		}
	}

	/**
	 * Image and file: attachment ID, URL or attachment array.
	 *
	 * @param mixed               $value   Raw value (attachment ID).
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function media( mixed $value, mixed $post_id, array $field ): mixed {
		if ( ! $value ) {
			return false;
		}
		$id = (int) $value;
		_prime_post_caches( array( $id ), false, true );
		switch ( $field['return_format'] ?? 'array' ) {
			case 'url':
				return wp_get_attachment_url( $id );
			case 'array':
				return self::attachment( $id );
		}
		return $id;
	}

	/**
	 * Gallery: list of attachment IDs, URLs or arrays, in stored order; missing attachments are dropped.
	 *
	 * @param mixed               $value   Raw value (attachment IDs).
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function gallery( mixed $value, mixed $post_id, array $field ): mixed {
		if ( ! $value ) {
			return false;
		}
		$ids = array_map( 'intval', (array) $value );
		_prime_post_caches( $ids, false, true );
		$format = $field['return_format'] ?? 'array';
		$out    = array();
		foreach ( $ids as $id ) {
			if ( 'attachment' !== get_post_type( $id ) ) {
				continue;
			}
			if ( 'url' === $format ) {
				$out[] = wp_get_attachment_url( $id );
			} elseif ( 'array' === $format ) {
				$out[] = self::attachment( $id );
			} else {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Post object: IDs or WP_Post objects, single or list as the field is configured.
	 *
	 * @param mixed               $value   Raw value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function postObject( mixed $value, mixed $post_id, array $field ): mixed {
		$value = self::numeric( $value );
		if ( 0 === $value ) {
			// A stored 0 (ACF wrote the string 'null' as 0) loads as false.
			return false;
		}
		if ( empty( $value ) ) {
			return $value;
		}
		if ( 'object' === ( $field['return_format'] ?? 'object' ) ) {
			if ( is_array( $value ) ) {
				return self::posts( $value );
			}
			return get_post( (int) $value );
		}
		return $value;
	}

	/**
	 * Page link: permalinks (archive URLs are kept as they are).
	 *
	 * @param mixed               $value   Raw value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function pageLink( mixed $value, mixed $post_id, array $field ): mixed {
		if ( empty( $value ) ) {
			return $value;
		}
		$one = static fn( mixed $v ): mixed => is_numeric( $v ) && (int) $v > 0 ? get_permalink( (int) $v ) : $v;
		return is_array( $value ) ? array_map( $one, $value ) : $one( $value );
	}

	/**
	 * Relationship: always a list, of IDs or WP_Post objects.
	 *
	 * @param mixed               $value   Raw value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function relationship( mixed $value, mixed $post_id, array $field ): mixed {
		if ( empty( $value ) ) {
			return array();
		}
		$ids = array_map( 'intval', (array) $value );
		return 'object' === ( $field['return_format'] ?? 'object' ) ? self::posts( $ids ) : $ids;
	}

	/**
	 * Taxonomy: term IDs or WP_Term objects; select and radio return one.
	 *
	 * @param mixed               $value   Raw value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function taxonomy( mixed $value, mixed $post_id, array $field ): mixed {
		if ( empty( $value ) ) {
			return false;
		}
		$ids = array_map( 'intval', (array) $value );
		if ( 'object' === ( $field['return_format'] ?? 'id' ) ) {
			$terms = array();
			foreach ( $ids as $id ) {
				$term = get_term( $id, (string) ( $field['taxonomy'] ?? '' ) );
				if ( $term instanceof \WP_Term ) {
					$terms[] = $term;
				}
			}
			$ids = $terms;
		}
		if ( in_array( $field['field_type'] ?? 'checkbox', array( 'select', 'radio' ), true ) ) {
			return array() === $ids ? false : reset( $ids );
		}
		return $ids;
	}

	/**
	 * User: IDs, WP_User objects or ACF's user array; single unless the field is multiple.
	 *
	 * @param mixed               $value   Raw value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function user( mixed $value, mixed $post_id, array $field ): mixed {
		if ( ! $value ) {
			return false;
		}
		$out = array();
		$ids = array_map( 'intval', (array) $value );
		cache_users( $ids );
		foreach ( $ids as $id ) {
			$user = get_userdata( $id );
			if ( ! $user ) {
				continue;
			}
			switch ( $field['return_format'] ?? 'array' ) {
				case 'object':
					$out[] = $user;
					break;
				case 'array':
					$out[] = array(
						'ID'               => $user->ID,
						'user_firstname'   => $user->user_firstname,
						'user_lastname'    => $user->user_lastname,
						'nickname'         => $user->nickname,
						'user_nicename'    => $user->user_nicename,
						'display_name'     => $user->display_name,
						'user_email'       => $user->user_email,
						'user_url'         => $user->user_url,
						'user_registered'  => $user->user_registered,
						'user_description' => $user->user_description,
						'user_avatar'      => get_avatar( $user ),
					);
					break;
				default:
					$out[] = $user->ID;
			}
		}
		if ( array() === $out ) {
			return false;
		}
		return empty( $field['multiple'] ) ? reset( $out ) : $out;
	}

	/**
	 * Link: the URL, or an array with title, url and target.
	 *
	 * @param mixed               $value   Raw value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function link( mixed $value, mixed $post_id, array $field ): mixed {
		if ( empty( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			$value = array( 'url' => $value );
		}
		$value = wp_parse_args(
			(array) $value,
			array(
				'title'  => '',
				'url'    => '',
				'target' => '',
			)
		);
		return 'url' === ( $field['return_format'] ?? 'array' ) ? $value['url'] : $value;
	}

	/**
	 * The attachment array of `acf_get_attachment()`.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,mixed>|false
	 */
	public static function attachment( int $id ): array|false {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return false;
		}
		$meta = wp_get_attachment_metadata( $post->ID );
		$mime = (string) $post->post_mime_type;
		$type = explode( '/', $mime );
		$file = get_attached_file( $post->ID );
		$out  = array(
			'ID'          => $post->ID,
			'id'          => $post->ID,
			'title'       => $post->post_title,
			'filename'    => wp_basename( (string) $file ),
			'filesize'    => 0,
			'url'         => wp_get_attachment_url( $post->ID ),
			'link'        => get_attachment_link( $post->ID ),
			'alt'         => get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			'author'      => $post->post_author,
			'description' => $post->post_content,
			'caption'     => $post->post_excerpt,
			'name'        => $post->post_name,
			'status'      => $post->post_status,
			'uploaded_to' => $post->post_parent,
			'date'        => $post->post_date_gmt,
			'modified'    => $post->post_modified_gmt,
			'menu_order'  => $post->menu_order,
			'mime_type'   => $mime,
			'type'        => $type[0],
			'subtype'     => $type[1] ?? '',
			'icon'        => wp_mime_type_icon( $post->ID ),
		);
		if ( $file && file_exists( $file ) ) {
			$out['filesize'] = (int) filesize( $file );
		}
		if ( 'image' === $type[0] && is_array( $meta ) ) {
			$out['width']  = $meta['width'] ?? 0;
			$out['height'] = $meta['height'] ?? 0;
			$sizes         = array();
			foreach ( get_intermediate_image_sizes() as $size ) {
				$src = wp_get_attachment_image_src( $post->ID, $size );
				if ( ! $src ) {
					continue;
				}
				$sizes[ $size ]             = $src[0];
				$sizes[ $size . '-width' ]  = $src[1];
				$sizes[ $size . '-height' ] = $src[2];
			}
			$out['sizes'] = $sizes;
		}
		return $out;
	}

	/**
	 * WP_Post objects for IDs, in the given order, skipping IDs that no longer exist.
	 *
	 * @param int[] $ids Post IDs.
	 * @return \WP_Post[]
	 */
	private static function posts( array $ids ): array {
		$ids = array_map( 'intval', $ids );
		_prime_post_caches( $ids, true, true );
		$out = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post ) {
				$out[] = $post;
			}
		}
		return $out;
	}

	/**
	 * `acf_get_numeric()`: numeric strings to integers, lists too; anything else is false.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function numeric( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( static fn( $v ) => is_numeric( $v ) ? (int) $v : $v, $value );
		}
		return is_numeric( $value ) ? (int) $value : false;
	}
}

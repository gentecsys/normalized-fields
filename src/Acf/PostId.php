<?php
/**
 * ACF `$post_id` conventions: validation, info and decoding.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the `$post_id` forms ACF accepts (false, int, 'option(s)', 'options_<lang>', 'term_5', 'user_3', 'comment_7',
 * 'widget_x', 'block_x', '<taxonomy>_5', WP objects) the way ACF does, and maps them to NF objects. The ACF filters on
 * the way (`acf/pre_load_post_id`, `acf/validate_post_id`, `acf/get_post_id_info`, `acf/decode_post_id`) fire as in ACF.
 */
final class PostId {

	/**
	 * Decoded types that have a meta store in ACF.
	 *
	 * @var string[]
	 */
	public const META_TYPES = array( 'post', 'term', 'user', 'comment', 'option' );

	/**
	 * The `$post_id` ACF reads for: the current post or queried object when empty, objects turned into ids, 'option'
	 * into 'options', and 'options' into 'options_<lang>' when the current language is not the default one.
	 *
	 * @param mixed $post_id Raw `$post_id`.
	 * @return mixed
	 */
	public static function valid( mixed $post_id = 0 ): mixed {
		$preload = apply_filters( 'acf/pre_load_post_id', null, $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( null !== $preload ) {
			return $preload;
		}
		$original = $post_id;
		if ( ! $post_id ) {
			$post_id = (int) get_the_ID();
			if ( ! $post_id ) {
				$post_id = get_queried_object();
			}
		}
		if ( is_object( $post_id ) ) {
			$post_id = self::fromObject( $post_id );
		}
		if ( 'option' === $post_id ) {
			$post_id = 'options';
		}
		if ( 'options' === $post_id ) {
			$default = apply_filters( 'acf/settings/default_language', '' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$current = apply_filters( 'acf/settings/current_language', '' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			if ( $current && $current !== $default ) {
				$post_id .= '_' . $current;
			}
		}
		return apply_filters( 'acf/validate_post_id', $post_id, $original ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Type and id of a `$post_id`, as `acf_get_post_id_info()` returns them: 'post', 'user', 'comment' or 'term' with an
	 * int id, or 'option' with the whole string.
	 *
	 * @param mixed $post_id `$post_id`.
	 * @return array{type:string,id:int|string}
	 */
	public static function info( mixed $post_id = 0 ): array {
		$info = array(
			'type' => 'post',
			'id'   => 0,
		);
		if ( ! $post_id ) {
			return $info;
		}
		if ( is_numeric( $post_id ) ) {
			$info['id'] = (int) $post_id;
		} elseif ( is_string( $post_id ) ) {
			$parts = explode( '_', $post_id );
			$id    = array_pop( $parts );
			$type  = implode( '_', $parts );
			$meta  = array( 'post', 'user', 'comment', 'term' );
			if ( ! in_array( $type, $meta, true ) && self::termMeta( $type ) ) {
				$type = 'term';
			}
			if ( is_numeric( $id ) && in_array( $type, $meta, true ) ) {
				$info['type'] = $type;
				$info['id']   = (int) $id;
			} else {
				$info['type'] = 'option';
				$info['id']   = $post_id;
			}
		}
		return apply_filters( 'acf/get_post_id_info', $info, $post_id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Decode a `$post_id` into the store ACF reads it from: post, term, user, comment, option, block, blog or woo_order.
	 *
	 * @param mixed $post_id `$post_id`.
	 * @return array{type:string,id:int|string}
	 */
	public static function decode( mixed $post_id = 0 ): array {
		$type = '';
		$id   = 0;
		if ( is_numeric( $post_id ) ) {
			$type = 'post';
			$id   = $post_id;
		} elseif ( is_string( $post_id ) ) {
			$i = strrpos( $post_id, '_' );
			if ( false !== $i && $i > 0 ) {
				$type = substr( $post_id, 0, $i );
				$id   = substr( $post_id, $i + 1 );
			} else {
				$type = $post_id;
				$id   = '';
			}
		} else {
			return array(
				'type' => $type,
				'id'   => $id,
			);
		}
		$numeric = is_numeric( $id );
		switch ( $type ) {
			case 'post':
			case 'attachment':
			case 'menu_item':
				$type = $numeric ? 'post' : 'option';
				break;
			case 'term':
			case 'menu':
				$type = $numeric ? 'term' : 'option';
				break;
			case 'comment':
			case 'user':
			case 'woo_order':
				$type = $numeric ? $type : 'option';
				break;
			case 'widget':
			case 'option':
				$type = 'option';
				break;
			case 'block':
				$type = 'block';
				break;
			case 'blog':
			case 'site':
				$type = $numeric ? ( taxonomy_exists( $type ) ? 'term' : 'blog' ) : 'option';
				break;
			default:
				$type = taxonomy_exists( $type ) && $numeric ? 'term' : 'option';
		}
		$id = in_array( $type, array( 'option', 'block' ), true ) ? $post_id : absint( $id );
		return apply_filters(
			'acf/decode_post_id', // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			array(
				'type' => $type,
				'id'   => $id,
			),
			$post_id
		);
	}

	/**
	 * The NF object behind a decoded `$post_id`: posts, terms, users and comments by id, and the 'options' page as
	 * option object 0. Other option ids ('options_fr', widgets, custom options pages), blocks and blogs are not stored by NF.
	 *
	 * @param array{type:string,id:int|string} $decoded Decoded `$post_id`.
	 * @return array{0:ObjectType,1:int}|null
	 */
	public static function object( array $decoded ): ?array {
		$map = array(
			'post'    => ObjectType::Post,
			'term'    => ObjectType::Term,
			'user'    => ObjectType::User,
			'comment' => ObjectType::Comment,
		);
		if ( isset( $map[ $decoded['type'] ] ) && (int) $decoded['id'] > 0 ) {
			return array( $map[ $decoded['type'] ], (int) $decoded['id'] );
		}
		if ( 'option' === $decoded['type'] && 'options' === $decoded['id'] ) {
			return array( ObjectType::Option, 0 );
		}
		return null;
	}

	/**
	 * `$post_id` of a WP object: post id, 'user_<id>', 'term_<id>', 'comment_<id>', or 0.
	 *
	 * @param object $item WP object.
	 * @return int|string
	 */
	private static function fromObject( object $item ): int|string {
		if ( isset( $item->post_type, $item->ID ) ) {
			return (int) $item->ID;
		}
		if ( isset( $item->roles, $item->ID ) ) {
			return 'user_' . $item->ID;
		}
		if ( isset( $item->taxonomy, $item->term_id ) ) {
			return 'term_' . $item->term_id;
		}
		if ( isset( $item->comment_ID ) ) {
			return 'comment_' . $item->comment_ID;
		}
		return 0;
	}

	/**
	 * Whether a prefix is a taxonomy with term meta, as `acf_isset_termmeta()` decides.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	private static function termMeta( string $taxonomy ): bool {
		if ( (int) get_option( 'db_version' ) < 34370 ) {
			return false;
		}
		return ! ( '' !== $taxonomy && ! taxonomy_exists( $taxonomy ) );
	}
}

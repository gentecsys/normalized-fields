<?php
/**
 * Answers Timber meta lookups from NF's ACF-compatible functions.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Timber;

/**
 * Serves the `timber/{post,term,user,comment}/pre_meta` filters (Timber 2) and, behind a setting,
 * the legacy `timber_*_get_meta*` filters (Timber 1.x).
 */
final class MetaProvider {

	/**
	 * Hook the Timber 2 filters, and the Timber 1.x ones when enabled.
	 *
	 * @param bool $legacy Also hook the Timber 1.x filters.
	 * @return void
	 */
	public function register( bool $legacy = false ): void {
		foreach ( array( 'post', 'term', 'user', 'comment' ) as $kind ) {
			add_filter( 'timber/' . $kind . '/pre_meta', array( $this, 'preMeta' ), 10, 5 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		if ( $legacy ) {
			foreach ( array( 'post', 'term', 'user' ) as $kind ) {
				add_filter( 'timber_' . $kind . '_get_meta_field', array( $this, 'legacyField' ), 10, 4 );
				add_filter( 'timber_' . $kind . '_get_meta', array( $this, 'legacyAll' ), 10, 3 );
			}
		}
	}

	/**
	 * Timber 2 `pre_meta`: the value of one field, or all fields when no name is given.
	 *
	 * @param mixed                $value      Value so far (null lets Timber read raw meta).
	 * @param int|string           $object_id  Object ID.
	 * @param string               $field_name Field name, empty for all fields.
	 * @param object|null          $timber_object     Timber object (Post, Term, User, Comment).
	 * @param array<string, mixed> $args       `format_value` and `transform_value`.
	 * @return mixed
	 */
	public function preMeta( $value, $object_id, $field_name = '', $timber_object = null, $args = array() ) {
		if ( ! function_exists( 'get_field' ) ) {
			return $value;
		}
		$args       = wp_parse_args(
			is_array( $args ) ? $args : array(),
			array(
				'format_value'    => true,
				'transform_value' => false,
			)
		);
		$format     = (bool) $args['format_value'];
		$acf_id     = $this->acfId( $object_id, $timber_object );
		$field_name = (string) $field_name;

		if ( '' === $field_name ) {
			$all = function_exists( 'get_fields' ) ? get_fields( $acf_id, $format ) : false;
			return is_array( $all ) ? $all : $value;
		}
		$result = get_field( $field_name, $acf_id, $format );
		if ( ! empty( $args['transform_value'] ) ) {
			$type = $this->fieldType( $field_name, $acf_id );
			if ( in_array( $type, array( 'date_picker', 'date_time_picker' ), true ) ) {
				$result = Transformer::date( get_field( $field_name, $acf_id, false ) );
			} else {
				$result = Transformer::transform( $result, $type );
			}
		}
		return $result;
	}

	/**
	 * Timber 1.x `timber_*_get_meta_field`.
	 *
	 * @param mixed       $value      Value so far.
	 * @param int|string  $object_id  Object ID.
	 * @param string      $field_name Field name.
	 * @param object|null $timber_object     Timber object.
	 * @return mixed
	 */
	public function legacyField( $value, $object_id, $field_name = '', $timber_object = null ) {
		return function_exists( 'get_field' ) ? get_field( (string) $field_name, $this->acfId( $object_id, $timber_object ) ) : $value;
	}

	/**
	 * Timber 1.x `timber_*_get_meta`.
	 *
	 * @param mixed       $meta      Meta so far.
	 * @param int|string  $object_id Object ID.
	 * @param object|null $timber_object    Timber object.
	 * @return mixed
	 */
	public function legacyAll( $meta, $object_id, $timber_object = null ) {
		if ( ! function_exists( 'get_fields' ) ) {
			return $meta;
		}
		$all = get_fields( $this->acfId( $object_id, $timber_object ) );
		return is_array( $all ) ? array_merge( is_array( $meta ) ? $meta : array(), $all ) : $meta;
	}

	/**
	 * The ACF `$post_id` for a Timber object: posts as is, terms `{taxonomy}_{id}`, users `user_{id}`, comments `comment_{id}`.
	 *
	 * @param int|string  $object_id Object ID.
	 * @param object|null $timber_object    Timber object.
	 * @return int|string
	 */
	private function acfId( $object_id, $timber_object ) {
		if ( is_string( $object_id ) && ! ctype_digit( $object_id ) ) {
			return $object_id;
		}
		$object_id    = (int) $object_id;
		$timber_class = is_object( $timber_object ) ? get_class( $timber_object ) : '';
		if ( $timber_object instanceof \WP_Term ) {
			return sanitize_key( $timber_object->taxonomy ) . '_' . $object_id;
		}
		if ( $timber_object instanceof \WP_User ) {
			return 'user_' . $object_id;
		}
		if ( $timber_object instanceof \WP_Comment ) {
			return 'comment_' . $object_id;
		}
		$short = substr( (string) strrchr( '\\' . $timber_class, '\\' ), 1 );
		if ( 'Term' === $short || is_subclass_of( $timber_class, 'Timber\\Term' ) ) {
			$taxonomy = is_object( $timber_object ) && isset( $timber_object->taxonomy ) ? sanitize_key( (string) $timber_object->taxonomy ) : '';
			return '' !== $taxonomy ? $taxonomy . '_' . $object_id : 'term_' . $object_id;
		}
		if ( 'User' === $short || is_subclass_of( $timber_class, 'Timber\\User' ) ) {
			return 'user_' . $object_id;
		}
		if ( 'Comment' === $short || is_subclass_of( $timber_class, 'Timber\\Comment' ) ) {
			return 'comment_' . $object_id;
		}
		return $object_id;
	}

	/**
	 * Field type from the unformatted field object.
	 *
	 * @param string     $field_name Field name.
	 * @param int|string $acf_id     ACF post ID.
	 * @return string
	 */
	private function fieldType( string $field_name, $acf_id ): string {
		if ( ! function_exists( 'get_field_object' ) ) {
			return '';
		}
		$timber_object = get_field_object( $field_name, $acf_id, false, false );
		return is_array( $timber_object ) && isset( $timber_object['type'] ) ? (string) $timber_object['type'] : '';
	}
}

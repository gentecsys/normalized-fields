<?php
/**
 * Type-based value conversion for Timber, as Timber applies to ACF values.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Timber;

/**
 * Converts formatted field values to Timber objects when Timber is loaded.
 */
final class Transformer {

	/**
	 * Transform a value by its field type.
	 *
	 * @param mixed  $value Formatted value.
	 * @param string $type  Field type.
	 * @return mixed
	 */
	public static function transform( $value, string $type ) {
		if ( ! class_exists( 'Timber\\Timber', false ) ) {
			return $value;
		}
		switch ( $type ) {
			case 'image':
				return self::one( $value, 'Timber\\Image' );
			case 'gallery':
				return is_array( $value ) ? array_map( static fn( $v ) => self::one( $v, 'Timber\\Image' ), $value ) : $value;
			case 'post_object':
			case 'page_link':
			case 'relationship':
				return self::posts( $value );
			case 'taxonomy':
				return self::many( $value, 'Timber\\Term' );
			case 'user':
				return self::many( $value, 'Timber\\User' );
			case 'date_picker':
			case 'date_time_picker':
				return is_string( $value ) && '' !== $value ? date_create_immutable( $value, wp_timezone() ) ?: $value : $value;
		}
		return $value;
	}

	/**
	 * One object through a Timber factory class (ID, WP_Post, WP_Term, WP_User or ACF image array).
	 *
	 * @param mixed  $value Value.
	 * @param string $class Timber class.
	 * @return mixed
	 */
	private static function one( $value, string $class ) {
		if ( is_array( $value ) && isset( $value['ID'] ) ) {
			$value = (int) $value['ID'];
		}
		if ( ( is_int( $value ) || $value instanceof \WP_Post || $value instanceof \WP_Term || $value instanceof \WP_User ) && class_exists( $class ) ) {
			return new $class( $value );
		}
		return $value;
	}

	/**
	 * Posts: one value or a list.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function posts( $value ) {
		if ( is_array( $value ) ) {
			return array_map( static fn( $v ) => self::posts( $v ), $value );
		}
		return ( $value instanceof \WP_Post || is_int( $value ) ) && class_exists( 'Timber\\Post' ) ? new \Timber\Post( $value ) : $value;
	}

	/**
	 * One value or a list, through a Timber class.
	 *
	 * @param mixed  $value Value.
	 * @param string $class Timber class.
	 * @return mixed
	 */
	private static function many( $value, string $class ) {
		if ( is_array( $value ) ) {
			return array_map( static fn( $v ) => self::one( $v, $class ), $value );
		}
		return self::one( $value, $class );
	}
}

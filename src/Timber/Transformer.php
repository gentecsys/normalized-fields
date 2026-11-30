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
			case 'relationship':
				return self::posts( $value );
			case 'taxonomy':
				return self::many( $value, 'Timber\\Term' );
			case 'user':
				return self::many( $value, 'Timber\\User' );
		}
		return $value;
	}

	/**
	 * A date from ACF's unformatted value (`Ymd` or `Y-m-d H:i:s`).
	 *
	 * @param mixed $raw Unformatted value.
	 * @return mixed
	 */
	public static function date( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return $raw;
		}
		foreach ( array( 'Ymd', 'Y-m-d H:i:s' ) as $format ) {
			$date = \DateTimeImmutable::createFromFormat( '!' . $format, $raw, wp_timezone() );
			if ( false !== $date ) {
				return $date;
			}
		}
		return $raw;
	}

	/**
	 * One object through a Timber factory class (ID, WP_Post, WP_Term, WP_User or ACF image array).
	 *
	 * @param mixed  $value Value.
	 * @param string $timber_class Timber class.
	 * @return mixed
	 */
	private static function one( $value, string $timber_class ) {
		if ( is_array( $value ) && isset( $value['ID'] ) ) {
			$value = (int) $value['ID'];
		}
		$factory = array(
			'Timber\\Image' => 'get_image',
			'Timber\\Term'  => 'get_term',
			'Timber\\User'  => 'get_user',
			'Timber\\Post'  => 'get_post',
		)[ $timber_class ] ?? '';
		if ( '' !== $factory && ( is_int( $value ) || $value instanceof \WP_Post || $value instanceof \WP_Term || $value instanceof \WP_User ) && is_callable( array( 'Timber\\Timber', $factory ) ) ) {
			$timber_object = call_user_func( array( 'Timber\\Timber', $factory ), $value );
			return $timber_object ?? $value;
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
		return self::one( $value, 'Timber\\Post' );
	}

	/**
	 * One value or a list, through a Timber class.
	 *
	 * @param mixed  $value Value.
	 * @param string $timber_class Timber class.
	 * @return mixed
	 */
	private static function many( $value, string $timber_class ) {
		if ( is_array( $value ) ) {
			return array_map( static fn( $v ) => self::one( $v, $timber_class ), $value );
		}
		return self::one( $value, $timber_class );
	}
}

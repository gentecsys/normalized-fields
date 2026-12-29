<?php
/**
 * Timber's `transform_value` conversions, applied to NF values as Timber applies them to ACF values.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Timber;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Callbacks of acf/format_value/type=..., which passes three arguments.

use Timber\Timber;

/**
 * `acf/format_value/type=...` callbacks used while a Timber `transform_value` lookup runs. Each receives the
 * unformatted value, like the formatter it replaces, and returns what Timber 2's ACF integration returns for that
 * type: `Timber\Attachment`, `Timber\Image`, a post collection, `Timber\Post`, `Timber\Term`, `Timber\User` or a date.
 */
final class Transformer {

	/**
	 * File field.
	 *
	 * @param mixed               $value   Unformatted value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public static function file( $value, $post_id, $field ) {
		return empty( $value ) ? false : Timber::get_attachment( $value );
	}

	/**
	 * Image field.
	 *
	 * @param mixed               $value   Unformatted value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public static function image( $value, $post_id, $field ) {
		return empty( $value ) ? false : Timber::get_image( $value );
	}

	/**
	 * Gallery field: a post collection of the images.
	 *
	 * @param mixed               $value   Unformatted value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public static function gallery( $value, $post_id, $field ) {
		return empty( $value ) ? false : Timber::get_posts( $value );
	}

	/**
	 * Date and date-time pickers: a DateTimeImmutable in the site's timezone.
	 *
	 * @param mixed               $value   Unformatted value (`Ymd` or `Y-m-d H:i:s`).
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public static function date( $value, $post_id, $field ) {
		if ( ! $value ) {
			return $value;
		}
		// As acf_format_date(): a number that is not `Ymd` is a Unix timestamp, anything else is parsed.
		$time = is_numeric( $value ) && 8 !== strlen( (string) $value ) ? (int) $value : strtotime( (string) $value );
		return new \DateTimeImmutable( date_i18n( 'Y-m-d H:i:s', (int) $time ), wp_timezone() );
	}

	/**
	 * Post object field: one post, or a collection when the field allows several.
	 *
	 * @param mixed               $value   Unformatted value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public static function postObject( $value, $post_id, $field ) {
		if ( empty( $value ) ) {
			return false;
		}
		return empty( $field['multiple'] ) ? Timber::get_post( $value ) : Timber::get_posts( $value );
	}

	/**
	 * Relationship field: a post collection.
	 *
	 * @param mixed               $value   Unformatted value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public static function relationship( $value, $post_id, $field ) {
		return empty( $value ) ? false : Timber::get_posts( $value );
	}

	/**
	 * Taxonomy field: one term for select and radio, else a list of terms.
	 *
	 * @param mixed               $value   Unformatted value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public static function taxonomy( $value, $post_id, $field ) {
		if ( empty( $value ) ) {
			return false;
		}
		if ( in_array( $field['field_type'] ?? '', array( 'select', 'radio' ), true ) ) {
			// One term; the stored value may be a one-item list, as ACF's own formatter allows.
			return Timber::get_term( (int) ( is_array( $value ) ? reset( $value ) : $value ) );
		}
		// Integers: Timber reads a list of strings as taxonomy names, and stored term IDs can be numeric strings.
		return Timber::get_terms( array_map( 'intval', (array) $value ) );
	}

	/**
	 * User field: one user, or a list when the field allows several.
	 *
	 * @param mixed               $value   Unformatted value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public static function user( $value, $post_id, $field ) {
		if ( empty( $value ) ) {
			return false;
		}
		return empty( $field['multiple'] ) ? Timber::get_user( (int) $value ) : Timber::get_users( array_map( 'intval', (array) $value ) );
	}
}

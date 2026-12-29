<?php
/**
 * Number and range value limits: numeric, minimum and maximum.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Checks a submitted number or range value against the field's `min` and `max`, with ACF's wording.
 */
final class NumberLimits {

	/**
	 * Error message for a number or range value, or null when valid. An empty value is always allowed here; the
	 * required rule is checked separately.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Submitted value.
	 * @return string|null
	 */
	public static function error( array $field, mixed $value ): ?string {
		if ( ! in_array( $field['type'] ?? '', array( 'number', 'range' ), true ) || null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( trim( $value ) ) ) ) {
			return __( 'Value must be a number', 'normalized-fields' );
		}
		$number = (float) ( is_string( $value ) ? trim( $value ) : $value );
		$min    = $field['min'] ?? '';
		$max    = $field['max'] ?? '';
		if ( is_numeric( $min ) && $number < (float) $min ) {
			/* translators: %s: minimum value. */
			return sprintf( __( 'Value must be equal to or higher than %s', 'normalized-fields' ), (string) $min );
		}
		if ( is_numeric( $max ) && $number > (float) $max ) {
			/* translators: %s: maximum value. */
			return sprintf( __( 'Value must be equal to or lower than %s', 'normalized-fields' ), (string) $max );
		}
		return null;
	}
}

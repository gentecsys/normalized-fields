<?php
/**
 * Checks a model's JSON output against the schema it was asked to follow.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Ai;

/**
 * Model output is data, never code. Anything outside the schema is rejected, not repaired.
 */
final class ResponseValidator {

	/**
	 * Decode a model response and validate it against an object schema.
	 *
	 * @param string              $json   Raw model output.
	 * @param array<string,mixed> $schema Object schema from SchemaBuilder.
	 * @return array<string,mixed>|\WP_Error The values, or an error.
	 */
	public function parse( string $json, array $schema ): array|\WP_Error {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || ( array_is_list( $data ) && array() !== $data ) ) {
			return new \WP_Error( 'nf_ai_invalid_output', __( 'The model did not return a JSON object.', 'normalized-fields' ) );
		}
		$properties = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		foreach ( $data as $name => $value ) {
			$name = (string) $name;
			if ( ! isset( $properties[ $name ] ) || ! is_array( $properties[ $name ] ) ) {
				/* translators: %s: field name. */
				return new \WP_Error( 'nf_ai_invalid_output', sprintf( __( 'The model returned a value for "%s", which was not asked for.', 'normalized-fields' ), $name ) );
			}
			if ( ! $this->valid( $value, $properties[ $name ] ) ) {
				/* translators: %s: field name. */
				return new \WP_Error( 'nf_ai_invalid_output', sprintf( __( 'The value for "%s" does not fit the field.', 'normalized-fields' ), $name ) );
			}
		}
		return $data;
	}

	/**
	 * Whether a value fits a field schema.
	 *
	 * @param mixed               $value  Value.
	 * @param array<string,mixed> $schema Field schema.
	 * @return bool
	 */
	public function valid( mixed $value, array $schema ): bool {
		switch ( $schema['type'] ?? '' ) {
			case 'string':
				if ( ! is_string( $value ) ) {
					return false;
				}
				if ( isset( $schema['maxLength'] ) && mb_strlen( $value ) > (int) $schema['maxLength'] ) {
					return false;
				}
				if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
					return false;
				}
				return ! isset( $schema['pattern'] ) || 1 === preg_match( '/' . str_replace( '/', '\/', (string) $schema['pattern'] ) . '/', $value );
			case 'number':
				if ( ! is_int( $value ) && ! is_float( $value ) ) {
					return false;
				}
				return ( ! isset( $schema['minimum'] ) || $value >= $schema['minimum'] ) && ( ! isset( $schema['maximum'] ) || $value <= $schema['maximum'] );
			case 'boolean':
				return is_bool( $value );
			case 'array':
				if ( ! is_array( $value ) || ! array_is_list( $value ) || ! isset( $schema['items'] ) || ! is_array( $schema['items'] ) ) {
					return false;
				}
				foreach ( $value as $item ) {
					if ( ! $this->valid( $item, $schema['items'] ) ) {
						return false;
					}
				}
				return true;
		}
		return false;
	}
}

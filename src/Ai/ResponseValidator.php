<?php
/**
 * Checks a model's JSON output against the schema it was asked to follow.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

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
			return new \WP_Error( 'nfields_ai_invalid_output', __( 'The model did not return a JSON object.', 'normalized-fields' ) );
		}
		$properties = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		foreach ( $data as $name => $value ) {
			$name = (string) $name;
			if ( ! isset( $properties[ $name ] ) || ! is_array( $properties[ $name ] ) ) {
				/* translators: %s: field name. */
				return new \WP_Error( 'nfields_ai_invalid_output', sprintf( __( 'The model returned a value for "%s", which was not asked for.', 'normalized-fields' ), $name ) );
			}
			if ( ! $this->valid( $value, $properties[ $name ] ) ) {
				/* translators: %s: field name. */
				return new \WP_Error( 'nfields_ai_invalid_output', sprintf( __( 'The value for "%s" does not fit the field.', 'normalized-fields' ), $name ) );
			}
		}
		return $data;
	}

	/**
	 * Markup in validated values: rich-text fields keep only the HTML allowed in post content; any HTML in a plain
	 * text, textarea or URL field rejects the answer.
	 *
	 * @param array<string,mixed>            $values Validated values by field name.
	 * @param array<int,array<string,mixed>> $fields Field definitions the values are for.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function markup( array $values, array $fields ): array|\WP_Error {
		$types = array();
		foreach ( $fields as $field ) {
			$types[ (string) ( $field['name'] ?? '' ) ] = (string) ( $field['type'] ?? '' );
		}
		foreach ( $values as $name => $value ) {
			$type = $types[ (string) $name ] ?? '';
			if ( ! is_string( $value ) ) {
				continue;
			}
			if ( 'wysiwyg' === $type ) {
				$values[ $name ] = wp_kses_post( $value );
			} elseif ( in_array( $type, array( 'text', 'textarea', 'url' ), true ) && 1 === preg_match( '/<\s*\/?\s*[a-z!?]/i', $value ) ) {
				/* translators: %s: field name. */
				return new \WP_Error( 'nfields_ai_invalid_output', sprintf( __( 'The value for "%s" contains HTML, which the field does not take.', 'normalized-fields' ), (string) $name ) );
			}
		}
		return $values;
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
				// D: `$` matches only at the very end, so a trailing newline is not accepted.
				return ! isset( $schema['pattern'] ) || 1 === preg_match( '/' . str_replace( '/', '\/', (string) $schema['pattern'] ) . '/Du', $value );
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

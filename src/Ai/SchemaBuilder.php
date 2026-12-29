<?php
/**
 * Builds the JSON schema a model must follow for a set of fields.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Ai;

/**
 * One property per supported field. Fields of other types are left out, so a model is never asked for them.
 * Patterns use the syntax JSON Schema shares with ECMA-262 (`^`, `$`, `\d`), which every provider understands.
 */
final class SchemaBuilder {

	/**
	 * Schema of one field, or null for a type the AI features do not fill.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return array<string,mixed>|null
	 */
	public function forField( array $field ): ?array {
		$type    = (string) ( $field['type'] ?? '' );
		$choices = isset( $field['choices'] ) && is_array( $field['choices'] ) ? array_map( 'strval', array_keys( $field['choices'] ) ) : array();
		switch ( $type ) {
			case 'text':
			case 'textarea':
			case 'wysiwyg':
				$schema = array( 'type' => 'string' );
				$max    = isset( $field['maxlength'] ) ? absint( $field['maxlength'] ) : 0;
				if ( $max > 0 ) {
					$schema['maxLength'] = $max;
				}
				return $schema;
			case 'url':
				return array(
					'type'      => 'string',
					'maxLength' => 2048,
					'pattern'   => '^https?://[^\s]+$',
				);
			case 'number':
			case 'range':
				$schema = array( 'type' => 'number' );
				foreach ( array(
					'min' => 'minimum',
					'max' => 'maximum',
				) as $key => $word ) {
					if ( isset( $field[ $key ] ) && is_numeric( $field[ $key ] ) ) {
						$schema[ $word ] = $field[ $key ] + 0;
					}
				}
				return $schema;
			case 'true_false':
				return array( 'type' => 'boolean' );
			case 'select':
			case 'radio':
			case 'button_group':
				if ( array() === $choices ) {
					return null;
				}
				if ( 'select' === $type && ! empty( $field['multiple'] ) ) {
					return array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => $choices,
						),
					);
				}
				return array(
					'type' => 'string',
					'enum' => $choices,
				);
			case 'checkbox':
				return array() === $choices ? null : array(
					'type'  => 'array',
					'items' => array(
						'type' => 'string',
						'enum' => $choices,
					),
				);
			case 'date_picker':
				return array(
					'type'    => 'string',
					'pattern' => '^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$',
				);
			case 'date_time_picker':
				return array(
					'type'    => 'string',
					'pattern' => '^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01]) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d$',
				);
			case 'time_picker':
				return array(
					'type'    => 'string',
					'pattern' => '^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$',
				);
		}
		return null;
	}

	/**
	 * Object schema for a list of fields, keyed by field name. Every property is optional.
	 *
	 * @param array<int,array<string,mixed>> $fields Field definitions.
	 * @return array<string,mixed>
	 */
	public function forFields( array $fields ): array {
		$properties = array();
		foreach ( $fields as $field ) {
			$schema = $this->forField( $field );
			$name   = (string) ( $field['name'] ?? '' );
			if ( null !== $schema && '' !== $name ) {
				$properties[ $name ] = $schema;
			}
		}
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
	}
}

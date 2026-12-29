<?php
/**
 * ACF's filters on field definitions, for sites without ACF.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Fires `acf/load_field`, `acf/prepare_field` and `acf/update_field` with their `/type=`, `/name=` and `/key=`
 * variations, in ACF's order. A field's key, and in a form its name and type too, stay what they are: values are stored by them.
 */
final class FieldHooks {

	/**
	 * Run a filter and its variations.
	 *
	 * @param string              $hook  Hook name.
	 * @param array<string,mixed> $field Field.
	 * @return mixed What the callbacks return; a value that is no field stops the variations.
	 */
	private static function run( string $hook, array $field ): mixed {
		$out = apply_filters( $hook, $field ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound,WordPress.NamingConventions.ValidHookName -- ACF's hooks.
		foreach ( array( 'type', 'name', 'key' ) as $variation ) {
			if ( ! is_array( $out ) ) {
				return $out;
			}
			$value = $out[ '_' . $variation ] ?? $out[ $variation ] ?? null;
			if ( is_scalar( $value ) ) {
				$out = apply_filters( "{$hook}/{$variation}={$value}", $out ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound,WordPress.NamingConventions.ValidHookName -- ACF's hooks.
			}
		}
		return $out;
	}

	/**
	 * A definition as templates, forms and REST see it.
	 *
	 * @param array<string,mixed> $field Registered field.
	 * @return array<string,mixed>|false False when a callback removed the field.
	 */
	public static function load( array $field ): array|false {
		$out = self::run( 'acf/load_field', $field );
		if ( ! is_array( $out ) ) {
			return false;
		}
		$out['key'] = $field['key'];
		return $out;
	}

	/**
	 * A field about to be shown in a form, with the value it shows under `value`.
	 *
	 * @param array<string,mixed> $field Field.
	 * @param mixed               $value Value the form shows; null for a sub-field, which is prepared once for all rows.
	 * @return array<string,mixed>|false False when a callback hides the field.
	 */
	public static function prepare( array $field, mixed $value = null ): array|false {
		$key  = (string) $field['key'];
		$form = array(
			'prefix'   => 'acf',
			'id'       => 'acf-' . $key,
			'class'    => '',
			'_prepare' => true,
		);
		$out  = self::run(
			'acf/prepare_field',
			array_merge(
				$field,
				$form,
				array(
					'name'  => 'acf[' . $key . ']',
					'_name' => (string) ( $field['name'] ?? '' ),
					'value' => $value,
				)
			)
		);
		if ( ! is_array( $out ) ) {
			return false;
		}
		$out          = array_merge( array_diff_key( $out, $form ), array_intersect_key( $field, $form + array_flip( array( 'key', 'name', '_name', 'type' ) ) ) );
		$out['value'] = $out['value'] ?? null;
		if ( is_array( $out['sub_fields'] ?? null ) ) {
			$out['sub_fields'] = self::prepareSubFields( $out['sub_fields'] );
		}
		return $out;
	}

	/**
	 * Sub-fields of a Series or group as a form shows them, without the hidden ones.
	 *
	 * @param array<int,mixed> $fields Sub-fields.
	 * @return array<int,array<string,mixed>>
	 */
	private static function prepareSubFields( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$field = is_array( $field ) ? self::prepare( $field ) : false;
			if ( false !== $field ) {
				unset( $field['value'] );
				$out[] = $field;
			}
		}
		return $out;
	}

	/**
	 * The field with hidden sub-fields no longer required: nobody can fill them in.
	 *
	 * @param array<string,mixed> $field Field.
	 * @return array<string,mixed>
	 */
	public static function withoutHiddenRules( array $field ): array {
		foreach ( is_array( $field['sub_fields'] ?? null ) ? $field['sub_fields'] : array() as $i => $sub ) {
			if ( ! is_array( $sub ) ) {
				continue;
			}
			if ( ! empty( $sub['required'] ) && false === self::prepare( $sub ) ) {
				$sub['required'] = 0;
			}
			$field['sub_fields'][ $i ] = self::withoutHiddenRules( $sub );
		}
		return $field;
	}

	/**
	 * Fields about to be stored with their collection, through every level.
	 *
	 * @param mixed $fields Fields.
	 * @return mixed
	 */
	public static function update( mixed $fields ): mixed {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		foreach ( $fields as $i => $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$out = self::run( 'acf/update_field', $field );
			if ( ! is_array( $out ) ) {
				continue;
			}
			$out['key'] = $field['key'];
			if ( isset( $out['sub_fields'] ) ) {
				$out['sub_fields'] = self::update( $out['sub_fields'] );
			}
			$fields[ $i ] = $out;
		}
		return $fields;
	}

	/**
	 * Whether a form shows the field as one that can't be used: `disabled` set for the whole field. An array lists
	 * single choices, as in ACF.
	 *
	 * @param array<string,mixed> $field Field.
	 * @return bool
	 */
	public static function isDisabled( array $field ): bool {
		return ! empty( $field['disabled'] ) && ! is_array( $field['disabled'] );
	}
}

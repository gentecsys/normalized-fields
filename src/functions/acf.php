<?php
/**
 * ACF procedural proxy. Thin wrappers over `NF\Acf` classes; no logic here (ADR-0010).
 * Every function is guarded so real ACF, when active, keeps its own.
 *
 * @package NF
 */

declare(strict_types=1);

// No ABSPATH guard: Composer CLI tools load this file outside WordPress, and it only declares guarded functions.

if ( ! function_exists( 'acf_add_local_field_group' ) ) {
	/**
	 * Register a field group (and its `fields`) in memory.
	 *
	 * @param array<string,mixed> $field_group ACF field group array.
	 * @return array<string,mixed>|false
	 */
	function acf_add_local_field_group( $field_group ) {
		return \NF\Plugin::localRegistry()->addGroup( (array) $field_group );
	}
}

if ( ! function_exists( 'acf_add_local_field' ) ) {
	/**
	 * Register one field in memory; `parent` is a group or field key.
	 *
	 * @param array<string,mixed> $field ACF field array.
	 * @return array<string,mixed>|false
	 */
	function acf_add_local_field( $field ) {
		return \NF\Plugin::localRegistry()->addField( (array) $field );
	}
}

if ( ! function_exists( 'acf_get_field_groups' ) ) {
	/**
	 * Field groups, optionally filtered by screen params such as `post_type`.
	 *
	 * @param array<string,mixed> $filter Filter.
	 * @return array<int,array<string,mixed>>
	 */
	function acf_get_field_groups( $filter = array() ) {
		return \NF\Plugin::localRegistry()->groups( (array) $filter );
	}
}

if ( ! function_exists( 'acf_get_field_group' ) ) {
	/**
	 * A field group by key.
	 *
	 * @param mixed $id Group key.
	 * @return array<string,mixed>|false
	 */
	function acf_get_field_group( $id = 0 ) {
		return is_string( $id ) ? \NF\Plugin::localRegistry()->group( $id ) : false;
	}
}

if ( ! function_exists( 'acf_get_fields' ) ) {
	/**
	 * Direct child fields of a group or container field (array or key).
	 *
	 * @param mixed $parent Group/field array or key.
	 * @return array<int,array<string,mixed>>|false
	 */
	function acf_get_fields( $parent = false ) {
		$key = is_array( $parent ) ? (string) ( $parent['key'] ?? '' ) : ( is_string( $parent ) ? $parent : '' );
		return '' === $key ? false : \NF\Plugin::localRegistry()->fields( $key );
	}
}

if ( ! function_exists( 'acf_get_field' ) ) {
	/**
	 * A field by key or name.
	 *
	 * @param mixed $selector Field key or name.
	 * @return array<string,mixed>|false
	 */
	function acf_get_field( $selector = '' ) {
		return is_string( $selector ) && '' !== $selector ? \NF\Plugin::localRegistry()->field( $selector ) : false;
	}
}

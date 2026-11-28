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
	 * @param mixed $owner Group/field array or key.
	 * @return array<int,array<string,mixed>>|false
	 */
	function acf_get_fields( $owner = false ) {
		$key = is_array( $owner ) ? (string) ( $owner['key'] ?? '' ) : ( is_string( $owner ) ? $owner : '' );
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

if ( ! function_exists( 'get_field' ) ) {
	/**
	 * A field's value for an object.
	 *
	 * @param mixed $selector     Field name or key.
	 * @param mixed $post_id      ACF post ID: false (current), int, 'option(s)', 'term_5', 'user_3', 'comment_7', or a WP object.
	 * @param mixed $format_value Format the value per the field's settings.
	 * @param mixed $escape_html  Return HTML-safe output (needs $format_value).
	 * @return mixed
	 */
	function get_field( $selector, $post_id = false, $format_value = true, $escape_html = false ) {
		return \NF\Plugin::reader()->getField( $selector, $post_id, $format_value, $escape_html );
	}
}

if ( ! function_exists( 'the_field' ) ) {
	/**
	 * Echo a field's value; lists are joined with ', '.
	 *
	 * @param mixed $selector     Field name or key.
	 * @param mixed $post_id      ACF post ID.
	 * @param mixed $format_value Format the value.
	 * @return void
	 */
	function the_field( $selector, $post_id = false, $format_value = true ) {
		\NF\Plugin::reader()->theField( $selector, $post_id, $format_value );
	}
}

if ( ! function_exists( 'get_field_object' ) ) {
	/**
	 * A field's settings with its value under 'value'.
	 *
	 * @param mixed $selector     Field name or key.
	 * @param mixed $post_id      ACF post ID.
	 * @param mixed $format_value Format the value.
	 * @param mixed $load_value   Load the value.
	 * @param mixed $escape_html  Return HTML-safe output (needs $format_value).
	 * @return array<string,mixed>|false
	 */
	function get_field_object( $selector, $post_id = false, $format_value = true, $load_value = true, $escape_html = false ) {
		return \NF\Plugin::reader()->getFieldObject( $selector, $post_id, $format_value, $load_value, $escape_html );
	}
}

if ( ! function_exists( 'get_field_objects' ) ) {
	/**
	 * Every field stored on an object, with values, keyed by name.
	 *
	 * @param mixed $post_id      ACF post ID.
	 * @param mixed $format_value Format the values.
	 * @param mixed $load_value   Load the values.
	 * @param mixed $escape_html  Return HTML-safe output (needs $format_value).
	 * @return array<string,array<string,mixed>>|false
	 */
	function get_field_objects( $post_id = false, $format_value = true, $load_value = true, $escape_html = false ) {
		return \NF\Plugin::reader()->getFieldObjects( $post_id, $format_value, $load_value, $escape_html );
	}
}

if ( ! function_exists( 'get_fields' ) ) {
	/**
	 * Every field value stored on an object, keyed by name.
	 *
	 * @param mixed $post_id      ACF post ID.
	 * @param mixed $format_value Format the values.
	 * @param mixed $escape_html  Return HTML-safe output (needs $format_value).
	 * @return array<string,mixed>|false
	 */
	function get_fields( $post_id = false, $format_value = true, $escape_html = false ) {
		return \NF\Plugin::reader()->getFields( $post_id, $format_value, $escape_html );
	}
}

if ( ! function_exists( 'acf_get_valid_post_id' ) ) {
	/**
	 * The `$post_id` ACF reads for (current post or queried object when empty, objects as ids, 'option' as 'options').
	 *
	 * @param mixed $post_id ACF post ID.
	 * @return mixed
	 */
	function acf_get_valid_post_id( $post_id = 0 ) {
		return \NF\Acf\PostId::valid( $post_id );
	}
}

if ( ! function_exists( 'acf_get_post_id_info' ) ) {
	/**
	 * Type ('post', 'term', 'user', 'comment' or 'option') and id of a `$post_id`.
	 *
	 * @param mixed $post_id ACF post ID.
	 * @return array{type:string,id:int|string}
	 */
	function acf_get_post_id_info( $post_id = 0 ) {
		return \NF\Acf\PostId::info( $post_id );
	}
}

if ( ! function_exists( 'acf_format_value' ) ) {
	/**
	 * Format a raw value for templates through `acf/format_value`.
	 *
	 * @param mixed               $value       Raw value.
	 * @param mixed               $post_id     ACF post ID.
	 * @param array<string,mixed> $field       Field.
	 * @param bool                $escape_html Ask for HTML-safe output.
	 * @return mixed
	 */
	function acf_format_value( $value, $post_id, $field, $escape_html = false ) {
		return \NF\Plugin::reader()->format( $value, $post_id, (array) $field, (bool) $escape_html );
	}
}

if ( ! function_exists( 'acf_esc_html' ) ) {
	/**
	 * HTML filtered to the tags allowed in post content; false for non-scalars.
	 *
	 * @param mixed $value Value.
	 * @return string|false
	 */
	function acf_esc_html( $value = '' ) {
		return \NF\Acf\Formatters::escHtml( $value );
	}
}

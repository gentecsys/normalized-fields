<?php
/**
 * ACF procedural proxy. Thin wrappers over `NFields\Acf` classes; no logic here (ADR-0010).
 * Every function is guarded so real ACF, when active, keeps its own.
 *
 * @package NF
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'acf_add_local_field_group' ) ) {
	/**
	 * Register a field group (and its `fields`) in memory.
	 *
	 * @param array<string,mixed> $field_group ACF field group array.
	 * @return array<string,mixed>|false
	 */
	function acf_add_local_field_group( $field_group ) {
		return \NFields\Plugin::localRegistry()->addGroup( (array) $field_group );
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
		return \NFields\Plugin::localRegistry()->addField( (array) $field );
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
		return \NFields\Plugin::localRegistry()->groups( (array) $filter );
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
		return is_string( $id ) ? \NFields\Plugin::localRegistry()->group( $id ) : false;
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
		return '' === $key ? false : \NFields\Plugin::localRegistry()->loadedFields( $key );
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
		return is_string( $selector ) && '' !== $selector ? \NFields\Plugin::localRegistry()->loaded( $selector ) : false;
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
		return \NFields\Plugin::reader()->getField( $selector, $post_id, $format_value, $escape_html );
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
		\NFields\Plugin::reader()->theField( $selector, $post_id, $format_value );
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
		return \NFields\Plugin::reader()->getFieldObject( $selector, $post_id, $format_value, $load_value, $escape_html );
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
		return \NFields\Plugin::reader()->getFieldObjects( $post_id, $format_value, $load_value, $escape_html );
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
		return \NFields\Plugin::reader()->getFields( $post_id, $format_value, $escape_html );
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
		return \NFields\Acf\PostId::valid( $post_id );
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
		return \NFields\Acf\PostId::info( $post_id );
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
		return \NFields\Plugin::reader()->format( $value, $post_id, (array) $field, (bool) $escape_html );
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
		return \NFields\Acf\Formatters::escHtml( $value );
	}
}

if ( ! function_exists( 'have_rows' ) ) {
	/**
	 * Whether the loop has a next row.
	 *
	 * @param mixed $selector Argument.
	 * @param mixed $post_id Argument.
	 * @return bool
	 */
	function have_rows( $selector, $post_id = false ) {
		return \NFields\Plugin::loop()->haveRows( $selector, $post_id );
	}
}

if ( ! function_exists( 'the_row' ) ) {
	/**
	 * Step to the next row.
	 *
	 * @param mixed $format Argument.
	 * @return mixed
	 */
	function the_row( $format = false ) {
		return \NFields\Plugin::loop()->theRow( $format );
	}
}

if ( ! function_exists( 'get_row' ) ) {
	/**
	 * The current row.
	 *
	 * @param mixed $format Argument.
	 * @return mixed
	 */
	function get_row( $format = false ) {
		return \NFields\Plugin::loop()->getRow( $format );
	}
}

if ( ! function_exists( 'get_row_index' ) ) {
	/**
	 * 1-based index of the current row.
	 *
	 * @return int
	 */
	function get_row_index() {
		return \NFields\Plugin::loop()->rowIndex();
	}
}

if ( ! function_exists( 'reset_rows' ) ) {
	/**
	 * Drop every loop.
	 *
	 * @return void
	 */
	function reset_rows() {
		\NFields\Plugin::loop()->reset();
	}
}

if ( ! function_exists( 'get_sub_field' ) ) {
	/**
	 * A sub-field value in the current row.
	 *
	 * @param mixed $selector Argument.
	 * @param mixed $format_value Argument.
	 * @param mixed $escape_html Argument.
	 * @return mixed
	 */
	function get_sub_field( $selector = '', $format_value = true, $escape_html = false ) {
		return \NFields\Plugin::loop()->getSubField( $selector, $format_value, $escape_html );
	}
}

if ( ! function_exists( 'the_sub_field' ) ) {
	/**
	 * Echo a sub-field value.
	 *
	 * @param mixed $selector Argument.
	 * @param mixed $format_value Argument.
	 * @return void
	 */
	function the_sub_field( $selector = '', $format_value = true ) {
		\NFields\Plugin::loop()->theSubField( $selector, $format_value );
	}
}

if ( ! function_exists( 'get_sub_field_object' ) ) {
	/**
	 * A sub-field definition with its value.
	 *
	 * @param mixed $selector Argument.
	 * @param mixed $format_value Argument.
	 * @param mixed $load_value Argument.
	 * @param mixed $escape_html Argument.
	 * @return mixed
	 */
	function get_sub_field_object( $selector = '', $format_value = true, $load_value = true, $escape_html = false ) {
		return \NFields\Plugin::loop()->subFieldObject( $selector, $format_value, $load_value, $escape_html );
	}
}

if ( ! function_exists( 'has_sub_field' ) ) {
	/**
	 * Alias of have_rows() (ACF 4 name).
	 *
	 * @param mixed $selector Field name or key.
	 * @param mixed $post_id  ACF post ID.
	 * @return bool
	 */
	function has_sub_field( $selector, $post_id = false ) {
		return \NFields\Plugin::loop()->haveRows( $selector, $post_id );
	}
}

if ( ! function_exists( 'update_field' ) ) {
	/**
	 * Update a field value (null deletes).
	 *
	 * @param mixed $selector Field name or key.
	 * @param mixed $value Value.
	 * @param mixed $post_id ACF post ID.
	 * @return bool
	 */
	function update_field( $selector, $value, $post_id = false ) {
		return \NFields\Plugin::writer()->updateField( $selector, $value, $post_id );
	}
}

if ( ! function_exists( 'delete_field' ) ) {
	/**
	 * Delete a field value.
	 *
	 * @param mixed $selector Field name or key.
	 * @param mixed $post_id ACF post ID.
	 * @return bool
	 */
	function delete_field( $selector, $post_id = false ) {
		return \NFields\Plugin::writer()->deleteField( $selector, $post_id );
	}
}

if ( ! function_exists( 'add_row' ) ) {
	/**
	 * Append a row to a Series; returns its 1-based index.
	 *
	 * @param mixed $selector Series name or key.
	 * @param mixed $row Sub-field values.
	 * @param mixed $post_id ACF post ID.
	 * @return int|false
	 */
	function add_row( $selector, $row = false, $post_id = false ) {
		return \NFields\Plugin::writer()->addRow( $selector, $row, $post_id );
	}
}

if ( ! function_exists( 'update_row' ) ) {
	/**
	 * Merge values into a Series row.
	 *
	 * @param mixed $selector Series name or key.
	 * @param mixed $i Row number, 1-based.
	 * @param mixed $row Sub-field values.
	 * @param mixed $post_id ACF post ID.
	 * @return bool
	 */
	function update_row( $selector, $i = 1, $row = false, $post_id = false ) {
		return \NFields\Plugin::writer()->updateRow( $selector, $i, $row, $post_id );
	}
}

if ( ! function_exists( 'delete_row' ) ) {
	/**
	 * Delete a Series row.
	 *
	 * @param mixed $selector Series name or key.
	 * @param mixed $i Row number, 1-based.
	 * @param mixed $post_id ACF post ID.
	 * @return bool
	 */
	function delete_row( $selector, $i = 1, $post_id = false ) {
		return \NFields\Plugin::writer()->deleteRow( $selector, $i, $post_id );
	}
}

if ( ! function_exists( 'update_sub_field' ) ) {
	/**
	 * Update a sub-field of the current loop row, or of an explicit row.
	 *
	 * @param mixed $selector Sub-field name or key, or array( series, row, sub-field ).
	 * @param mixed $value Value.
	 * @param mixed $post_id ACF post ID.
	 * @return bool
	 */
	function update_sub_field( $selector, $value, $post_id = false ) {
		return \NFields\Plugin::writer()->updateSubField( $selector, $value, $post_id );
	}
}

if ( ! function_exists( 'add_sub_row' ) ) {
	/**
	 * Append a nested row (nested Series are not stored yet: false).
	 *
	 * @param mixed $selector Path.
	 * @param mixed $row Row.
	 * @param mixed $post_id ACF post ID.
	 * @return bool
	 */
	function add_sub_row( $selector, $row = false, $post_id = false ) {
		return \NFields\Plugin::writer()->addSubRow( $selector, $row, $post_id );
	}
}

if ( ! function_exists( 'delete_sub_row' ) ) {
	/**
	 * Delete a nested row (nested Series are not stored yet: false).
	 *
	 * @param mixed $selector Path.
	 * @param mixed $i Row number.
	 * @param mixed $post_id ACF post ID.
	 * @return bool
	 */
	function delete_sub_row( $selector, $i = 1, $post_id = false ) {
		return \NFields\Plugin::writer()->deleteSubRow( $selector, $i, $post_id );
	}
}

if ( ! function_exists( 'acf_update_values' ) ) {
	/**
	 * Update values keyed by field key.
	 *
	 * @param mixed $values Values keyed by field key.
	 * @param mixed $post_id ACF post ID.
	 * @return void
	 */
	function acf_update_values( $values, $post_id ) {
		\NFields\Plugin::writer()->updateValues( $values, $post_id );
	}
}

if ( ! function_exists( 'acf_delete_value' ) ) {
	/**
	 * Delete a value for a field array.
	 *
	 * @param mixed $post_id ACF post ID.
	 * @param mixed $field Field array.
	 * @return bool
	 */
	function acf_delete_value( $post_id, $field ) {
		return \NFields\Plugin::writer()->deleteValue( $post_id, (array) $field );
	}
}

if ( ! function_exists( 'acf_update_value' ) ) {
	/**
	 * Update a value for a field array.
	 *
	 * @param mixed $value   Value.
	 * @param mixed $post_id ACF post ID.
	 * @param mixed $field   Field array.
	 * @return bool
	 */
	function acf_update_value( $value, $post_id, $field ) {
		return \NFields\Plugin::writer()->updateValue( $value, $post_id, (array) $field );
	}
}

if ( ! function_exists( 'acf_get_setting' ) ) {
	/**
	 * Value of an ACF setting.
	 *
	 * @param mixed $name Argument.
	 * @param mixed $value Argument.
	 * @return mixed
	 */
	function acf_get_setting( $name = '', $value = null ) {
		return \NFields\Plugin::settings()->get( (string) $name, $value );
	}
}

if ( ! function_exists( 'acf_update_setting' ) ) {
	/**
	 * Change an ACF setting.
	 *
	 * @param mixed $name Argument.
	 * @param mixed $value Argument.
	 * @return bool
	 */
	function acf_update_setting( $name, $value ) {
		return \NFields\Plugin::settings()->update( (string) $name, $value );
	}
}

if ( ! function_exists( 'acf_is_pro' ) ) {
	/**
	 * Whether ACF PRO is active (never, in standalone mode).
	 *
	 * @return bool
	 */
	function acf_is_pro() {
		return false;
	}
}

if ( ! function_exists( 'acf_register_field_type' ) ) {
	/**
	 * Register a field type from a class name or instance.
	 *
	 * @param mixed $type Argument.
	 * @return void
	 */
	function acf_register_field_type( $type ) {
		\NFields\Plugin::fieldTypes()->add( $type );
	}
}

if ( ! function_exists( 'acf_get_field_type' ) ) {
	/**
	 * A registered field type instance, or null.
	 *
	 * @param mixed $name Argument.
	 * @return object|null
	 */
	function acf_get_field_type( $name ) {
		return \NFields\Plugin::fieldTypes()->get( (string) $name );
	}
}

if ( ! function_exists( 'acf_get_metadata' ) ) {
	/**
	 * Raw core meta or option behind an ACF post ID.
	 *
	 * @param mixed $post_id Argument.
	 * @param mixed $name Argument.
	 * @param mixed $hidden Argument.
	 * @return mixed
	 */
	function acf_get_metadata( $post_id = 0, $name = '', $hidden = false ) {
		return \NFields\Plugin::metadata()->get( $post_id, (string) $name, (bool) $hidden );
	}
}

if ( ! function_exists( 'acf_update_metadata' ) ) {
	/**
	 * Write raw core meta or an option behind an ACF post ID.
	 *
	 * @param mixed $post_id Argument.
	 * @param mixed $name Argument.
	 * @param mixed $value Argument.
	 * @param mixed $hidden Argument.
	 * @return int|bool
	 */
	function acf_update_metadata( $post_id = 0, $name = '', $value = '', $hidden = false ) {
		return \NFields\Plugin::metadata()->update( $post_id, (string) $name, $value, (bool) $hidden );
	}
}

if ( ! function_exists( 'acf_delete_metadata' ) ) {
	/**
	 * Delete raw core meta or an option behind an ACF post ID.
	 *
	 * @param mixed $post_id Argument.
	 * @param mixed $name Argument.
	 * @param mixed $hidden Argument.
	 * @return bool
	 */
	function acf_delete_metadata( $post_id = 0, $name = '', $hidden = false ) {
		return \NFields\Plugin::metadata()->delete( $post_id, (string) $name, (bool) $hidden );
	}
}

if ( ! function_exists( 'acf_get_value' ) ) {
	/**
	 * Value of a field for an ACF post ID, through acf/load_value.
	 *
	 * @param mixed $post_id Argument.
	 * @param mixed $field Argument.
	 * @return mixed
	 */
	function acf_get_value( $post_id, $field ) {
		return \NFields\Plugin::reader()->value( $post_id, (array) $field );
	}
}

if ( ! function_exists( 'acf_get_attachment' ) ) {
	/**
	 * Attachment array as ACF image and file fields return it.
	 *
	 * @param mixed $attachment Argument.
	 * @return array<string,mixed>|false
	 */
	function acf_get_attachment( $attachment ) {
		$id = is_object( $attachment ) ? (int) ( $attachment->ID ?? 0 ) : (int) $attachment;
		return \NFields\Acf\ComplexFormatters::attachment( $id );
	}
}

if ( ! function_exists( 'acf_get_image_sizes' ) ) {
	/**
	 * Image size names and labels.
	 *
	 * @return array<string,string>
	 */
	function acf_get_image_sizes() {
		return \NFields\Acf\ImageSizes::labels();
	}
}

if ( ! function_exists( 'has_sub_fields' ) ) {
	/**
	 * Alias of have_rows().
	 *
	 * @param mixed $selector Argument.
	 * @param mixed $post_id Argument.
	 * @return bool
	 */
	function has_sub_fields( $selector, $post_id = false ) {
		return \NFields\Plugin::loop()->haveRows( $selector, $post_id );
	}
}

if ( ! function_exists( 'the_row_index' ) ) {
	/**
	 * Print the 1-based index of the current row.
	 *
	 * @return void
	 */
	function the_row_index() {
		echo (int) \NFields\Plugin::loop()->rowIndex();
	}
}

if ( ! function_exists( 'update_sub_row' ) ) {
	/**
	 * Replace a row of a nested Series. Always false: only top-level Series rows are stored; use update_row().
	 *
	 * @param mixed $selector Argument.
	 * @param mixed $i Argument.
	 * @param mixed $row Argument.
	 * @param mixed $post_id Argument.
	 * @return bool
	 */
	function update_sub_row( $selector, $i = 1, $row = false, $post_id = false ) {
		return \NFields\Plugin::writer()->updateSubRow( $selector, $i, $row, $post_id );
	}
}

if ( ! function_exists( 'acf_shortcode' ) ) {
	/**
	 * Output of the [acf] shortcode.
	 *
	 * @param mixed $atts Argument.
	 * @return string
	 */
	function acf_shortcode( $atts ) {
		return ( new \NFields\Acf\Shortcode( \NFields\Plugin::reader(), \NFields\Plugin::settings() ) )->render( $atts );
	}
}

if ( ! function_exists( 'acf' ) ) {
	/**
	 * The ACF singleton (the shim class in src/functions/acf-class.php).
	 *
	 * @return ACF
	 */
	function acf() {
		static $instance = null;
		if ( null === $instance ) {
			$instance = new ACF();
		}
		return $instance;
	}
}

if ( ! function_exists( 'delete_sub_field' ) ) {
	/**
	 * Empty a sub-field of the current loop row, or of an explicit row.
	 *
	 * @param mixed $selector Sub-field name or key, or array( series, row, sub-field ).
	 * @param mixed $post_id  ACF post ID.
	 * @return bool
	 */
	function delete_sub_field( $selector, $post_id = false ) {
		return \NFields\Plugin::writer()->deleteSubField( $selector, $post_id );
	}
}

if ( ! function_exists( 'acf_add_options_page' ) ) {
	/**
	 * Add an options page in code.
	 *
	 * @param array<string,mixed>|string $page Page arguments, or a page title.
	 * @return array<string,mixed>|false The page with ACF's keys, or false when it is not valid or its slug is already used.
	 */
	function acf_add_options_page( $page = '' ) {
		$args   = is_array( $page ) ? $page : array( 'page_title' => (string) $page );
		$result = \NFields\Plugin::optionsPageRegistry()->addCodePage( $args );
		return is_wp_error( $result ) ? false : \NFields\Admin\OptionsPageRegistry::toAcf( $result );
	}
}

if ( ! function_exists( 'acf_add_options_sub_page' ) ) {
	/**
	 * Add an options sub page in code.
	 *
	 * @param array<string,mixed>|string $page Page arguments (`parent_slug` names the parent), or a page title.
	 * @return array<string,mixed>|false The page with ACF's keys, or false when it is not valid or its slug is already used.
	 */
	function acf_add_options_sub_page( $page = '' ) {
		$args   = is_array( $page ) ? $page : array( 'page_title' => (string) $page );
		$result = \NFields\Plugin::optionsPageRegistry()->addCodePage( $args, true );
		return is_wp_error( $result ) ? false : \NFields\Admin\OptionsPageRegistry::toAcf( $result );
	}
}

if ( ! function_exists( 'acf_get_options_page' ) ) {
	/**
	 * One options page by menu slug.
	 *
	 * @param string $slug Menu slug.
	 * @return array<string,mixed>|false The page with ACF's keys, or false.
	 */
	function acf_get_options_page( $slug = '' ) {
		$page = \NFields\Plugin::optionsPageRegistry()->find( (string) $slug );
		if ( null === $page ) {
			return false;
		}
		/**
		 * Filters an options page as it is read (ACF's `acf/get_options_page`).
		 *
		 * @param array<string,mixed> $page Page with ACF's keys.
		 * @param string              $slug Menu slug.
		 */
		return apply_filters( 'acf/get_options_page', \NFields\Admin\OptionsPageRegistry::toAcf( $page ), $slug ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}
}

if ( ! function_exists( 'acf_get_options_pages' ) ) {
	/**
	 * Every options page.
	 *
	 * @return array<string,array<string,mixed>>|false Pages with ACF's keys, keyed by menu slug; false when there are none.
	 */
	function acf_get_options_pages() {
		$pages = array();
		foreach ( array_keys( \NFields\Plugin::optionsPageRegistry()->active() ) as $slug ) {
			$pages[ $slug ] = acf_get_options_page( (string) $slug );
		}
		if ( array() === $pages ) {
			return false;
		}
		/**
		 * Filters the options pages as they are read (ACF's `acf/get_options_pages`).
		 *
		 * @param array<string,array<string,mixed>> $pages Pages with ACF's keys, keyed by menu slug.
		 */
		return apply_filters( 'acf/get_options_pages', $pages ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}
}

if ( ! function_exists( 'acf_update_options_page' ) ) {
	/**
	 * Change an options page for this request; nothing is saved.
	 *
	 * @param string              $slug Menu slug.
	 * @param array<string,mixed> $data Settings to change.
	 * @return array<string,mixed>|false The page with ACF's keys, or false.
	 */
	function acf_update_options_page( $slug = '', $data = array() ) {
		$result = \NFields\Plugin::optionsPageRegistry()->updatePage( (string) $slug, is_array( $data ) ? $data : array() );
		return is_wp_error( $result ) ? false : \NFields\Admin\OptionsPageRegistry::toAcf( $result );
	}
}

if ( ! function_exists( 'acf_options_page' ) ) {
	/**
	 * ACF's options page manager. Themes use it for `acf_options_page()->add_page()` style calls.
	 *
	 * @return \NFields\Admin\OptionsPageApi
	 */
	function acf_options_page() {
		return new \NFields\Admin\OptionsPageApi( \NFields\Plugin::optionsPageRegistry() );
	}
}

if ( ! function_exists( 'acf_set_options_page_title' ) ) {
	/**
	 * Set the default options page's title and menu title.
	 *
	 * @param string $title Title.
	 * @return void
	 */
	function acf_set_options_page_title( $title = 'Options' ) {
		acf_update_options_page(
			'acf-options',
			array(
				'page_title' => $title,
				'menu_title' => $title,
			)
		);
	}
}

if ( ! function_exists( 'acf_set_options_page_menu' ) ) {
	/**
	 * Set the default options page's menu title.
	 *
	 * @param string $title Menu title.
	 * @return void
	 */
	function acf_set_options_page_menu( $title = 'Options' ) {
		acf_update_options_page( 'acf-options', array( 'menu_title' => $title ) );
	}
}

if ( ! function_exists( 'acf_set_options_page_capability' ) ) {
	/**
	 * Set the default options page's capability.
	 *
	 * @param string $capability Capability.
	 * @return void
	 */
	function acf_set_options_page_capability( $capability = 'edit_posts' ) {
		acf_update_options_page( 'acf-options', array( 'capability' => $capability ) );
	}
}

if ( ! function_exists( 'register_options_page' ) ) {
	/**
	 * Add an options sub page (ACF's older name for `acf_add_options_sub_page()`).
	 *
	 * @param array<string,mixed>|string $page Page arguments, or a page title.
	 * @return void
	 */
	function register_options_page( $page = '' ) {
		acf_add_options_sub_page( $page );
	}
}

if ( ! function_exists( 'acf_register_block_type' ) ) {
	/**
	 * Register an ACF block type (a WordPress block `acf/<name>`, rendered on the server).
	 *
	 * @param array<string,mixed> $block Block type.
	 * @return array<string,mixed>|false
	 */
	function acf_register_block_type( $block ) {
		return \NFields\Plugin::blocks()->add( (array) $block );
	}
}

if ( ! function_exists( 'acf_register_block' ) ) {
	/**
	 * Register an ACF block type (ACF's older name for `acf_register_block_type()`).
	 *
	 * @param array<string,mixed> $block Block type.
	 * @return array<string,mixed>|false
	 */
	function acf_register_block( $block ) {
		return acf_register_block_type( $block );
	}
}

if ( ! function_exists( 'acf_get_block_types' ) ) {
	/**
	 * Registered ACF block types by name.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	function acf_get_block_types() {
		return \NFields\Plugin::blocks()->all();
	}
}

if ( ! function_exists( 'acf_get_block_type' ) ) {
	/**
	 * One ACF block type, or null.
	 *
	 * @param string $name Block name.
	 * @return array<string,mixed>|null
	 */
	function acf_get_block_type( $name ) {
		return \NFields\Plugin::blocks()->get( (string) $name );
	}
}

if ( ! function_exists( 'acf_has_block_type' ) ) {
	/**
	 * Whether an ACF block type is registered.
	 *
	 * @param string $name Block name.
	 * @return bool
	 */
	function acf_has_block_type( $name ) {
		return \NFields\Plugin::blocks()->has( (string) $name );
	}
}

if ( ! function_exists( 'acf_unregister_block_type' ) ) {
	/**
	 * Unregister an ACF block type.
	 *
	 * @param string $name Block name.
	 * @return void
	 */
	function acf_unregister_block_type( $name ) {
		\NFields\Plugin::blocks()->remove( (string) $name );
	}
}

if ( ! function_exists( 'acf_setup_meta' ) ) {
	/**
	 * Serve `$meta` (name => value, `_name` => field key) to `get_field()` for `$post_id`.
	 *
	 * @param array<string,mixed> $meta    Data.
	 * @param mixed               $post_id Id, such as a block id.
	 * @param bool                $is_main Also make it the id read when none is given.
	 * @return void
	 */
	function acf_setup_meta( $meta = array(), $post_id = 0, $is_main = false ) {
		\NFields\Plugin::blockData()->setup( (array) $meta, (string) $post_id, (bool) $is_main );
	}
}

if ( ! function_exists( 'acf_reset_meta' ) ) {
	/**
	 * Stop serving the data of `acf_setup_meta()`.
	 *
	 * @param mixed $post_id Id.
	 * @return void
	 */
	function acf_reset_meta( $post_id = 0 ) {
		\NFields\Plugin::blockData()->reset( (string) $post_id );
	}
}

if ( ! function_exists( 'acf_form_head' ) ) {
	/**
	 * Process a front-end form submission; call before any output.
	 *
	 * @return void
	 */
	function acf_form_head() {
		\NFields\Plugin::form()->head();
	}
}

if ( ! function_exists( 'acf_form' ) ) {
	/**
	 * Echo a front-end form for a post, term, user or options page (logged-in users).
	 *
	 * @param array<string,mixed> $args Form arguments.
	 * @return void
	 */
	function acf_form( $args = array() ) {
		\NFields\Plugin::form()->render( (array) $args );
	}
}

if ( ! function_exists( 'acf_add_validation_error' ) ) {
	/**
	 * Add a validation error while `acf/validate_save_post` runs.
	 *
	 * @param string $input   Input name (`acf[field_key]`) or empty for the whole form.
	 * @param string $message Error message.
	 * @return void
	 */
	function acf_add_validation_error( $input = '', $message = '' ) {
		\NFields\Acf\Form::addError( (string) $input, (string) $message );
	}
}

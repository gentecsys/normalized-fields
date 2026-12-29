<?php
/**
 * Composite probes for differential scenarios. Each probe resets its own state first (delete_field), so it gives the same
 * answer on every target even though both targets share one database in the ACF-vs-ACF baseline.
 *
 * Most probes write by ACF key, which also stores the `_name` reference so the value is typed; the by-name probe writes by
 * field name with no stored reference. Any runner using these probes must require this file.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

/**
 * Delete, write, then read a field back; finally delete it and read again.
 *
 * @param string $field   Field name.
 * @param int    $post_id Post ID.
 * @param mixed  $value   Value to write.
 * @return array<string,mixed>
 */
function write_read_delete( string $field, int $post_id, mixed $value ): array {
	delete_field( \NFields\Bench\AcfMeta::key( $field ), $post_id );
	$result                = array();
	$result['updated']     = (bool) update_field( \NFields\Bench\AcfMeta::key( $field ), $value, $post_id );
	$result['formatted']   = get_field( $field, $post_id );
	$result['raw']         = get_field( $field, $post_id, false );
	$result['deleted']     = (bool) delete_field( \NFields\Bench\AcfMeta::key( $field ), $post_id );
	$result['after_empty'] = get_field( $field, $post_id );
	return $result;
}

/**
 * Write by field NAME (no stored field reference on the object), read back, then delete by name.
 *
 * @param string $field   Field name.
 * @param mixed  $post_id Object selector.
 * @param mixed  $value   Value to write.
 * @return array<string,mixed>
 */
function write_by_name_read_delete( string $field, mixed $post_id, mixed $value ): array {
	delete_field( $field, $post_id );
	$result                = array();
	$result['updated']     = (bool) update_field( $field, $value, $post_id );
	$result['formatted']   = get_field( $field, $post_id );
	$result['raw']         = get_field( $field, $post_id, false );
	$result['deleted']     = (bool) delete_field( $field, $post_id );
	$result['after_empty'] = get_field( $field, $post_id );
	return $result;
}

/**
 * Add two rows and update one by field and sub-field name on an object with no stored reference, reading after each step.
 *
 * @param string $field   Series field name (sub-fields rid_label and rid_post).
 * @param mixed  $post_id Object ID or `term_N` / `user_N` string.
 * @param int[]  $targets Post IDs for the rid_post sub-field.
 * @param int[]  $terms   Term IDs for the rid_term sub-field.
 * @return array<string,mixed>
 */
function add_update_row_by_name_read_delete( string $field, mixed $post_id, array $targets, array $terms ): array {
	delete_field( $field, $post_id );
	$result              = array();
	$result['added_1']   = add_row(
		$field,
		array(
			'rid_label' => 'one',
			'rid_post'  => $targets[0],
			'rid_term'  => $terms[0],
		),
		$post_id
	);
	$result['added_2']   = add_row(
		$field,
		array(
			'rid_label' => 'two',
			'rid_post'  => (string) $targets[1],
			'rid_term'  => (string) $terms[1],
		),
		$post_id
	);
	$result['after_add'] = get_field( $field, $post_id );
	$result['updated']   = (bool) update_row(
		$field,
		1,
		array(
			'rid_label' => 'uno',
			'rid_post'  => $targets[2],
			'rid_term'  => $terms[2],
		),
		$post_id
	);
	$result['after_upd'] = get_field( $field, $post_id );
	$result['raw']       = get_field( $field, $post_id, false );
	$result['row_raw']   = array();
	while ( have_rows( $field, $post_id ) ) {
		the_row();
		$result['row_raw'][] = array(
			'post' => get_sub_field( 'rid_post', false ),
			'term' => get_sub_field( 'rid_term', false ),
		);
	}
	$result['deleted']     = (bool) delete_field( $field, $post_id );
	$result['after_empty'] = get_field( $field, $post_id );
	return $result;
}

/**
 * Write a Group (sub-fields rid_gpost and rid_gterm) by key, read formatted, raw and per child, then delete.
 *
 * @param string $field   Group field name.
 * @param mixed  $post_id Object ID or `term_N` / `user_N` string.
 * @param mixed  $post    Value for the rid_gpost child.
 * @param mixed  $term    Value for the rid_gterm child.
 * @return array<string,mixed>
 */
function group_write_read_delete( string $field, mixed $post_id, mixed $post, mixed $term ): array {
	delete_field( \NFields\Bench\AcfMeta::key( $field ), $post_id );
	$result              = array();
	$result['updated']   = (bool) update_field(
		\NFields\Bench\AcfMeta::key( $field ),
		array(
			'rid_gpost' => $post,
			'rid_gterm' => $term,
		),
		$post_id
	);
	$result['formatted'] = get_field( $field, $post_id );
	$result['raw']       = get_field( $field, $post_id, false );
	$result['child_raw'] = array();
	while ( have_rows( $field, $post_id ) ) {
		the_row();
		$result['child_raw'] = array(
			'post' => get_sub_field( 'rid_gpost', false ),
			'term' => get_sub_field( 'rid_gterm', false ),
		);
	}
	$result['deleted']     = (bool) delete_field( \NFields\Bench\AcfMeta::key( $field ), $post_id );
	$result['after_empty'] = get_field( $field, $post_id );
	return $result;
}

/**
 * Save a value the way the edit form does (acf_update_values() with string values keyed by field key), then read it back.
 *
 * @param string $field   Field name.
 * @param mixed  $post_id Object ID or `term_N` / `user_N` string.
 * @param mixed  $value   Form value.
 * @return array<string,mixed>
 */
function save_form_read_delete( string $field, mixed $post_id, mixed $value ): array {
	delete_field( \NFields\Bench\AcfMeta::key( $field ), $post_id );
	acf_update_values( array( \NFields\Bench\AcfMeta::key( $field ) => $value ), $post_id );
	$result              = array();
	$result['formatted'] = get_field( $field, $post_id );
	$result['raw']       = get_field( $field, $post_id, false );
	delete_field( \NFields\Bench\AcfMeta::key( $field ), $post_id );
	return $result;
}

/**
 * Overwrite an existing value: write A, then B, then read.
 *
 * @param string $field   Field name.
 * @param int    $post_id Post ID.
 * @param mixed  $first   First value.
 * @param mixed  $second  Second value.
 * @return array<string,mixed>
 */
function overwrite_read( string $field, int $post_id, mixed $first, mixed $second ): array {
	delete_field( \NFields\Bench\AcfMeta::key( $field ), $post_id );
	update_field( \NFields\Bench\AcfMeta::key( $field ), $first, $post_id );
	$result              = array();
	$result['updated']   = (bool) update_field( \NFields\Bench\AcfMeta::key( $field ), $second, $post_id );
	$result['unchanged'] = (bool) update_field( \NFields\Bench\AcfMeta::key( $field ), $second, $post_id );
	$result['formatted'] = get_field( $field, $post_id );
	$result['raw']       = get_field( $field, $post_id, false );
	return $result;
}

/**
 * Render a Twig template string for a post through Timber, as a theme's template would.
 *
 * @param string $twig    Twig source.
 * @param int    $post_id Post ID, available as `post`.
 * @param bool   $transform Whether Timber's `transform_value` filter is on for the render.
 * @return string Rendered HTML.
 */
function render_timber_template( string $twig, int $post_id, bool $transform = false ): string {
	\Timber\Timber::init();
	\Timber\Timber::init_integrations();
	$filter = static fn(): bool => true;
	if ( $transform ) {
		add_filter( 'timber/meta/transform_value', $filter );
	}
	try {
		$post = \Timber\Timber::get_post( $post_id );
		return (string) \Timber\Timber::compile_string( $twig, array( 'post' => $post ) );
	} finally {
		if ( $transform ) {
			remove_filter( 'timber/meta/transform_value', $filter );
		}
	}
}

/**
 * Render one view of a Timber theme for a post, as the theme's own templates do (Timber context plus the post).
 *
 * @param string $theme_dir Absolute path of the theme directory.
 * @param string $view      View file name inside the theme's `views/` or `templates/` directory.
 * @param int    $post_id   Post to render.
 * @return string Rendered HTML, or an `error:` line when the theme template throws (the same under both sides).
 */
function render_theme_view( string $theme_dir, string $view, int $post_id ): string {
	\Timber\Timber::init();
	\Timber\Timber::init_integrations();
	$filter   = static fn(): bool => true;
	add_filter( 'timber/meta/transform_value', $filter );
	$previous = \Timber\Timber::$locations;
	try {
		$locations = array();
		foreach ( array( '/views/templates', '/views/layouts', '/views/partials', '/views', '/templates', '' ) as $sub ) {
			if ( is_dir( $theme_dir . $sub ) ) {
				$locations[] = $theme_dir . $sub;
			}
		}
		\Timber\Timber::$locations = $locations;

		$post    = \Timber\Timber::get_post( $post_id );
		$context = array_merge(
			\Timber\Timber::context(),
			array(
				'post'  => $post,
				'posts' => array( $post ),
			)
		);
		return (string) \Timber\Timber::compile( $view, $context );
	} catch ( \Throwable $e ) {
		return 'error:' . get_class( $e ) . ':' . $e->getMessage();
	} finally {
		\Timber\Timber::$locations = $previous;
		remove_filter( 'timber/meta/transform_value', $filter );
	}
}

/**
 * Theme directories to render, from NFIELDS_THEME_DIRS (path-separated list).
 *
 * @return string[]
 */
function theme_dirs(): array {
	$raw  = (string) getenv( 'NFIELDS_THEME_DIRS' );
	$dirs = array();
	foreach ( explode( PATH_SEPARATOR, $raw ) as $dir ) {
		$dir = trim( $dir );
		if ( '' !== $dir && ( is_dir( $dir . '/views' ) || is_dir( $dir . '/templates' ) ) ) {
			$dirs[] = $dir;
		}
	}
	return $dirs;
}

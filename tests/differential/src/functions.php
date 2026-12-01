<?php
/**
 * Composite probes for differential scenarios. Each probe resets its own state first (delete_field), so it gives the same
 * answer on every target even though both targets share one database in the ACF-vs-ACF baseline.
 *
 * Writes address fields by ACF key (Local JSON has no DB field post to find by name), which also stores the `_name`
 * reference so the value is typed. Any runner using these probes must require this file.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NF\Tests\Differential;

/**
 * Delete, write, then read a field back; finally delete it and read again.
 *
 * @param string $field   Field name.
 * @param int    $post_id Post ID.
 * @param mixed  $value   Value to write.
 * @return array<string,mixed>
 */
function write_read_delete( string $field, int $post_id, mixed $value ): array {
	delete_field( \NF\Bench\AcfMeta::key( $field ), $post_id );
	$result                = array();
	$result['updated']     = (bool) update_field( \NF\Bench\AcfMeta::key( $field ), $value, $post_id );
	$result['formatted']   = get_field( $field, $post_id );
	$result['raw']         = get_field( $field, $post_id, false );
	$result['deleted']     = (bool) delete_field( \NF\Bench\AcfMeta::key( $field ), $post_id );
	$result['after_empty'] = get_field( $field, $post_id );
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
	delete_field( \NF\Bench\AcfMeta::key( $field ), $post_id );
	update_field( \NF\Bench\AcfMeta::key( $field ), $first, $post_id );
	$result              = array();
	$result['updated']   = (bool) update_field( \NF\Bench\AcfMeta::key( $field ), $second, $post_id );
	$result['unchanged'] = (bool) update_field( \NF\Bench\AcfMeta::key( $field ), $second, $post_id );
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

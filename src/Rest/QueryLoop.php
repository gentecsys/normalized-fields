<?php
/**
 * The `nf` attribute of the core Query Loop block, on the front end.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

/**
 * Maps `query.nf` of a `core/query` block to the same matching IDs the REST preview uses
 * (`CoreExtension::narrow()`), with the editor's rules: the attribute is saved content, not visitor input.
 */
final class QueryLoop {

	/**
	 * Constructor.
	 *
	 * @param QueryController $query Query grammar and limits.
	 */
	public function __construct( private readonly QueryController $query ) {}

	/**
	 * Hook the mapping.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'query_loop_block_query_vars', array( $this, 'mapQueryVars' ), 10, 2 );
	}

	/**
	 * Restrict the loop's WP_Query to the IDs matching the block's `nf` attribute.
	 *
	 * @param array<string,mixed> $vars  WP_Query arguments built by core.
	 * @param mixed               $block The `core/query` block.
	 * @return array<string,mixed>
	 */
	public function mapQueryVars( array $vars, mixed $block ): array {
		$context = is_object( $block ) && isset( $block->context ) && is_array( $block->context ) ? $block->context : array();
		$spec    = is_array( $context['query'] ?? null ) ? ( $context['query']['nf'] ?? null ) : null;
		if ( ! is_array( $spec ) || array() === $spec ) {
			return $vars;
		}
		$type = $vars['post_type'] ?? 'post';
		if ( ! is_string( $type ) || ! post_type_exists( $type ) ) {
			return $vars;
		}
		$status = $vars['post_status'] ?? '';

		// The spec is the block's saved attribute, not visitor input: match as the editor's preview does, so visitors
		// see the same rows and a page view never counts against the visitor's REST rate limit.
		$ids = $this->query->matchingIds( $spec, $type, is_string( $status ) ? $status : '', true );
		if ( ! is_array( $ids ) ) {
			// Refused or busy: show no rows rather than an unfiltered list.
			do_action( 'nf/query_loop/refused', $ids, $type ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$vars['post__in'] = array( 0 );
			return $vars;
		}
		if ( ! empty( $vars['post__in'] ) ) {
			$ids = array_values( array_intersect( $ids, array_map( 'intval', (array) $vars['post__in'] ) ) );
		}
		$vars['post__in'] = array() === $ids ? array( 0 ) : $ids;
		if ( '' !== trim( is_scalar( $spec['orderby'] ?? null ) ? (string) $spec['orderby'] : '' ) ) {
			// The matched IDs come back in the sort the attribute asked for; keep that order.
			$vars['orderby'] = 'post__in';
			unset( $vars['order'] );
		}
		return $vars;
	}
}

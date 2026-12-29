<?php
/**
 * The `nfields` attribute of the core Query Loop block, on the front end.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Maps `query.nfields` of a `core/query` block to the same matching IDs the REST preview uses
 * (`CoreExtension::narrow()`), with the editor's rules: the attribute is saved content, not visitor input.
 */
final class QueryLoop {

	/**
	 * Object cache group.
	 */
	private const GROUP = 'nfields_rest';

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
		add_filter( 'found_posts', array( $this, 'foundPosts' ), 10, 2 );
		foreach ( array( 'nfields/store/changed', 'nfields/pivot/changed', 'nfields/collections/saved' ) as $hook ) {
			add_action( $hook, array( self::class, 'flush' ) );
		}
	}

	/**
	 * Forget every cached match: called when NF data or definitions change.
	 *
	 * @return void
	 */
	public static function flush(): void {
		wp_cache_set( 'ql_ver', (string) microtime( true ), self::GROUP );
	}

	/**
	 * Report the total of a paged match, so the loop's pagination counts every match and not only the page.
	 *
	 * @param int|mixed $found Rows WP_Query found.
	 * @param mixed     $query The query.
	 * @return int|mixed
	 */
	public function foundPosts( mixed $found, mixed $query ): mixed {
		if ( $query instanceof \WP_Query ) {
			$total = $query->get( 'nfields_found_total' );
			if ( is_int( $total ) ) {
				return $total;
			}
		}
		return $found;
	}

	/**
	 * Cache key for a match, tied to the data version and the posts' last change.
	 *
	 * @param mixed[] $parts Parts that make the match unique.
	 * @return string
	 */
	private static function key( array $parts ): string {
		$ver = wp_cache_get( 'ql_ver', self::GROUP );
		return md5( (string) wp_json_encode( array( $parts, is_string( $ver ) ? $ver : '', wp_cache_get_last_changed( 'posts' ), wp_cache_get_last_changed( 'terms' ), (int) \NFields\Storage\FieldMap::generation() ) ) );
	}

	/**
	 * Restrict the loop's WP_Query to the IDs matching the block's `nfields` attribute.
	 *
	 * @param array<string,mixed> $vars  WP_Query arguments built by core.
	 * @param mixed               $block The `core/query` block.
	 * @return array<string,mixed>
	 */
	public function mapQueryVars( array $vars, mixed $block ): array {
		$context = is_object( $block ) && isset( $block->context ) && is_array( $block->context ) ? $block->context : array();
		$spec    = is_array( $context['query'] ?? null ) ? ( $context['query']['nfields'] ?? null ) : null;
		if ( ! is_array( $spec ) || array() === $spec ) {
			return $vars;
		}
		$type = $vars['post_type'] ?? 'post';
		if ( ! is_string( $type ) || ! post_type_exists( $type ) ) {
			return $vars;
		}
		$status = $vars['post_status'] ?? '';

		// A sort by a core field with no filter needs no ID list: leave it to the loop's own query.
		$core = self::coreSortOnly( $spec );
		if ( null !== $core ) {
			$vars['orderby'] = $core[0];
			$vars['order']   = $core[1];
			return $vars;
		}

		// The spec is the block's saved attribute, not visitor input: match as the editor's preview does, so visitors
		// see the same rows and a page view never counts against the visitor's REST rate limit.
		$status = is_string( $status ) ? $status : '';
		$key    = self::key( array( 'ids', $spec, $type, $status ) );
		$ids    = wp_cache_get( $key, self::GROUP );
		if ( 'over' === $ids ) {
			return $this->pagedVars( $vars, $spec, $type, $status );
		}
		if ( ! is_array( $ids ) ) {
			$ids = $this->query->matchingIds( $spec, $type, $status, true );
			if ( is_array( $ids ) ) {
				wp_cache_set( $key, $ids, self::GROUP, 300 );
			} elseif ( $ids instanceof \WP_Error && 'nfields_rest_limit_exceeded' === $ids->get_error_code() && 'matches' === ( $ids->get_error_data()['limit'] ?? '' ) ) {
				wp_cache_set( $key, 'over', self::GROUP, 300 );
			}
		}
		if ( $ids instanceof \WP_Error && 'nfields_rest_limit_exceeded' === $ids->get_error_code() && 'matches' === ( $ids->get_error_data()['limit'] ?? '' ) ) {
			return $this->pagedVars( $vars, $spec, $type, $status );
		}
		if ( ! is_array( $ids ) ) {
			// Refused or busy: show no rows rather than an unfiltered list.
			do_action( 'nfields/query_loop/refused', $ids, $type ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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

	/**
	 * A spec with more matches than the ID cap: take the loop's page of matches from the query itself and report the
	 * total, so the loop shows its posts and pages through all of them.
	 *
	 * @param array<string,mixed> $vars   WP_Query arguments built by core.
	 * @param array<string,mixed> $spec   The `nfields` attribute.
	 * @param string              $type   Post type.
	 * @param string              $status Post status.
	 * @return array<string,mixed>
	 */
	private function pagedVars( array $vars, array $spec, string $type, string $status ): array {
		$spec     = self::withCoreSort( $spec, $vars['orderby'] ?? '', $vars['order'] ?? '' );
		$per_page = isset( $vars['posts_per_page'] ) ? (int) $vars['posts_per_page'] : (int) get_option( 'posts_per_page', 10 );
		$per_page = $per_page > 0 ? $per_page : (int) get_option( 'posts_per_page', 10 );
		$offset   = isset( $vars['offset'] ) ? (int) $vars['offset'] : max( 0, ( (int) ( $vars['paged'] ?? 1 ) - 1 ) * $per_page );
		$key      = self::key( array( 'page', $spec, $type, $status, $offset, $per_page ) );
		$page     = wp_cache_get( $key, self::GROUP );
		if ( ! is_array( $page ) ) {
			$page = $this->query->matchingPage( $spec, $type, $status, $offset, $per_page, true );
			if ( ! is_array( $page ) ) {
				do_action( 'nfields/query_loop/refused', $page, $type ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				$vars['post__in'] = array( 0 );
				return $vars;
			}
			wp_cache_set( $key, $page, self::GROUP, 300 );
		}
		$vars['post__in']            = array() === $page['ids'] ? array( 0 ) : $page['ids'];
		$vars['orderby']             = 'post__in';
		$vars['nfields_found_total'] = (int) $page['total'];
		$vars['no_found_rows']       = false;
		unset( $vars['offset'], $vars['order'], $vars['paged'] );
		return $vars;
	}

	/**
	 * A spec without a sort of its own takes the loop's sort when the NF query can sort by it, so a paged match keeps
	 * the order the block asks for.
	 *
	 * @param array<string,mixed> $spec    The `nfields` attribute.
	 * @param mixed               $orderby The loop's `orderby`.
	 * @param mixed               $order   The loop's `order`.
	 * @return array<string,mixed>
	 */
	public static function withCoreSort( array $spec, mixed $orderby, mixed $order ): array {
		if ( '' !== trim( is_scalar( $spec['orderby'] ?? null ) ? (string) $spec['orderby'] : '' ) || ! is_string( $orderby ) ) {
			return $spec;
		}
		$map = array(
			'date'       => 'date',
			'modified'   => 'modified',
			'title'      => 'title',
			'menu_order' => 'menu_order',
			'id'         => 'id',
		);
		$by  = strtolower( trim( $orderby ) );
		if ( ! isset( $map[ $by ] ) ) {
			return $spec;
		}
		$spec['orderby'] = $map[ $by ];
		$spec['order']   = is_string( $order ) && 'asc' === strtolower( $order ) ? 'asc' : 'desc';
		return $spec;
	}

	/**
	 * The core sort of a spec that has a sort by a core field and no filter, as `array( orderby, ORDER )`.
	 *
	 * @param array<string,mixed> $spec The `nfields` attribute.
	 * @return array{0:string,1:string}|null
	 */
	public static function coreSortOnly( array $spec ): ?array {
		$by = is_scalar( $spec['orderby'] ?? null ) ? trim( (string) $spec['orderby'] ) : '';
		if ( '' === $by || array() !== array_intersect_key( $spec, array_flip( array( 'where', 'any', 'all', 'related', 'tax', 'row', 'search' ) ) ) ) {
			return null;
		}
		$map = array(
			'date'       => 'date',
			'modified'   => 'modified',
			'title'      => 'title',
			'menu_order' => 'menu_order',
		);
		if ( ! isset( $map[ $by ] ) ) {
			return null;
		}
		$dir = is_scalar( $spec['order'] ?? null ) ? strtolower( (string) $spec['order'] ) : '';
		return array( $map[ $by ], 'desc' === $dir ? 'DESC' : 'ASC' );
	}
}

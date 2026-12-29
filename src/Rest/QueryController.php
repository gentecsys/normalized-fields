<?php
/**
 * `GET /nfields/v1/query/{post_type}` (contracts/rest.md).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Acf\LocalRegistry;
use NFields\Install\Upgrader;
use NFields\Query\Builder;
use NFields\Query\Compiler;

/**
 * Parses the public query grammar into an `nfields_query()` builder and returns items with the exposed projection.
 * `/facets` arrives in a later slice and is refused with a clear error until then.
 */
final class QueryController {

	/**
	 * Core sort keys and the builder column each maps to.
	 */
	private const CORE_SORT = array(
		'date'       => 'date',
		'modified'   => 'modified',
		'menu_order' => 'menu_order',
		'title'      => 'title',
		'id'         => 'ID',
	);

	/**
	 * Operators of `where[field][op]` and the builder operator each maps to.
	 */
	private const OPS = array(
		'eq'      => '=',
		'ne'      => '!=',
		'lt'      => '<',
		'lte'     => '<=',
		'gt'      => '>',
		'gte'     => '>=',
		'between' => 'between',
		'in'      => 'in',
		'nin'     => 'not_in',
	);

	/**
	 * Cap for an anonymous or `capped` total.
	 */
	public const COUNT_CAP = 1001;

	/**
	 * Runs a builder: (builder) => matching ids in order.
	 *
	 * @var \Closure
	 */
	private \Closure $ids;

	/**
	 * Counts a builder: (builder) => total matches.
	 *
	 * @var \Closure
	 */
	private \Closure $count;

	/**
	 * Reads a raw field value: (field name, post id) => value.
	 *
	 * @var \Closure
	 */
	private \Closure $read;

	/**
	 * Cursor values of one id: (builder, id) => array of sort values or null.
	 *
	 * @var \Closure
	 */
	private \Closure $cursor;

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry    $registry Collection registry.
	 * @param Exposure         $exposure Exposure rules.
	 * @param Headers          $headers  Cache headers.
	 * @param \Closure|null    $ids      Id runner override (tests).
	 * @param \Closure|null    $count    Count runner override (tests).
	 * @param \Closure|null    $read     Value reader override (tests).
	 * @param \Closure|null    $cursor   Cursor values override (tests).
	 * @param \Closure|null    $facets   Facet runner override (tests).
	 * @param LoadControl|null $load     Anonymous load control; null disables it.
	 */
	public function __construct(
		private readonly LocalRegistry $registry,
		private readonly Exposure $exposure,
		private readonly Headers $headers,
		?\Closure $ids = null,
		?\Closure $count = null,
		?\Closure $read = null,
		?\Closure $cursor = null,
		?\Closure $facets = null,
		private readonly ?LoadControl $load = null
	) {
		$this->facets = $facets ?? static fn( Builder $b, array $names ): array => $b->facets( $names );
		$this->ids    = $ids ?? static fn( Builder $b ): array => $b->ids();
		$this->count  = $count ?? static fn( Builder $b ): int => $b->count();
		$this->read   = $read ?? static fn( string $name, int $id ): mixed => get_field( $name, $id, false );
		$this->cursor = $cursor ?? static function ( Builder $b, int $id ): ?array {
			$raw    = $b->cursor( $id );
			$values = null === $raw ? null : json_decode( rawurldecode( $raw ), true );
			return is_array( $values ) ? $values : null;
		};
	}

	/**
	 * Facet runner.
	 *
	 * @var \Closure
	 */
	private \Closure $facets;

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			ObjectFieldsController::NAMESPACE,
			'/query/(?P<post_type>[a-z0-9_\-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'query' ),
				'permission_callback' => array( $this, 'canQuery' ),
				'allow_batch'         => array( 'v1' => true ),
			)
		);
		register_rest_route(
			ObjectFieldsController::NAMESPACE,
			'/facets/(?P<post_type>[a-z0-9_\-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'facets' ),
				'permission_callback' => array( $this, 'canQuery' ),
				'allow_batch'         => array( 'v1' => true ),
			)
		);
	}

	/**
	 * GET /facets handler: the same filters as /query, counts per value for the requested fields.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function facets( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_type = (string) $request['post_type'];
		$anon      = LimitScope::limited();
		$fields    = $this->fieldsFor( $post_type );

		$param = $request->get_param( 'facets' );
		$names = is_string( $param ) ? array_values( array_filter( array_map( 'trim', explode( ',', $param ) ), static fn( string $n ): bool => '' !== $n ) ) : array();
		if ( array() === $names ) {
			return $this->invalid( 'facets must name at least one field.' );
		}
		$max = max( 1, (int) apply_filters( 'nfields/rest/max_facets', 5 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( count( $names ) > $max ) {
			return $this->limit( 'facets', $max );
		}
		$names = array_values( array_unique( $names ) );
		foreach ( $names as $name ) {
			if ( ! $this->usable( $name, $fields, $anon ) ) {
				return $this->notExposed();
			}
		}
		$count_mode = (string) ( $request->get_param( 'count' ) ?? '' );
		if ( '' !== $count_mode && ! in_array( $count_mode, Builder::COUNT_MODES, true ) ) {
			return $this->invalid( 'count must be exact, capped or none.' );
		}
		if ( '' === $count_mode ) {
			$count_mode = $anon ? 'capped' : 'exact';
		}
		if ( $anon && 'exact' === $count_mode ) {
			$count_mode = 'capped';
		}

		$builder = $this->build( $request, $post_type, $fields, $anon );
		if ( $builder instanceof \WP_Error ) {
			return $builder;
		}
		$load   = $anon ? $this->load : null;
		$warm   = $this->warm( $builder, $load, $count_mode );
		$rollup = null !== $load && $this->rollupFacets( $builder );
		$cost   = ( $rollup ? 0 : 2 ) + ( 'none' === $count_mode || null !== $warm ? 0 : 1 );
		if ( null !== $load && $cost > 0 ) {
			$limited = $load->admit( $cost );
			if ( null !== $limited ) {
				return $limited;
			}
		}
		$degraded = false;
		try {
			if ( null !== $load && ! $rollup ) {
				list( $free, $groups ) = $load->run( ColdSlots::COUNT, fn(): array => ( $this->facets )( $builder, $names ) );
				if ( ! $free ) {
					return LoadControl::busy();
				}
			} else {
				$groups = ( $this->facets )( $builder, $names );
			}
			$total  = null;
			$capped = false;
			if ( 'none' !== $count_mode ) {
				$total = $this->counted( $builder, $load, $degraded, $warm );
				if ( null !== $total && 'capped' === $count_mode && $total >= self::COUNT_CAP ) {
					$total  = self::COUNT_CAP;
					$capped = true;
				}
			}
		} catch ( \NFields\Query\QueryTimeoutException ) {
			return LoadControl::busy();
		} catch ( \NFields\Query\UnsupportedQueryException | \InvalidArgumentException | \LogicException ) {
			return $this->invalid( 'The facets could not be computed for these fields.' );
		}

		$out = array();
		foreach ( $names as $name ) {
			$labels = $this->choiceLabels( $fields[ $name ] );
			$rows   = array();
			foreach ( $groups[ $name ] ?? array() as $row ) {
				$value  = (string) $row['value'];
				$rows[] = array(
					'value' => $value,
					'label' => $labels[ $value ] ?? $value,
					'count' => (int) $row['count'],
				);
			}
			$out[ $name ] = $rows;
		}
		$response = $this->headers->respond(
			array(
				'facets'       => $out,
				'total'        => $total,
				'total_capped' => $capped,
			),
			array( 'nfields-query', 'nfields-query-' . $post_type )
		);
		if ( $degraded ) {
			$response->header( 'X-NFields-Degraded', 'count' );
			if ( ! is_user_logged_in() ) {
				$response->header( 'Cache-Control', 'public, max-age=15' );
			}
		}
		if ( $capped ) {
			$response->header( 'X-NFields-Total-Capped', '1' );
		}
		return $response;
	}

	/**
	 * Total through a count slot; null with `$degraded` set when anonymous load control has no free slot or the count timed out.
	 * A count the rollup, cache or table tier already answered (`$warm`) takes no slot.
	 *
	 * @param Builder          $builder  Query.
	 * @param LoadControl|null $load     Load control, null for exempt requests.
	 * @param bool             $degraded Set when the count was skipped.
	 * @param int|null         $warm     Total answered without a live statement, if any.
	 * @return int|null
	 */
	private function counted( Builder $builder, ?LoadControl $load, bool &$degraded, ?int $warm = null ): ?int {
		if ( null !== $warm ) {
			return $warm;
		}
		if ( null === $load ) {
			return ( $this->count )( $builder );
		}
		try {
			list( $free, $total ) = $load->run( ColdSlots::COUNT, fn(): int => ( $this->count )( $builder ) );
		} catch ( \NFields\Query\QueryTimeoutException ) {
			$degraded = true;
			return null;
		}
		if ( ! $free ) {
			$degraded = true;
			return null;
		}
		return (int) $total;
	}

	/**
	 * Count the rollup, object cache or table tier answers without a live statement (exempt from slots and budget).
	 *
	 * @param Builder          $builder    Query.
	 * @param LoadControl|null $load       Load control, null for exempt requests.
	 * @param string           $count_mode Count mode.
	 * @return int|null
	 */
	private function warm( Builder $builder, ?LoadControl $load, string $count_mode ): ?int {
		if ( null === $load || 'none' === $count_mode ) {
			return null;
		}
		try {
			return $builder->warmCount();
		} catch ( \LogicException | \InvalidArgumentException | \NFields\Query\UnsupportedQueryException ) {
			return null;
		}
	}

	/**
	 * Whether the facets are answered from the rollup (exempt from slots and budget).
	 *
	 * @param Builder $builder Query.
	 * @return bool
	 */
	private function rollupFacets( Builder $builder ): bool {
		try {
			return $builder->facetsFromRollup();
		} catch ( \LogicException | \InvalidArgumentException | \NFields\Query\UnsupportedQueryException ) {
			return false;
		}
	}

	/**
	 * Choice labels of a field by value.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return array<string,string>
	 */
	private function choiceLabels( array $field ): array {
		$out = array();
		foreach ( is_array( $field['choices'] ?? null ) ? $field['choices'] : array() as $value => $label ) {
			if ( is_scalar( $label ) ) {
				$out[ (string) $value ] = wp_strip_all_tags( (string) $label );
			}
		}
		return $out;
	}

	/**
	 * Anyone may query a public post type; non-public ones need the read capability.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function canQuery( \WP_REST_Request $request ): bool|\WP_Error {
		$type = get_post_type_object( (string) $request['post_type'] );
		if ( ! $type instanceof \WP_Post_Type ) {
			return new \WP_Error( 'nfields_rest_collection_not_found', __( 'Unknown post type.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		if ( $type->public || current_user_can( $type->cap->edit_posts ) ) {
			return true;
		}
		return new \WP_Error( 'nfields_rest_post_type_not_public', __( 'This post type is not public.', 'normalized-fields' ), array( 'status' => 403 ) );
	}

	/**
	 * GET handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function query( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_type = (string) $request['post_type'];
		$anon      = LimitScope::limited();
		$fields    = $this->fieldsFor( $post_type );

		$embed = $this->embeds( $request->get_param( 'embed' ), $fields );
		if ( $embed instanceof \WP_Error ) {
			return $embed;
		}
		$after = $request->get_param( 'after' );
		if ( null !== $after && ( ! is_string( $after ) || '' === $after || null !== $request->get_param( 'page' ) ) ) {
			return $this->cursorInvalid();
		}

		$per_page = $this->intParam( $request, 'per_page', 10 );
		$page     = $this->intParam( $request, 'page', 1 );
		if ( $per_page < 1 || $page < 1 ) {
			return $this->invalid( 'per_page and page must be positive integers.' );
		}
		$max_per_page = max( 1, (int) apply_filters( 'nfields/rest/max_per_page', 100 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( $per_page > $max_per_page ) {
			return $this->limit( 'per_page', $max_per_page );
		}
		if ( $anon && null === $after ) {
			$max_offset = (int) apply_filters( 'nfields/rest/max_offset', 1000 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			if ( ( $page - 1 ) * $per_page > $max_offset ) {
				return new \WP_Error(
					'nfields_rest_use_cursor',
					__( 'This page is beyond the offset limit.', 'normalized-fields' ),
					array(
						'status' => 400,
						'hint'   => 'after',
					)
				);
			}
		}

		$count_mode = (string) ( $request->get_param( 'count' ) ?? '' );
		if ( '' === $count_mode ) {
			$count_mode = $anon ? (string) apply_filters( 'nfields/rest/default_count', 'capped' ) : 'exact'; // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		if ( ! in_array( $count_mode, Builder::COUNT_MODES, true ) ) {
			return $this->invalid( 'count must be exact, capped or none.' );
		}
		if ( $anon && 'exact' === $count_mode ) {
			$count_mode = 'capped';
		}

		$builder = $this->build( $request, $post_type, $fields, $anon );
		if ( $builder instanceof \WP_Error ) {
			return $builder;
		}
		$projection = $this->projection( (string) $request->get_param( 'fields' ), $fields );
		if ( $projection instanceof \WP_Error ) {
			return $projection;
		}

		$builder->paginate( $per_page, $page, $count_mode );
		if ( null !== $after ) {
			$values = $this->openCursor( $after, $this->queryHash( $request ) );
			if ( null === $values ) {
				return $this->cursorInvalid();
			}
			try {
				$builder->after( rawurlencode( (string) wp_json_encode( $values ) ) );
			} catch ( \InvalidArgumentException ) {
				return $this->cursorInvalid();
			}
		}
		$builder->limit( $per_page + 1 );
		$load = $anon ? $this->load : null;
		$warm = $this->warm( $builder, $load, $count_mode );
		if ( null !== $load ) {
			$limited = $load->admit( 'none' === $count_mode || null !== $warm ? 1 : 2 );
			if ( null !== $limited ) {
				return $limited;
			}
		}
		$degraded = false;
		try {
			if ( null !== $load ) {
				list( $free, $ids ) = $load->run( ColdSlots::LIST, fn(): array => ( $this->ids )( $builder ) );
				if ( ! $free ) {
					return LoadControl::busy();
				}
			} else {
				$ids = ( $this->ids )( $builder );
			}
			$more = count( $ids ) > $per_page;
			$ids  = array_slice( $ids, 0, $per_page );
			$next = null;
			if ( $more && array() !== $ids ) {
				$last = ( $this->cursor )( $builder, (int) end( $ids ) );
				$next = null === $last ? null : $this->sealCursor( $last, $this->queryHash( $request ) );
			}
			$total  = null;
			$capped = false;
			if ( 'none' !== $count_mode ) {
				$total = $this->counted( $builder, $load, $degraded, $warm );
				if ( null !== $total && 'capped' === $count_mode && $total >= self::COUNT_CAP ) {
					$total  = self::COUNT_CAP;
					$capped = true;
				}
			}
		} catch ( \NFields\Query\QueryTimeoutException ) {
			return LoadControl::busy();
		} catch ( \NFields\Query\UnsupportedQueryException ) {
			return null !== $after ? $this->cursorInvalid() : $this->invalid( 'The query could not be run.' );
		} catch ( \InvalidArgumentException | \LogicException ) {
			return $this->invalid( 'The query could not be run.' );
		}

		$items = array();
		_prime_post_caches( array_map( 'intval', $ids ), false, false );
		$related = array();
		foreach ( $embed as $name ) {
			foreach ( $ids as $id ) {
				$related[ $name ][ (int) $id ] = ( $this->read )( $name, (int) $id );
			}
		}
		$prime = array();
		foreach ( $related as $byId ) {
			foreach ( $byId as $value ) {
				$prime = array_merge( $prime, $this->relatedIds( $value ) );
			}
		}
		if ( array() !== $prime ) {
			_prime_post_caches( array_values( array_unique( $prime ) ), false, false );
		}
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( '' !== $post->post_password && ! current_user_can( 'edit_post', $post->ID ) ) {
				$items[] = array(
					'id'        => (int) $post->ID,
					'protected' => true,
				);
				continue;
			}
			$item = array(
				'id'    => (int) $post->ID,
				'title' => get_the_title( $post ),
				'link'  => get_permalink( $post ),
			);
			foreach ( $projection as $name ) {
				$item[ $name ] = $this->exposure->project( $fields[ $name ], ( $this->read )( $name, (int) $post->ID ), array() );
			}
			if ( array() !== $embed ) {
				$embedded = array();
				foreach ( $embed as $name ) {
					$embedded[ $name ] = $this->embedded( $related[ $name ][ (int) $post->ID ] ?? null );
				}
				$item['_embedded'] = $embedded;
			}
			$items[] = $item;
		}

		$response = $this->headers->respond(
			array(
				'items'        => $items,
				'total'        => $total,
				'total_capped' => $capped,
				'next'         => $next,
			),
			array( 'nfields-query', 'nfields-query-' . $post_type )
		);
		if ( $degraded ) {
			$response->header( 'X-NFields-Degraded', 'count' );
			if ( ! is_user_logged_in() ) {
				$response->header( 'Cache-Control', 'public, max-age=15' );
			}
		}
		if ( null !== $total ) {
			$response->header( 'X-WP-Total', (string) $total );
			$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $per_page ) );
		}
		if ( $capped ) {
			$response->header( 'X-NFields-Total-Capped', '1' );
		}
		if ( null !== $next ) {
			$params          = array_diff_key(
				$request->get_query_params(),
				array(
					'after' => 1,
					'page'  => 1,
				)
			);
			$params['after'] = $next;
			$url             = add_query_arg( $params, rest_url( '/nfields/v1/query/' . $post_type ) );
			$response->header( 'Link', '<' . esc_url_raw( $url ) . '>; rel="next"' );
		}
		return $response;
	}

	/**
	 * IDs matching the `nfields` parameter of a core `/wp/v2` collection request, under the same limits as `/query`.
	 *
	 * @param array<string,mixed> $spec      The `nfields` parameter: where, any, all, related, tax, row, search.
	 * @param string              $post_type Post type.
	 * @param string              $status    Core `status` parameter (authenticated requests only).
	 * @param bool                $trusted   The spec comes from saved content, not from the visitor (a Query Loop
	 *                                       block on the front end): no anonymous gate and no rate limit, as for an editor.
	 * @return int[]|\WP_Error|\WP_REST_Response IDs, or the refusal.
	 */
	public function matchingIds( array $spec, string $post_type, string $status = '', bool $trusted = false ): array|\WP_Error|\WP_REST_Response {
		$anon   = ! $trusted && LimitScope::limited();
		$fields = $this->fieldsFor( $post_type );
		$params = array_intersect_key( $spec, array_flip( array( 'where', 'any', 'all', 'related', 'tax', 'row', 'search', 'orderby', 'order' ) ) );
		if ( $anon ) {
			$mode = Guard::mode();
			if ( 'off' === $mode ) {
				return new \WP_Error( 'nfields_rest_query_not_allowed', __( 'Anonymous queries are turned off.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			if ( 'profiles' === $mode ) {
				$max   = max( 1, (int) apply_filters( 'nfields/rest/max_values', 20 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				$check = Profile::check( $this->profileFor( $post_type ), $params, $max );
				if ( null !== $check['error'] ) {
					return new \WP_Error( 'nfields_rest_query_not_allowed', $check['error'], array( 'status' => 400 ) );
				}
				$params = $check['params'];
			}
		}
		$inner = new \WP_REST_Request( 'GET' );
		$inner->set_query_params( $params + ( ( ! $anon || is_user_logged_in() ) && '' !== $status ? array( 'status' => $status ) : array() ) );
		$builder = $this->build( $inner, $post_type, $fields, $anon, $trusted );
		if ( $builder instanceof \WP_Error ) {
			return $builder;
		}
		$cap = max( 1, (int) apply_filters( 'nfields/rest/core_nfields_max_ids', $anon ? 1000 : 10000, $anon ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$builder->limit( $cap + 1 );
		$load = $anon ? $this->load : null;
		try {
			if ( null !== $load ) {
				$limited = $load->admit( 1 );
				if ( null !== $limited ) {
					return $limited;
				}
				list( $free, $ids ) = $load->run( ColdSlots::LIST, fn(): array => ( $this->ids )( $builder ) );
				if ( ! $free ) {
					return LoadControl::busy();
				}
			} else {
				$ids = ( $this->ids )( $builder );
			}
		} catch ( \NFields\Query\QueryTimeoutException ) {
			return LoadControl::busy();
		} catch ( \InvalidArgumentException | \LogicException ) {
			return $this->invalid( 'The query could not be run.' );
		}
		if ( count( $ids ) > $cap ) {
			return $this->limit( 'matches', $cap );
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * One page of the IDs matching a saved spec, with the total, for a spec that matches more than the ID cap. Trusted
	 * callers only (a saved block attribute), so no anonymous gate, rate limit or cold slot.
	 *
	 * @param array<string,mixed> $spec      The `nfields` attribute.
	 * @param string              $post_type Post type.
	 * @param string              $status    Post status, or empty.
	 * @param int                 $offset    Rows to skip.
	 * @param int                 $per_page  Rows on the page.
	 * @param bool                $trusted   The spec comes from saved content, as in matchingIds().
	 * @return array{ids:int[],total:int}|\WP_Error|\WP_REST_Response
	 */
	public function matchingPage( array $spec, string $post_type, string $status, int $offset, int $per_page, bool $trusted = false ): array|\WP_Error|\WP_REST_Response {
		$fields = $this->fieldsFor( $post_type );
		$params = array_intersect_key( $spec, array_flip( array( 'where', 'any', 'all', 'related', 'tax', 'row', 'search', 'orderby', 'order' ) ) );
		$inner  = new \WP_REST_Request( 'GET' );
		$inner->set_query_params( $params + ( '' !== $status ? array( 'status' => $status ) : array() ) );
		$builder = $this->build( $inner, $post_type, $fields, false, $trusted );
		if ( $builder instanceof \WP_Error ) {
			return $builder;
		}
		try {
			$total = max( 0, (int) ( $this->count )( $builder ) );
			$builder->offset( max( 0, $offset ) )->limit( max( 1, $per_page ) );
			$ids = ( $this->ids )( $builder );
		} catch ( \NFields\Query\QueryTimeoutException ) {
			return LoadControl::busy();
		} catch ( \InvalidArgumentException | \LogicException ) {
			return $this->invalid( 'The query could not be run.' );
		}
		return array(
			'ids'   => array_map( 'intval', $ids ),
			'total' => $total,
		);
	}

	/**
	 * Translate the request into a builder, enforcing exposure and the condition cap.
	 *
	 * @param \WP_REST_Request                  $request   Request.
	 * @param string                            $post_type Post type.
	 * @param array<string,array<string,mixed>> $fields    Exposed fields by name.
	 * @param bool                              $anon      Anonymous request.
	 * @param bool                              $trusted   The query comes from saved content, not from the requester.
	 * @return Builder|\WP_Error
	 */
	public function build( \WP_REST_Request $request, string $post_type, array $fields, bool $anon, bool $trusted = false ): Builder|\WP_Error {
		$builder = new Builder( $post_type, \NFields\Plugin::queryContext() );
		$count   = 0;

		try {
			$builder->status( 'publish' );
			if ( ( ! $anon || is_user_logged_in() ) && null !== $request->get_param( 'status' ) ) {
				$status = $this->statuses( (string) $request->get_param( 'status' ), $post_type );
				if ( $status instanceof \WP_Error ) {
					return $status;
				}
				$builder->status( $status );
			}

			$where = $request->get_param( 'where' );
			foreach ( is_array( $where ) ? $where : array() as $name => $spec ) {
				$name = (string) $name;
				if ( ! $this->usable( $name, $fields, $anon ) ) {
					return $this->notExposed();
				}
				foreach ( is_array( $spec ) ? $spec : array( 'eq' => $spec ) as $op => $value ) {
					++$count;
					if ( is_array( $value ) ) {
						return $this->invalid( 'Filter values must be comma separated strings.' );
					}
					$op = (string) $op;
					if ( 'null' === $op ) {
						if ( ! in_array( (string) $value, array( '0', '1' ), true ) ) {
							return $this->invalid( 'null needs 0 or 1.' );
						}
						$builder->where( Compiler::field( $name ), '1' === (string) $value ? 'null' : 'not_null', null );
					} elseif ( 'like' === $op ) {
						$text = $this->scalar( $value );
						$stem = rtrim( $text, '%' );
						if ( ! str_ends_with( $text, '%' ) || '' === $stem || str_contains( $stem, '%' ) || mb_strlen( $stem ) > 191 ) {
							return $this->invalid( 'like supports a prefix only: "abc%", at most 191 characters.' );
						}
						$builder->where( Compiler::field( $name ), 'prefix', $stem );
					} elseif ( isset( self::OPS[ $op ] ) ) {
						$mapped = self::OPS[ $op ];
						$vals   = in_array( $mapped, array( 'between', 'in', 'not_in' ), true ) ? array_map( 'trim', explode( ',', (string) $value ) ) : $this->scalar( $value );
						$builder->where( Compiler::field( $name ), $mapped, $vals );
					} else {
						return $this->invalid( sprintf( 'Unsupported operator "%s".', $op ) );
					}
				}
			}
			foreach ( array(
				'any' => 'whereAny',
				'all' => 'whereAll',
			) as $param => $method ) {
				$set = $request->get_param( $param );
				foreach ( is_array( $set ) ? $set : array() as $name => $csv ) {
					if ( ! is_scalar( $csv ) ) {
						return $this->invalid( 'List values must be comma separated strings.' );
					}
					if ( ! $this->usable( (string) $name, $fields, $anon ) ) {
						return $this->notExposed();
					}
					++$count;
					$builder->{$method}( (string) $name, array_map( 'trim', explode( ',', (string) $csv ) ) );
				}
			}
			$related = $request->get_param( 'related' );
			foreach ( is_array( $related ) ? $related : array() as $name => $id ) {
				if ( ! is_scalar( $id ) ) {
					return $this->invalid( 'related needs an ID.' );
				}
				if ( ! $this->usable( (string) $name, $fields, $anon ) ) {
					return $this->notExposed();
				}
				++$count;
				$builder->whereRelated( (string) $name, absint( $id ) );
			}
			$tax = $request->get_param( 'tax' );
			foreach ( is_array( $tax ) ? $tax : array() as $taxonomy => $csv ) {
				if ( ! is_scalar( $csv ) ) {
					return $this->invalid( 'tax needs comma separated slugs.' );
				}
				$taxonomy = sanitize_key( (string) $taxonomy );
				$object   = get_taxonomy( $taxonomy );
				$allowed  = $object instanceof \WP_Taxonomy && $object->public && in_array( $post_type, (array) $object->object_type, true ) && (bool) apply_filters( 'nfields/rest/taxonomy_filterable', false, $taxonomy ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				if ( ! $allowed ) {
					return $this->notExposed();
				}
				++$count;
				$builder->tax( $taxonomy, array_map( 'sanitize_title', explode( ',', (string) $csv ) ) );
			}
			$rowParam = $request->get_param( 'row' );
			foreach ( is_array( $rowParam ) ? $rowParam : array() as $series => $subs ) {
				$series = (string) $series;
				if ( ! isset( $fields[ $series ] ) || 'repeater' !== ( $fields[ $series ]['type'] ?? '' ) || ! is_array( $subs ) ) {
					return $this->notExposed();
				}
				$conds = array();
				foreach ( $subs as $sub => $spec ) {
					$sub      = (string) $sub;
					$subField = null;
					foreach ( (array) ( $fields[ $series ]['sub_fields'] ?? array() ) as $candidate ) {
						if ( is_array( $candidate ) && ( $candidate['name'] ?? '' ) === $sub ) {
							$subField = $candidate;
						}
					}
					if ( null === $subField || ! $this->exposure->isExposed( $subField ) || ( $anon && ! $this->exposure->isFilterable( $subField ) ) ) {
						return $this->notExposed();
					}
					foreach ( is_array( $spec ) ? $spec : array( 'eq' => $spec ) as $op => $value ) {
						++$count;
						$op = (string) $op;
						if ( is_array( $value ) || ! isset( self::OPS[ $op ] ) ) {
							return $this->invalid( 'Row conditions take eq, ne, lt, lte, gt, gte, between, in or nin with a comma separated value.' );
						}
						$mapped  = self::OPS[ $op ];
						$conds[] = array( $sub, $mapped, in_array( $mapped, array( 'between', 'in', 'not_in' ), true ) ? array_map( 'trim', explode( ',', (string) $value ) ) : (string) $value );
					}
				}
				if ( array() === $conds ) {
					return $this->invalid( 'A row condition needs a sub field.' );
				}
				$builder->whereRow(
					$series,
					static function ( \NFields\Query\RowBuilder $row ) use ( $conds ): void {
						foreach ( $conds as [ $sub, $mapped, $val ] ) {
							'between' === $mapped ? $row->whereBetween( $sub, $val ) : $row->where( $sub, $mapped, $val );
						}
					}
				);
			}
			$search = (string) ( $request->get_param( 'search' ) ?? '' );
			if ( '' !== $search ) {
				$builder->search( sanitize_text_field( $search ) );
			}

			$max = (int) apply_filters( 'nfields/rest/max_conditions', 8 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			if ( $anon && $count > $max ) {
				return $this->limit( 'conditions', $max );
			}

			if ( ! $trusted ) {
				$hidden = LimitScope::hiddenIds( $post_type, $anon );
				if ( null === $hidden ) {
					return new \WP_Error( 'nfields_rest_busy', __( 'This query is not available right now.', 'normalized-fields' ), array( 'status' => 503 ) );
				}
				if ( array() !== $hidden ) {
					$builder->where( 'ID', 'not_in', $hidden );
				}
			}

			$order = $this->orders( $request, $fields, $anon );
			if ( $order instanceof \WP_Error ) {
				return $order;
			}
			foreach ( $order as [ $column, $dir ] ) {
				$builder->orderBy( $column, $dir );
			}
		} catch ( \InvalidArgumentException | \LogicException $e ) {
			return $this->invalid( $e->getMessage() );
		}
		return $builder;
	}

	/**
	 * Allowed statuses for an authenticated request: non-publish ones need the type's edit capability, private also read_private.
	 *
	 * @param string $param     Comma list.
	 * @param string $post_type Post type.
	 * @return string[]|\WP_Error
	 */
	private function statuses( string $param, string $post_type ): array|\WP_Error {
		$type = get_post_type_object( $post_type );
		$out  = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', strtolower( $param ) ) ) ) as $status ) {
			if ( ! in_array( $status, array( 'publish', 'draft', 'pending', 'private', 'future' ), true ) ) {
				return $this->invalid( 'Unsupported status.' );
			}
			if ( 'publish' !== $status ) {
				$caps = $type instanceof \WP_Post_Type ? $type->cap : null;
				$need = null === $caps ? 'do_not_allow' : ( 'private' === $status ? $caps->read_private_posts : $caps->edit_others_posts );
				if ( ! current_user_can( $need ) ) {
					return new \WP_Error( 'rest_forbidden', __( 'You cannot query this status.', 'normalized-fields' ), array( 'status' => rest_authorization_required_code() ) );
				}
			}
			$out[] = $status;
		}
		return array() === $out ? array( 'publish' ) : $out;
	}

	/**
	 * Parse `orderby` / `order` into builder sort keys; ties break on the ID.
	 *
	 * @param \WP_REST_Request                  $request Request.
	 * @param array<string,array<string,mixed>> $fields  Exposed fields.
	 * @param bool                              $anon    Anonymous request.
	 * @return array<int,array{0:string,1:string}>|\WP_Error
	 */
	private function orders( \WP_REST_Request $request, array $fields, bool $anon ): array|\WP_Error {
		$by = trim( (string) ( $request->get_param( 'orderby' ) ?? '' ) );
		if ( '' === $by ) {
			return array();
		}
		$names = array_map( 'trim', explode( ',', $by ) );
		$dirs  = array_map( 'strtolower', array_map( 'trim', explode( ',', (string) ( $request->get_param( 'order' ) ?? 'asc' ) ) ) );
		$out   = array();
		foreach ( $names as $i => $name ) {
			$dir = $dirs[ $i ] ?? $dirs[0];
			if ( ! in_array( $dir, array( 'asc', 'desc' ), true ) ) {
				return $this->invalid( 'order must be asc or desc.' );
			}
			if ( 'title' === $name && ! Upgrader::isCurrent() ) {
				// The pivot title column exists from schema 9; reads must not touch a column the schema may lack.
				return $this->invalid( 'Sorting by title needs the NF database update.' );
			}
			if ( isset( self::CORE_SORT[ $name ] ) ) {
				$out[] = array( self::CORE_SORT[ $name ], strtoupper( $dir ) );
			} elseif ( $this->usable( $name, $fields, $anon ) ) {
				$out[] = array( $name, strtoupper( $dir ) );
			} else {
				return $this->notExposed();
			}
		}
		return $out;
	}

	/**
	 * `embed=a,b`: exposed post relation fields, one level (no dots).
	 *
	 * @param mixed                             $param  Raw parameter.
	 * @param array<string,array<string,mixed>> $fields Exposed fields.
	 * @return string[]|\WP_Error
	 */
	private function embeds( mixed $param, array $fields ): array|\WP_Error {
		if ( null === $param ) {
			return array();
		}
		if ( ! is_string( $param ) ) {
			return $this->invalid( 'embed needs comma separated field names.' );
		}
		$out = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $param ) ) ) as $name ) {
			if ( str_contains( $name, '.' ) ) {
				return $this->limit( 'embed depth', 1 );
			}
			if ( ! isset( $fields[ $name ] ) ) {
				return $this->notExposed();
			}
			if ( ! in_array( (string) ( $fields[ $name ]['type'] ?? '' ), array( 'post_object', 'relationship', 'page_link' ), true ) ) {
				return $this->invalid( sprintf( 'Field "%s" cannot be embedded.', $name ) );
			}
			$out[ $name ] = $name;
		}
		$max = max( 1, (int) apply_filters( 'nfields/rest/embed_fields', 5 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( count( $out ) > $max ) {
			return $this->limit( 'embed', $max );
		}
		return array_values( $out );
	}

	/**
	 * Post IDs in a raw relation value, capped per field.
	 *
	 * @param mixed $value Raw field value (ID, post, or a list of them).
	 * @return int[]
	 */
	private function relatedIds( mixed $value ): array {
		$max = max( 1, (int) apply_filters( 'nfields/rest/embed_items', 10 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$ids = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $entry ) {
			$id = $entry instanceof \WP_Post ? (int) $entry->ID : ( is_scalar( $entry ) ? absint( $entry ) : 0 );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return array_slice( array_values( array_unique( $ids ) ), 0, $max );
	}

	/**
	 * Related posts of a raw relation value as id, title, link. Unreadable, unpublished and protected posts are skipped.
	 *
	 * @param mixed $value Raw field value (ID, post, or a list of them).
	 * @return array<int,array{id:int,title:string,link:string}>
	 */
	private function embedded( mixed $value ): array {
		$out = array();
		foreach ( $this->relatedIds( $value ) as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$readable = ( 'publish' === $post->post_status && is_post_type_viewable( $post->post_type ) ) || current_user_can( 'read_post', $post->ID );
			if ( ! $readable || ( '' !== $post->post_password && ! current_user_can( 'edit_post', $post->ID ) ) ) {
				continue;
			}
			$out[] = array(
				'id'    => (int) $post->ID,
				'title' => get_the_title( $post ),
				'link'  => (string) get_permalink( $post ),
			);
		}
		return $out;
	}

	/**
	 * `fields=a,b` projection. Only exposed top-level fields; default is none beyond id, title, link.
	 *
	 * @param string                            $param  Raw parameter.
	 * @param array<string,array<string,mixed>> $fields Exposed fields.
	 * @return string[]|\WP_Error
	 */
	private function projection( string $param, array $fields ): array|\WP_Error {
		$out = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $param ) ) ) as $name ) {
			if ( in_array( $name, array( 'id', 'title', 'link' ), true ) ) {
				continue;
			}
			if ( ! isset( $fields[ $name ] ) ) {
				return $this->notExposed();
			}
			$out[] = $name;
		}
		return $out;
	}

	/**
	 * Whether a field may be used in a filter, sort or facet by this requester.
	 *
	 * @param string                            $name   Field name.
	 * @param array<string,array<string,mixed>> $fields Exposed fields.
	 * @param bool                              $anon   Anonymous request.
	 * @return bool
	 */
	private function usable( string $name, array $fields, bool $anon ): bool {
		if ( ! isset( $fields[ $name ] ) ) {
			return false;
		}
		return $anon ? $this->exposure->isFilterable( $fields[ $name ] ) : true;
	}

	/**
	 * Query profile for anonymous requests: the `rest_profiles` of every active collection on the post type, merged.
	 * Lists are joined, `fields` entries are merged by name, flags are or-ed. No profile gives an empty one.
	 *
	 * @param string $post_type Post type.
	 * @return array<string,mixed>
	 */
	public function profileFor( string $post_type ): array {
		$out = array();
		foreach ( $this->registry->groups( array( 'post_type' => $post_type ) ) as $group ) {
			$profile = $group['rest_profiles'] ?? null;
			if ( ( isset( $group['active'] ) && ! $group['active'] ) || ! is_array( $profile ) ) {
				continue;
			}
			foreach ( $profile as $key => $value ) {
				if ( 'fields' === $key && is_array( $value ) ) {
					$out['fields'] = array_merge( $out['fields'] ?? array(), $value );
				} elseif ( is_array( $value ) ) {
					$out[ $key ] = array_values( array_unique( array_merge( $out[ $key ] ?? array(), $value ) ) );
				} elseif ( true === $value ) {
					$out[ $key ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * Fields the editor may offer as Query Loop filters and sorts: exposed and `rest_filterable`, for one post type.
	 *
	 * @param string $post_type Post type.
	 * @return array<int,array{name:string,label:string,type:string,choices:array<string,string>}>
	 */
	public function filterableFields( string $post_type ): array {
		$out = array();
		foreach ( $this->fieldsFor( $post_type ) as $name => $field ) {
			if ( ! $this->exposure->isFilterable( $field ) ) {
				continue;
			}
			$choices = array();
			foreach ( is_array( $field['choices'] ?? null ) ? $field['choices'] : array() as $value => $label ) {
				$choices[ (string) $value ] = (string) $label;
			}
			$out[] = array(
				'name'    => (string) $name,
				'label'   => '' !== (string) ( $field['label'] ?? '' ) ? (string) $field['label'] : (string) $name,
				'type'    => (string) ( $field['type'] ?? '' ),
				'choices' => $choices,
			);
		}
		return $out;
	}

	/**
	 * Exposed (show_in_rest) fields of every active collection located on a post type.
	 *
	 * @param string $post_type Post type.
	 * @return array<string,array<string,mixed>>
	 */
	private function fieldsFor( string $post_type ): array {
		$out = array();
		foreach ( $this->registry->groups( array( 'post_type' => $post_type ) ) as $group ) {
			if ( isset( $group['active'] ) && ! $group['active'] ) {
				continue;
			}
			foreach ( $this->registry->fields( (string) $group['key'] ) as $field ) {
				$name = (string) ( $field['name'] ?? '' );
				if ( '' !== $name && $this->exposure->isExposed( $field ) && ! isset( $out[ $name ] ) ) {
					$out[ $name ] = $field;
				}
			}
		}
		return $out;
	}

	/**
	 * Request parameter as a positive-or-zero int, with a default when absent.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $name    Parameter.
	 * @param int              $fallback Default.
	 * @return int Zero for a non-numeric value.
	 */
	private function intParam( \WP_REST_Request $request, string $name, int $fallback ): int {
		$value = $request->get_param( $name );
		if ( null === $value || '' === $value ) {
			return $fallback;
		}
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * A scalar filter value; arrays collapse to an empty string and fail validation downstream.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function scalar( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The error for an unknown or hidden field; the message never says which.
	 *
	 * @return \WP_Error
	 */
	private function notExposed(): \WP_Error {
		return new \WP_Error( 'nfields_rest_field_not_exposed', __( 'A field in this request is not available.', 'normalized-fields' ), array( 'status' => 400 ) );
	}

	/**
	 * A limit error.
	 *
	 * @param string $limit Limit name.
	 * @param int    $max   Maximum.
	 * @return \WP_Error
	 */
	private function limit( string $limit, int $max ): \WP_Error {
		return new \WP_Error(
			'nfields_rest_limit_exceeded',
			__( 'The request is over a limit.', 'normalized-fields' ),
			array(
				'status' => 400,
				'limit'  => $limit,
				'max'    => $max,
			)
		);
	}

	/**
	 * An invalid-parameter error.
	 *
	 * @param string $message Detail (technical, not translated).
	 * @return \WP_Error
	 */
	private function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'nfields_rest_invalid_param', esc_html( $message ), array( 'status' => 400 ) );
	}

	/**
	 * Hash of the parts of the request that define the result set (not paging, count or projection).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private function queryHash( \WP_REST_Request $request ): string {
		$parts = array();
		foreach ( array( 'where', 'any', 'all', 'related', 'row', 'tax', 'search', 'status', 'orderby', 'order', 'per_page' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$parts[ $key ] = $value;
			}
		}
		$parts['post_type'] = (string) $request['post_type'];
		$this->ksortDeep( $parts );
		return substr( hash( 'sha256', (string) wp_json_encode( $parts ) ), 0, 16 );
	}

	/**
	 * Sort array keys recursively so equal queries hash equally.
	 *
	 * @param array<mixed> $value Array, sorted in place.
	 * @return void
	 */
	private function ksortDeep( array &$value ): void {
		ksort( $value );
		foreach ( $value as &$child ) {
			if ( is_array( $child ) ) {
				$this->ksortDeep( $child );
			}
		}
	}

	/**
	 * Signed opaque cursor: base64url(payload) . '.' . base64url(hmac).
	 *
	 * @param array<int,int|string|null> $values Sort values plus id.
	 * @param string                     $hash   Query hash.
	 * @return string
	 */
	private function sealCursor( array $values, string $hash ): string {
		$body    = array(
			'v' => 1,
			's' => $values,
			'h' => $hash,
		);
		$payload = rtrim( strtr( base64_encode( (string) wp_json_encode( $body ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$mac     = rtrim( strtr( base64_encode( hash_hmac( 'sha256', $payload, wp_salt( 'auth' ), true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return $payload . '.' . $mac;
	}

	/**
	 * Verify a cursor for this query and return its values.
	 *
	 * @param string $cursor Cursor from sealCursor().
	 * @param string $hash   Query hash of the current request.
	 * @return array<int,int|string|null>|null Null when tampered, malformed or issued for another query.
	 */
	private function openCursor( string $cursor, string $hash ): ?array {
		$parts = explode( '.', $cursor );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		$expected = rtrim( strtr( base64_encode( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ), true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		if ( ! hash_equals( $expected, $parts[1] ) ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? 0 ) || ( $data['h'] ?? '' ) !== $hash || ! is_array( $data['s'] ?? null ) || array() === $data['s'] ) {
			return null;
		}
		return array_values( $data['s'] );
	}

	/**
	 * The error for a bad, tampered or mismatched cursor.
	 *
	 * @return \WP_Error
	 */
	private function cursorInvalid(): \WP_Error {
		return new \WP_Error( 'nfields_rest_cursor_invalid', __( 'The cursor is not valid for this request.', 'normalized-fields' ), array( 'status' => 400 ) );
	}
}

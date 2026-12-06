<?php
/**
 * `GET /nf/v1/query/{post_type}` (contracts/rest.md).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

use NF\Acf\LocalRegistry;
use NF\Query\Builder;

/**
 * Parses the public query grammar into an `nf_query()` builder and returns items with the exposed projection.
 * Cursors, `row`, `embed` and `/facets` arrive in later slices and are refused with a clear error until then.
 */
final class QueryController {

	/**
	 * Core sort keys and the builder column each maps to.
	 */
	private const CORE_SORT = array(
		'date'       => 'date',
		'modified'   => 'modified',
		'menu_order' => 'menu_order',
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
	 * Constructor.
	 *
	 * @param LocalRegistry $registry Collection registry.
	 * @param Exposure      $exposure Exposure rules.
	 * @param Headers       $headers  Cache headers.
	 * @param \Closure|null $ids      Id runner override (tests).
	 * @param \Closure|null $count    Count runner override (tests).
	 * @param \Closure|null $read     Value reader override (tests).
	 */
	public function __construct(
		private readonly LocalRegistry $registry,
		private readonly Exposure $exposure,
		private readonly Headers $headers,
		?\Closure $ids = null,
		?\Closure $count = null,
		?\Closure $read = null
	) {
		$this->ids   = $ids ?? static fn( Builder $b ): array => $b->ids();
		$this->count = $count ?? static fn( Builder $b ): int => $b->count();
		$this->read  = $read ?? static fn( string $name, int $id ): mixed => get_field( $name, $id, false );
	}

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
			return new \WP_Error( 'nf_rest_collection_not_found', __( 'Unknown post type.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		if ( $type->public || current_user_can( $type->cap->edit_posts ) ) {
			return true;
		}
		return new \WP_Error( 'nf_rest_post_type_not_public', __( 'This post type is not public.', 'normalized-fields' ), array( 'status' => 403 ) );
	}

	/**
	 * GET handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function query( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post_type = (string) $request['post_type'];
		$anon      = ! is_user_logged_in();
		$fields    = $this->fieldsFor( $post_type );

		foreach ( array( 'row', 'embed' ) as $later ) {
			if ( null !== $request->get_param( $later ) ) {
				return $this->invalid( sprintf( 'The %s parameter is not supported yet.', $later ) );
			}
		}
		if ( null !== $request->get_param( 'after' ) ) {
			return new \WP_Error( 'nf_rest_cursor_invalid', __( 'Cursors are not supported yet.', 'normalized-fields' ), array( 'status' => 400 ) );
		}

		$per_page = $this->intParam( $request, 'per_page', 10 );
		$page     = $this->intParam( $request, 'page', 1 );
		if ( $per_page < 1 || $page < 1 ) {
			return $this->invalid( 'per_page and page must be positive integers.' );
		}
		$max_per_page = max( 1, (int) apply_filters( 'nf/rest/max_per_page', 100 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( $per_page > $max_per_page ) {
			return $this->limit( 'per_page', $max_per_page );
		}
		if ( $anon ) {
			$max_offset = (int) apply_filters( 'nf/rest/max_offset', 1000 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			if ( ( $page - 1 ) * $per_page > $max_offset ) {
				return new \WP_Error(
					'nf_rest_use_cursor',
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
			$count_mode = $anon ? (string) apply_filters( 'nf/rest/default_count', 'capped' ) : 'exact'; // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
		try {
			$ids    = ( $this->ids )( $builder );
			$total  = null;
			$capped = false;
			if ( 'none' !== $count_mode ) {
				$total = ( $this->count )( $builder );
				if ( 'capped' === $count_mode && $total >= self::COUNT_CAP ) {
					$total  = self::COUNT_CAP;
					$capped = true;
				}
			}
		} catch ( \InvalidArgumentException | \LogicException ) {
			return $this->invalid( 'The query could not be run.' );
		}

		$items = array();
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
				$item[ $name ] = ( $this->read )( $name, (int) $post->ID );
			}
			$items[] = $item;
		}

		$response = $this->headers->respond(
			array(
				'items'        => $items,
				'total'        => $total,
				'total_capped' => $capped,
				'next'         => null,
			),
			array( 'nf-query', 'nf-query-' . $post_type )
		);
		if ( null !== $total ) {
			$response->header( 'X-WP-Total', (string) $total );
			$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $per_page ) );
		}
		if ( $capped ) {
			$response->header( 'X-NF-Total-Capped', '1' );
		}
		return $response;
	}

	/**
	 * Translate the request into a builder, enforcing exposure and the condition cap.
	 *
	 * @param \WP_REST_Request                  $request   Request.
	 * @param string                            $post_type Post type.
	 * @param array<string,array<string,mixed>> $fields    Exposed fields by name.
	 * @param bool                              $anon      Anonymous request.
	 * @return Builder|\WP_Error
	 */
	public function build( \WP_REST_Request $request, string $post_type, array $fields, bool $anon ): Builder|\WP_Error {
		$builder = new Builder( $post_type, \NF\Plugin::queryContext() );
		$count   = 0;

		try {
			$builder->status( 'publish' );
			if ( ! $anon && null !== $request->get_param( 'status' ) ) {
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
						$builder->where( $name, '1' === (string) $value ? 'null' : 'not_null', null );
					} elseif ( isset( self::OPS[ $op ] ) ) {
						$mapped = self::OPS[ $op ];
						$vals   = in_array( $mapped, array( 'between', 'in', 'not_in' ), true ) ? array_map( 'trim', explode( ',', (string) $value ) ) : $this->scalar( $value );
						$builder->where( $name, $mapped, $vals );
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
				$allowed  = $object instanceof \WP_Taxonomy && $object->public && in_array( $post_type, (array) $object->object_type, true ) && (bool) apply_filters( 'nf/rest/taxonomy_filterable', false, $taxonomy ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				if ( ! $allowed ) {
					return $this->notExposed();
				}
				++$count;
				$builder->tax( $taxonomy, array_map( 'sanitize_title', explode( ',', (string) $csv ) ) );
			}
			$search = (string) ( $request->get_param( 'search' ) ?? '' );
			if ( '' !== $search ) {
				$builder->search( sanitize_text_field( $search ) );
			}

			$max = (int) apply_filters( 'nf/rest/max_conditions', 8 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			if ( $anon && $count > $max ) {
				return $this->limit( 'conditions', $max );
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
			if ( isset( self::CORE_SORT[ $name ] ) ) {
				$out[] = array( self::CORE_SORT[ $name ], strtoupper( $dir ) );
			} elseif ( 'title' === $name ) {
				return $this->invalid( 'Sorting by title is not supported yet.' );
			} elseif ( $this->usable( $name, $fields, $anon ) ) {
				$out[] = array( $name, strtoupper( $dir ) );
			} else {
				return $this->notExposed();
			}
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
		return new \WP_Error( 'nf_rest_field_not_exposed', __( 'A field in this request is not available.', 'normalized-fields' ), array( 'status' => 400 ) );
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
			'nf_rest_limit_exceeded',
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
		return new \WP_Error( 'nf_rest_invalid_param', esc_html( $message ), array( 'status' => 400 ) );
	}
}

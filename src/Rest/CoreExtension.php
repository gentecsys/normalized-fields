<?php
/**
 * The `nfields` field and `nfields` query parameter on core `/wp/v2` routes.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Reads and writes exposed fields through the object-fields controller, and narrows
 * a core collection with the `/query` grammar. Anonymous requests save nothing.
 */
final class CoreExtension {

	/**
	 * IDs matched by the `nfields` parameter, per request.
	 *
	 * @var \WeakMap<\WP_REST_Request,int[]>
	 */
	private \WeakMap $matched;

	/**
	 * Requests whose `nfields` parameter carries a sort, so the matched order is kept.
	 *
	 * @var \WeakMap<\WP_REST_Request,bool>
	 */
	private \WeakMap $sorted;

	/**
	 * Requests with a core-only sort in `nfields`.
	 *
	 * @var \WeakMap<\WP_REST_Request,array{0:string,1:string}>
	 */
	private \WeakMap $coreSort;

	/**
	 * Requests whose matches are over the ID cap: one page of IDs and the total.
	 *
	 * @var \WeakMap<\WP_REST_Request,array{ids:int[],total:int}>
	 */
	private \WeakMap $paged;

	/**
	 * Constructor.
	 *
	 * @param ObjectFieldsController $objects Field values reader and writer.
	 * @param QueryController        $query   Query grammar and limits.
	 */
	public function __construct(
		private readonly ObjectFieldsController $objects,
		private readonly QueryController $query
	) {
		$this->matched  = new \WeakMap();
		$this->sorted   = new \WeakMap();
		$this->coreSort = new \WeakMap();
		$this->paged    = new \WeakMap();
	}

	/**
	 * Hook the extension. Runs before core registers its routes.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerFields' ), 5 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'beforeCallbacks' ), 10, 3 );
	}

	/**
	 * Register the field on every REST-enabled object type and the query parameter on post types.
	 *
	 * @return void
	 */
	public function registerFields(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			$this->field( $type, 'post' );
			add_filter( 'rest_' . $type . '_collection_params', array( $this, 'collectionParams' ) );
			add_filter( 'rest_' . $type . '_query', array( $this, 'narrow' ), 10, 2 );
		}
		foreach ( get_taxonomies( array( 'show_in_rest' => true ) ) as $taxonomy ) {
			$this->field( $taxonomy, 'term' );
		}
		$this->field( 'user', 'user' );
		$this->field( 'comment', 'comment' );
	}

	/**
	 * Register the `nfields` field for one object type.
	 *
	 * @param string $object_type REST object type: post type, taxonomy, user or comment.
	 * @param string $kind        NF object type: post, term, user or comment.
	 * @return void
	 */
	private function field( string $object_type, string $kind ): void {
		register_rest_field(
			$object_type,
			'nfields',
			array(
				'get_callback'    => function ( $subject ) use ( $kind ) {
					return (object) $this->objects->valuesFor( $kind, (int) ( is_array( $subject ) ? ( $subject['id'] ?? 0 ) : 0 ) );
				},
				'update_callback' => function ( $value, $subject ) use ( $kind ) {
					$id = (int) ( $subject->ID ?? $subject->term_id ?? $subject->comment_ID ?? 0 );
					return $this->objects->saveFor( $kind, $id, is_array( $value ) ? $value : array() );
				},
				'schema'          => array(
					'description'          => __( 'Normalized Fields values by field name.', 'normalized-fields' ),
					'type'                 => 'object',
					'additionalProperties' => true,
					'context'              => array( 'view', 'edit' ),
				),
			)
		);
	}

	/**
	 * Add the `nfields` query parameter.
	 *
	 * @param array<string,mixed> $params Collection parameters.
	 * @return array<string,mixed>
	 */
	public function collectionParams( array $params ): array {
		$params['nfields'] = array(
			'description' => __( 'Filter by Normalized Fields values, as in nfields/v1/query: nfields[where][price][lt]=50.', 'normalized-fields' ),
			'type'        => 'object',
			'default'     => null,
		);
		return $params;
	}

	/**
	 * Resolve the `nfields` parameter before the collection callback runs; a bad or over-limit query is refused here.
	 *
	 * @param mixed               $response Response so far.
	 * @param array<string,mixed> $handler  Route handler.
	 * @param \WP_REST_Request    $request  Request.
	 * @return mixed
	 */
	public function beforeCallbacks( mixed $response, $handler, $request ): mixed {
		unset( $handler );
		if ( null !== $response || ! $request instanceof \WP_REST_Request || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}
		$spec = $request->get_param( 'nfields' );
		if ( ! is_array( $spec ) ) {
			return $response;
		}
		$core = QueryLoop::coreSortOnly( $spec );
		if ( null !== $core ) {
			// Sort by a core field and no filter: no ID list, the collection query sorts itself.
			$this->coreSort[ $request ] = $core;
			return $response;
		}
		$type = $this->postTypeOfRoute( $request->get_route() );
		if ( null === $type ) {
			return $response;
		}
		$status = $request->get_param( 'status' );
		$ids    = $this->query->matchingIds( $spec, $type, is_array( $status ) ? implode( ',', array_map( 'strval', $status ) ) : (string) $status );
		if ( $ids instanceof \WP_REST_Response ) {
			$data = (array) $ids->get_data();
			return new \WP_Error( (string) ( $data['code'] ?? 'nfields_rest_busy' ), (string) ( $data['message'] ?? '' ), array( 'status' => $ids->get_status() ) );
		}
		if ( $ids instanceof \WP_Error && 'nfields_rest_limit_exceeded' === $ids->get_error_code() && 'matches' === ( $ids->get_error_data()['limit'] ?? '' ) && ! LimitScope::limited() ) {
			// An editor's preview of a filter with more matches than the cap: page through the query itself.
			$spec     = QueryLoop::withCoreSort( $spec, $request->get_param( 'orderby' ) ?? 'date', $request->get_param( 'order' ) ?? 'desc' );
			$per_page = max( 1, min( 100, (int) ( $request->get_param( 'per_page' ) ?? 10 ) ) );
			$offset   = null !== $request->get_param( 'offset' ) ? max( 0, (int) $request->get_param( 'offset' ) ) : max( 0, ( (int) ( $request->get_param( 'page' ) ?? 1 ) - 1 ) * $per_page );
			$page     = $this->query->matchingPage( $spec, $type, is_array( $status ) ? implode( ',', array_map( 'strval', $status ) ) : (string) $status, $offset, $per_page );
			if ( is_array( $page ) ) {
				$this->paged[ $request ] = $page;
				if ( '' !== trim( (string) ( is_scalar( $spec['orderby'] ?? null ) ? $spec['orderby'] : '' ) ) ) {
					$this->sorted[ $request ] = true;
				}
				return $response;
			}
			$ids = $page;
			if ( $ids instanceof \WP_REST_Response ) {
				$data = (array) $ids->get_data();
				return new \WP_Error( (string) ( $data['code'] ?? 'nfields_rest_busy' ), (string) ( $data['message'] ?? '' ), array( 'status' => $ids->get_status() ) );
			}
		}
		if ( $ids instanceof \WP_Error ) {
			return $ids;
		}
		$this->matched[ $request ] = $ids;
		if ( '' !== trim( (string) ( is_scalar( $spec['orderby'] ?? null ) ? $spec['orderby'] : '' ) ) ) {
			$this->sorted[ $request ] = true;
		}
		return $response;
	}

	/**
	 * Restrict the WP_Query to the matched IDs.
	 *
	 * @param array<string,mixed> $args    Query arguments.
	 * @param \WP_REST_Request    $request Request.
	 * @return array<string,mixed>
	 */
	public function narrow( array $args, $request ): array {
		if ( $request instanceof \WP_REST_Request && isset( $this->coreSort[ $request ] ) ) {
			list( $args['orderby'], $args['order'] ) = $this->coreSort[ $request ];
			return $args;
		}
		if ( $request instanceof \WP_REST_Request && isset( $this->paged[ $request ] ) ) {
			$page                        = $this->paged[ $request ];
			$args['post__in']            = array() === $page['ids'] ? array( 0 ) : $page['ids'];
			$args['orderby']             = 'post__in';
			$args['nfields_found_total'] = $page['total'];
			$args['no_found_rows']       = false;
			unset( $args['offset'], $args['order'], $args['paged'] );
			return $args;
		}
		if ( ! $request instanceof \WP_REST_Request || ! isset( $this->matched[ $request ] ) ) {
			return $args;
		}
		$ids = $this->matched[ $request ];
		if ( ! empty( $args['post__in'] ) ) {
			$ids = array_values( array_intersect( $ids, array_map( 'intval', (array) $args['post__in'] ) ) );
		}
		$args['post__in'] = array() === $ids ? array( 0 ) : $ids;
		if ( isset( $this->sorted[ $request ] ) ) {
			$args['orderby'] = 'post__in';
			unset( $args['order'] );
		}
		return $args;
	}

	/**
	 * Post type whose collection route this is.
	 *
	 * @param string $route Request route.
	 * @return string|null
	 */
	private function postTypeOfRoute( string $route ): ?string {
		$route = '/' . trim( $route, '/' );
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			$space = '' !== (string) $type->rest_namespace ? (string) $type->rest_namespace : 'wp/v2';
			$slug  = '' !== (string) $type->rest_base ? (string) $type->rest_base : $type->name;
			$base  = '/' . $space . '/' . $slug;
			if ( $route === $base ) {
				return $type->name;
			}
		}
		return null;
	}
}

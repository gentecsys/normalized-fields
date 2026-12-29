<?php
/**
 * Registers NF's abilities with the WordPress Abilities API.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Abilities;

use NFields\Core\PluginSettings;
use NFields\Rest\AdminHealthController;
use NFields\Rest\CollectionsController;
use NFields\Rest\LimitScope;

/**
 * Category `nfields`, abilities `nfields/health` and `nfields/describe-schema`. Nothing here writes: both abilities only read what
 * the matching REST routes already report. Without the Abilities API the service does nothing.
 */
final class Registrar {

	/**
	 * Category slug.
	 */
	public const CATEGORY = 'nfields';

	/**
	 * Keys of the JSON spec that map to REST /query parameters.
	 */
	private const SPEC_KEYS = array( 'where', 'any', 'all', 'related', 'row', 'tax', 'search', 'status', 'orderby', 'order', 'fields', 'embed' );

	/**
	 * Constructor.
	 *
	 * @param CollectionsController $collections Source of the exposed schema.
	 * @param AdminHealthController $health      Source of the health report.
	 */
	public function __construct(
		private readonly CollectionsController $collections,
		private readonly AdminHealthController $health
	) {}

	/**
	 * Hook the registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'registerCategory' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'registerAbilities' ) );
	}

	/**
	 * Add the `nfields` category.
	 *
	 * @return void
	 */
	public function registerCategory(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Normalized Fields', 'normalized-fields' ),
				'description' => __( 'Read what Normalized Fields exposes about the site.', 'normalized-fields' ),
			)
		);
	}

	/**
	 * Add the abilities.
	 *
	 * @return void
	 */
	public function registerAbilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		wp_register_ability(
			'nfields/describe-schema',
			array(
				'label'               => __( 'Describe the field schema', 'normalized-fields' ),
				'description'         => __( 'Lists the collections and fields that the REST API exposes, with their types.', 'normalized-fields' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => new \stdClass(),
					'additionalProperties' => false,
					// A call without input (GET .../run with no `input`, an MCP tool call with no arguments) is valid.
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'collections' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
					'required'   => array( 'collections' ),
				),
				'execute_callback'    => array( $this, 'describeSchema' ),
				'permission_callback' => array( $this, 'canRead' ),
				'meta'                => self::meta( 'edit_posts' ),
			)
		);
		wp_register_ability(
			'nfields/get-fields',
			array(
				'label'               => __( 'Read the fields of one object', 'normalized-fields' ),
				'description'         => __( 'Reads the exposed field values of one post, term, user, comment or options page, as the REST API does.', 'normalized-fields' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'type'   => array(
							'type' => 'string',
							'enum' => array( 'post', 'term', 'user', 'comment', 'options' ),
						),
						'id'     => array( 'type' => array( 'string', 'integer' ) ),
						'fields' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'maxItems'    => 50,
							'description' => 'Field names; sub.name reads one sub field. Default: all exposed fields.',
						),
					),
					'required'             => array( 'type', 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'     => array( 'type' => array( 'string', 'integer' ) ),
						'type'   => array( 'type' => 'string' ),
						'fields' => array( 'type' => array( 'object', 'array' ) ),
					),
				),
				'execute_callback'    => array( $this, 'getFields' ),
				'permission_callback' => array( $this, 'canUse' ),
				'meta'                => self::meta( 'any signed-in user; the object is checked per call' ),
			)
		);
		wp_register_ability(
			'nfields/query',
			array(
				'label'               => __( 'Query posts by field values', 'normalized-fields' ),
				'description'         => __( 'Runs the same JSON query as the REST /query route: filters on exposed fields, sorting, paging. Never SQL.', 'normalized-fields' ),
				'category'            => self::CATEGORY,
				'input_schema'        => self::querySchema( true ),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'items'        => array( 'type' => 'array' ),
						'total'        => array( 'type' => array( 'integer', 'null' ) ),
						'total_capped' => array( 'type' => 'boolean' ),
						'next'         => array( 'type' => array( 'string', 'null' ) ),
					),
				),
				'execute_callback'    => array( $this, 'query' ),
				'permission_callback' => array( $this, 'canUse' ),
				'meta'                => self::meta( 'any signed-in user; results are limited to what that user may read' ),
			)
		);
		wp_register_ability(
			'nfields/count',
			array(
				'label'               => __( 'Count posts by field values', 'normalized-fields' ),
				'description'         => __( 'Counts the posts that match the same JSON filters as nfields/query.', 'normalized-fields' ),
				'category'            => self::CATEGORY,
				'input_schema'        => self::querySchema( false ),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'total'        => array( 'type' => array( 'integer', 'null' ) ),
						'total_capped' => array( 'type' => 'boolean' ),
					),
					'required'   => array( 'total' ),
				),
				'execute_callback'    => array( $this, 'count' ),
				'permission_callback' => array( $this, 'canUse' ),
				'meta'                => self::meta( 'any signed-in user; counts are limited to what that user may read' ),
			)
		);
		wp_register_ability(
			'nfields/update-fields',
			array(
				'label'               => __( 'Save field values of one object', 'normalized-fields' ),
				'description'         => __( 'Saves field values of one post, term, user, comment or options page, as PATCH on the REST fields route does: the user needs the edit capability, every value is validated, and nothing is saved if one fails. Off until an administrator allows AI writes in the NF settings.', 'normalized-fields' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'type'   => array(
							'type' => 'string',
							'enum' => array( 'post', 'term', 'user', 'comment', 'options' ),
						),
						'id'     => array( 'type' => array( 'string', 'integer' ) ),
						'fields' => array(
							'type'          => 'object',
							'minProperties' => 1,
							'description'   => 'Field name to new value.',
						),
					),
					'required'             => array( 'type', 'id', 'fields' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'     => array( 'type' => array( 'string', 'integer' ) ),
						'type'   => array( 'type' => 'string' ),
						'fields' => array( 'type' => array( 'object', 'array' ) ),
					),
				),
				'execute_callback'    => array( $this, 'updateFields' ),
				'permission_callback' => array( $this, 'canWrite' ),
				'meta'                => array(
					'annotations'        => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
					'nfields_capability' => 'AI writes on, and the edit capability for the object',
					'show_in_rest'       => true,
					'mcp'                => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);
		wp_register_ability(
			'nfields/health',
			array(
				'label'               => __( 'Report NF health', 'normalized-fields' ),
				'description'         => __( 'Reports the schema version, background jobs, cache and limits.', 'normalized-fields' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => new \stdClass(),
					'additionalProperties' => false,
					// A call without input (GET .../run with no `input`, an MCP tool call with no arguments) is valid.
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'schema' => array( 'type' => 'object' ),
						'jobs'   => array( 'type' => 'array' ),
					),
					'required'   => array( 'schema' ),
				),
				'execute_callback'    => array( $this, 'health' ),
				'permission_callback' => array( $this, 'canManage' ),
				'meta'                => self::meta( 'manage_options' ),
			)
		);
	}

	/**
	 * Logged-in users who can edit content. Never true for a visitor.
	 *
	 * @return bool
	 */
	public function canRead(): bool {
		return is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	/**
	 * Any logged-in user; the REST route behind each ability decides what that user may see.
	 *
	 * @return bool
	 */
	public function canUse(): bool {
		return is_user_logged_in();
	}

	/**
	 * Logged-in users, and only while the "AI agents" setting allows writes. The route behind the ability checks the edit capability.
	 *
	 * @return bool
	 */
	public function canWrite(): bool {
		return is_user_logged_in() && PluginSettings::aiWritesAllowed();
	}

	/**
	 * Administrators only. Never true for a visitor.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return is_user_logged_in() && current_user_can( 'manage_options' );
	}

	/**
	 * The exposed schema, as `GET /nfields/v1/collections` returns it.
	 *
	 * @return array<string,mixed>
	 */
	public function describeSchema(): array {
		$data = $this->collections->index()->get_data();
		return is_array( $data ) ? $data : array( 'collections' => array() );
	}

	/**
	 * The health report, as `GET /nfields/v1/admin/health` returns it.
	 *
	 * @return array<string,mixed>
	 */
	public function health(): array {
		$data = $this->health->health()->get_data();
		return is_array( $data ) ? $data : array();
	}

	/**
	 * `GET /nfields/v1/{type}/{id}/fields`.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function getFields( mixed $input = null ): array|\WP_Error {
		$in   = is_array( $input ) ? $input : array();
		$type = isset( $in['type'] ) && is_string( $in['type'] ) ? $in['type'] : '';
		$id   = isset( $in['id'] ) && ( is_string( $in['id'] ) || is_int( $in['id'] ) ) ? (string) $in['id'] : '';
		if ( ! in_array( $type, array( 'post', 'term', 'user', 'comment', 'options' ), true ) || 1 !== preg_match( '/^[A-Za-z0-9_\-]+$/', $id ) ) {
			return new \WP_Error( 'nfields_rest_invalid_param', __( 'type and id are required.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$params = array();
		if ( isset( $in['fields'] ) && is_array( $in['fields'] ) ) {
			$names = array_filter( array_map( static fn( $n ): string => is_string( $n ) && ! str_contains( $n, ',' ) ? trim( $n ) : '', $in['fields'] ), static fn( string $n ): bool => '' !== $n );
			if ( array() !== $names ) {
				$params['fields'] = implode( ',', $names );
			}
		}
		return $this->dispatch( '/nfields/v1/' . $type . '/' . $id . '/fields', $params );
	}

	/**
	 * `PATCH /nfields/v1/{type}/{id}/fields`: same permission, validation and all-or-nothing write as the route.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function updateFields( mixed $input = null ): array|\WP_Error {
		if ( ! PluginSettings::aiWritesAllowed() ) {
			return new \WP_Error( 'nfields_abilities_writes_off', __( 'AI writes are off.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		$in     = is_array( $input ) ? $input : array();
		$type   = isset( $in['type'] ) && is_string( $in['type'] ) ? $in['type'] : '';
		$id     = isset( $in['id'] ) && ( is_string( $in['id'] ) || is_int( $in['id'] ) ) ? (string) $in['id'] : '';
		$fields = $in['fields'] ?? null;
		if ( ! in_array( $type, array( 'post', 'term', 'user', 'comment', 'options' ), true ) || 1 !== preg_match( '/^[A-Za-z0-9_\-]+$/', $id ) || ! is_array( $fields ) || array() === $fields || array_is_list( $fields ) ) {
			return new \WP_Error( 'nfields_rest_invalid_param', __( 'type, id and a non-empty fields object are required.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$request = new \WP_REST_Request( 'PATCH', '/nfields/v1/' . $type . '/' . $id . '/fields' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'fields' => $fields ) ) );
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		$data = $response->get_data();
		$data = is_array( $data ) ? $data : array();
		/**
		 * Fires after an AI agent saved field values through the `nfields/update-fields` ability.
		 *
		 * @param int                 $user_id User who wrote.
		 * @param string              $type    Object type.
		 * @param string              $id      Object ID.
		 * @param array<string,mixed> $fields  Submitted values by field name.
		 */
		do_action( 'nfields/abilities/write', get_current_user_id(), $type, $id, $fields ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return $data;
	}

	/**
	 * `GET /nfields/v1/query/{post_type}`.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function query( mixed $input = null ): array|\WP_Error {
		$params = $this->queryParams( is_array( $input ) ? $input : array(), false );
		return $params instanceof \WP_Error ? $params : $this->dispatch( '/nfields/v1/query/' . $params['post_type'], $params['params'] );
	}

	/**
	 * The total of `GET /nfields/v1/query/{post_type}`, without items.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function count( mixed $input = null ): array|\WP_Error {
		$params = $this->queryParams( is_array( $input ) ? $input : array(), true );
		if ( $params instanceof \WP_Error ) {
			return $params;
		}
		$data = $this->dispatch( '/nfields/v1/query/' . $params['post_type'], $params['params'] );
		if ( $data instanceof \WP_Error ) {
			return $data;
		}
		return array(
			'total'        => isset( $data['total'] ) ? (int) $data['total'] : null,
			'total_capped' => ! empty( $data['total_capped'] ),
		);
	}

	/**
	 * Turn the JSON spec into REST parameters. Only the documented keys pass; the route validates the rest.
	 *
	 * @param array<mixed> $in    Ability input.
	 * @param bool         $count True for a count: one item, exact total, no projection.
	 * @return array{post_type:string,params:array<string,mixed>}|\WP_Error
	 */
	private function queryParams( array $in, bool $count ): array|\WP_Error {
		$post_type = isset( $in['post_type'] ) && is_string( $in['post_type'] ) ? $in['post_type'] : '';
		if ( 1 !== preg_match( '/^[a-z0-9_\-]+$/', $post_type ) ) {
			return new \WP_Error( 'nfields_rest_invalid_param', __( 'post_type is required.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$spec   = isset( $in['spec'] ) && is_array( $in['spec'] ) ? $in['spec'] : array();
		$params = array();
		foreach ( self::SPEC_KEYS as $key ) {
			if ( isset( $spec[ $key ] ) ) {
				$value = self::plain( $spec[ $key ], 4 );
				if ( null === $value ) {
					return new \WP_Error( 'nfields_rest_invalid_param', __( 'The spec holds a value that is not plain JSON.', 'normalized-fields' ), array( 'status' => 400 ) );
				}
				$params[ $key ] = $value;
			}
		}
		if ( $count ) {
			unset( $params['fields'], $params['embed'], $params['orderby'], $params['order'] );
			if ( ! LimitScope::limited() ) {
				// One item and an exact total. A user under the visitor limits gets the route's plain answer instead:
				// its query profile may not allow these parameters, and that answer carries the total too.
				$params['per_page'] = 1;
				$params['count']    = 'exact';
			}
			return array(
				'post_type' => $post_type,
				'params'    => $params,
			);
		}
		if ( isset( $in['limit'] ) && is_numeric( $in['limit'] ) ) {
			// Only when asked: without it the route's default page size applies, which a visitor-limited user may use.
			$params['per_page'] = (int) $in['limit'];
		}
		if ( isset( $in['page'] ) && is_numeric( $in['page'] ) ) {
			$params['page'] = (int) $in['page'];
		}
		if ( isset( $in['after'] ) && is_string( $in['after'] ) && '' !== $in['after'] ) {
			$params['after'] = $in['after'];
		}
		if ( isset( $in['count'] ) && is_string( $in['count'] ) ) {
			$params['count'] = $in['count'];
		}
		return array(
			'post_type' => $post_type,
			'params'    => $params,
		);
	}

	/**
	 * Keep scalars and arrays of scalars only, to a depth.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Remaining depth.
	 * @return mixed Null when the value is not plain.
	 */
	private static function plain( mixed $value, int $depth ): mixed {
		if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( ! is_array( $value ) || $depth < 1 || count( $value ) > 100 ) {
			return null;
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			$v = self::plain( $v, $depth - 1 );
			if ( null === $v ) {
				return null;
			}
			$out[ $k ] = $v;
		}
		return $out;
	}

	/**
	 * Run an internal GET on an NF route as the current user.
	 *
	 * @param string              $route  Route.
	 * @param array<string,mixed> $params Parameters.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function dispatch( string $route, array $params ): array|\WP_Error {
		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		$data = $response->get_data();
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Input schema shared by nfields/query and nfields/count.
	 *
	 * @param bool $paged True for nfields/query (adds limit, page, after, count).
	 * @return array<string,mixed>
	 */
	private static function querySchema( bool $paged ): array {
		$props = array(
			'post_type' => array( 'type' => 'string' ),
			'spec'      => array(
				'type'        => 'object',
				'description' => 'Same keys as the REST /query parameters: where, any, all, related, row, tax, search, status' . ( $paged ? ', orderby, order, fields, embed' : '' ) . '.',
			),
		);
		if ( $paged ) {
			$props['limit'] = array(
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 100,
				'description' => 'Items per page. Default: the REST route default.',
			);
			$props['page']  = array(
				'type'    => 'integer',
				'minimum' => 1,
			);
			$props['after'] = array( 'type' => 'string' );
			$props['count'] = array(
				'type' => 'string',
				'enum' => array( 'exact', 'capped', 'none' ),
			);
		}
		return array(
			'type'                 => 'object',
			'properties'           => $props,
			'required'             => array( 'post_type' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Annotations for a read-only ability, flagged for the MCP Adapter.
	 *
	 * @param string $capability What the caller needs, as shown in the agent guide.
	 * @return array<string,mixed>
	 */
	private static function meta( string $capability ): array {
		return array(
			'annotations'        => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'nfields_capability' => $capability,
			'show_in_rest'       => true,
			'mcp'                => array(
				'public' => true,
				'type'   => 'tool',
			),
		);
	}
}

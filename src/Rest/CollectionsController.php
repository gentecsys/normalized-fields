<?php
/**
 * `GET /nfields/v1/collections` and `/nfields/v1/collections/{key}` (contracts/rest.md).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Acf\LocalRegistry;

/**
 * Read-only description of collections and their exposed fields. Reads the registry, never SQL.
 */
final class CollectionsController {

	/**
	 * Route namespace.
	 */
	public const NAMESPACE = 'nfields/v1';

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry $registry Collection registry.
	 * @param Exposure      $exposure Exposure rules.
	 */
	public function __construct(
		private readonly LocalRegistry $registry,
		private readonly Exposure $exposure
	) {}

	/**
	 * Register both routes.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/collections',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => '__return_true',
				'allow_batch'         => array( 'v1' => true ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/collections/(?P<key>[A-Za-z0-9_\-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'show' ),
				'permission_callback' => '__return_true',
				'allow_batch'         => array( 'v1' => true ),
				'args'                => array(
					'key' => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * List every active collection that has at least one exposed field.
	 *
	 * @return \WP_REST_Response
	 */
	public function index(): \WP_REST_Response {
		$out = array();
		foreach ( $this->registry->groups() as $group ) {
			$described = $this->describe( $group );
			if ( null !== $described ) {
				$out[] = $described;
			}
		}
		return ( new Headers() )->respond( array( 'collections' => $out ) );
	}

	/**
	 * One collection by key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$group     = $this->registry->group( (string) $request['key'] );
		$described = is_array( $group ) ? $this->describe( $group ) : null;
		if ( null === $described ) {
			return new \WP_Error( 'nfields_rest_collection_not_found', __( 'Collection not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		return ( new Headers() )->respond( $described );
	}

	/**
	 * Describe a group, or null when it is inactive or exposes nothing.
	 *
	 * @param array<string,mixed> $group Group definition.
	 * @return array<string,mixed>|null
	 */
	private function describe( array $group ): ?array {
		if ( isset( $group['active'] ) && ! $group['active'] ) {
			return null;
		}
		return $this->exposure->describeCollection( $group, $this->registry->loadedFields( (string) $group['key'] ) );
	}
}

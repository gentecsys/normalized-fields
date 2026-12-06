<?php
/**
 * `GET /nf/v1/collections` and `/nf/v1/collections/{key}` (contracts/rest.md).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

use NF\Acf\LocalRegistry;

/**
 * Read-only description of collections and their exposed fields. Reads the registry, never SQL.
 */
final class CollectionsController {

	/**
	 * Route namespace.
	 */
	public const NAMESPACE = 'nf/v1';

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
					'key' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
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
		return $this->respond( $out );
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
			return new \WP_Error( 'nf_rest_collection_not_found', __( 'Collection not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		return $this->respond( $described );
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
		return $this->exposure->describeCollection( $group, $this->registry->fields( (string) $group['key'] ) );
	}

	/**
	 * Wrap data with the cache headers: public for anonymous requests, private and uncached otherwise.
	 *
	 * @param mixed $data Response data.
	 * @return \WP_REST_Response
	 */
	private function respond( mixed $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data );
		if ( is_user_logged_in() ) {
			$response->header( 'Cache-Control', 'private, no-store' );
		} else {
			$ttl = max( 0, (int) apply_filters( 'nf/rest/cache_ttl', 300 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$response->header( 'Cache-Control', sprintf( 'public, s-maxage=%d, stale-while-revalidate=%d, stale-if-error=3600', $ttl, 2 * $ttl ) );
		}
		$response->header( 'Vary', 'Accept-Encoding' );
		return $response;
	}
}

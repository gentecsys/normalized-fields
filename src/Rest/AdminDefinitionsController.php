<?php
/**
 * `nf/v1/admin/definitions`: export and import post types, taxonomies and options pages as NF JSON.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

use NF\Definitions\Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators only. An import is previewed first; every write goes through the registries' own validators.
 */
final class AdminDefinitionsController {

	/**
	 * Constructor.
	 *
	 * @param Bundle $bundle Export and import service.
	 */
	public function __construct( private readonly Bundle $bundle ) {}

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		$routes = array(
			'/admin/definitions/export'         => 'export',
			'/admin/definitions/import/preview' => 'preview',
			'/admin/definitions/import'         => 'import',
		);
		foreach ( $routes as $route => $method ) {
			register_rest_route(
				CollectionsController::NAMESPACE,
				$route,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $method ),
					'permission_callback' => array( $this, 'canManage' ),
				)
			);
		}
	}

	/**
	 * Whether the user may manage definitions.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * Export the chosen definitions.
	 *
	 * @param \WP_REST_Request $request Body: `selection`, kind => keys.
	 * @return \WP_REST_Response
	 */
	public function export( \WP_REST_Request $request ): \WP_REST_Response {
		$selection = array();
		$given     = $request->get_param( 'selection' );
		foreach ( is_array( $given ) ? $given : array() as $kind => $keys ) {
			if ( isset( Bundle::KINDS[ $kind ] ) ) {
				$selection[ (string) $kind ] = array_map( 'sanitize_key', array_filter( (array) $keys, 'is_string' ) );
			}
		}
		return $this->respond( $this->bundle->export( $selection ) );
	}

	/**
	 * Say what an import would do.
	 *
	 * @param \WP_REST_Request $request Body: `bundle`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = $this->bundle->preview( $this->bundleParam( $request ) );
		return is_wp_error( $result ) ? $result : $this->respond( $result );
	}

	/**
	 * Import. Nothing is written when any chosen item is not valid (status 422).
	 *
	 * @param \WP_REST_Request $request Body: `bundle`, `choices`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$choices = $request->get_param( 'choices' );
		$result  = $this->bundle->apply( $this->bundleParam( $request ), is_array( $choices ) ? $choices : array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->respond( $result, array() === $result['errors'] ? 200 : 422 );
	}

	/**
	 * The bundle sent, as an array.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private function bundleParam( \WP_REST_Request $request ): array {
		$bundle = $request->get_param( 'bundle' );
		return is_array( $bundle ) ? $bundle : array();
	}

	/**
	 * Response with no caching.
	 *
	 * @param array<string,mixed> $data   Data.
	 * @param int                 $status Status.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}

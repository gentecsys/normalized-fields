<?php
/**
 * `nf/v1/admin/backend`: read-only backend status, provider presets, wp-config snippet and a connection test.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

use InvalidArgumentException;
use NF\Backend\BackendStatus;
use NF\Backend\ProviderPresets;

/**
 * Nothing here writes: settings live in wp-config.php or the environment, never in the database. No response holds the
 * password or the connection string.
 */
final class AdminBackendController {

	/**
	 * Constructor.
	 *
	 * @param BackendStatus $status Status service.
	 */
	public function __construct( private readonly BackendStatus $status = new BackendStatus() ) {}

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
		$ns = CollectionsController::NAMESPACE;
		register_rest_route(
			$ns,
			'/admin/backend',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'report' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/backend/snippet',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'snippet' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'provider'    => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array_keys( ProviderPresets::all() ),
					),
					'host'        => array( 'type' => 'string' ),
					'port'        => array( 'type' => array( 'string', 'integer' ) ),
					'dbname'      => array( 'type' => 'string' ),
					'user'        => array( 'type' => 'string' ),
					'sslrootcert' => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/backend/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'test' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
	}

	/**
	 * Administrators only.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		// The settings live in wp-config.php or the server environment and serve every site of a network, so on
		// multisite only a network admin sees them or tests the connection.
		return current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' );
	}

	/**
	 * Status and presets.
	 *
	 * @return \WP_REST_Response
	 */
	public function report(): \WP_REST_Response {
		return $this->respond(
			array(
				'status'    => $this->status->report(),
				'providers' => ProviderPresets::all(),
			)
		);
	}

	/**
	 * A wp-config.php snippet for a provider.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function snippet( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$values = array();
		foreach ( array( 'host', 'port', 'dbname', 'user', 'sslrootcert' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_int( $value ) ) {
				$value = (string) $value;
			}
			if ( is_string( $value ) ) {
				$values[ $key ] = sanitize_text_field( $value );
			}
		}
		try {
			$snippet = ProviderPresets::snippet( sanitize_key( (string) $request->get_param( 'provider' ) ), $values );
		} catch ( InvalidArgumentException ) {
			return new \WP_Error( 'nf_invalid_backend_setting', __( 'A value is not allowed in the snippet: no spaces, quotes, semicolons, backslashes or $ signs, and the port must be 1 to 65535.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		return $this->respond( array( 'snippet' => $snippet ) );
	}

	/**
	 * Try the connection once.
	 *
	 * @return \WP_REST_Response
	 */
	public function test(): \WP_REST_Response {
		return $this->respond( $this->status->test() );
	}

	/**
	 * Private, uncached response.
	 *
	 * @param array<string,mixed> $data Body.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}

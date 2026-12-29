<?php
/**
 * `GET|PUT /nfields/v1/admin/settings`: NF's plugin settings (global date and time formats).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Admin\OptionsHistory;
use NFields\Core\PluginSettings;

/**
 * Reads and saves the `nfields_settings` option. Administrators only.
 */
final class AdminSettingsController {

	/**
	 * Constructor.
	 *
	 * @param PluginSettings $settings Settings store.
	 */
	public function __construct( private readonly PluginSettings $settings ) {}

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
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
			)
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/settings/options-history',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'deleteHistory' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
	}

	/**
	 * Whether the caller may manage settings.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * Current settings, the ACF defaults and the site's WordPress formats (for presets).
	 *
	 * @return \WP_REST_Response
	 */
	public function show(): \WP_REST_Response {
		return $this->respond( $this->settings->all() );
	}

	/**
	 * Save settings from the JSON body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_json_params();
		return $this->respond( $this->settings->update( is_array( $body ) ? $body : array() ) );
	}

	/**
	 * Delete every recorded options page save.
	 *
	 * @return \WP_REST_Response
	 */
	public function deleteHistory(): \WP_REST_Response {
		$deleted  = ( new OptionsHistory( $this->settings ) )->deleteAll();
		$response = new \WP_REST_Response( array( 'deleted' => $deleted ) );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Response body.
	 *
	 * @param array<string,string> $settings Stored settings.
	 * @return \WP_REST_Response
	 */
	private function respond( array $settings ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'settings'      => $settings,
				'history_saves' => ( new OptionsHistory( $this->settings ) )->count(),
				'guest_counter' => \NFields\Acf\GuestLimiter::available(),
				'defaults'      => PluginSettings::DEFAULTS,
				'wp'            => array(
					'date' => (string) get_option( 'date_format' ),
					'time' => (string) get_option( 'time_format' ),
				),
			)
		);
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}

<?php
/**
 * `GET /nfields/v1/admin/ai/guide`: the Markdown guide for AI agents, for the Settings screen.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Abilities\AgentGuide;
use NFields\Ai\AiSettings;
use NFields\Core\PluginSettings;

/**
 * Administrators only. Builds the guide for this site from the registered abilities; field names are included only on request.
 */
final class AdminAgentGuideController {

	/**
	 * Constructor.
	 *
	 * @param CollectionsController $collections Source of the exposed schema.
	 * @param AiSettings            $settings    AI settings.
	 * @param PluginSettings        $plugin      Plugin settings.
	 */
	public function __construct(
		private readonly CollectionsController $collections,
		private readonly AiSettings $settings = new AiSettings(),
		private readonly PluginSettings $plugin = new PluginSettings()
	) {}

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/ai/guide',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'show' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'collections' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Whether the caller may read the guide.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * The site guide.
	 *
	 * @param \WP_REST_Request $request Request: collections.
	 * @return \WP_REST_Response
	 */
	public function show( \WP_REST_Request $request ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'markdown' => $this->markdown( true, true === $request->get_param( 'collections' ) ),
				'filename' => 'nfields-agent-guide.md',
			)
		);
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Build the guide.
	 *
	 * @param bool $site        Add the site section.
	 * @param bool $collections Add collection and field names (site form only).
	 * @return string
	 */
	public function markdown( bool $site, bool $collections ): string {
		$abilities = AgentGuide::registered();
		if ( ! $site ) {
			return AgentGuide::render( $abilities );
		}
		$facts = array(
			'url'        => home_url( '/' ),
			'ai_writes'  => '1' === $this->plugin->all()['ai_writes'],
			'post_types' => $this->settings->allowedPostTypes(),
		);
		if ( $collections ) {
			$data                 = $this->collections->index()->get_data();
			$facts['collections'] = is_array( $data['collections'] ?? null ) ? $data['collections'] : array();
		}
		return AgentGuide::render( $abilities, $facts );
	}
}

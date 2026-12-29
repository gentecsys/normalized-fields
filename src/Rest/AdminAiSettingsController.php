<?php
/**
 * `GET|PUT /nfields/v1/admin/ai/settings`: the AI settings and the call log, for the Settings screen.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Ai\AiSettings;
use NFields\Ai\CallLog;
use NFields\Ai\CoreModel;
use NFields\Core\PluginSettings;

/**
 * Administrators only. Reads and saves the `nfields_ai_settings` option and the AI agents' write switch, and lists the latest
 * call-log entries. The log holds no prompts or values.
 */
final class AdminAiSettingsController {

	/**
	 * Most log entries returned.
	 */
	public const LOG_LIMIT = 50;

	/**
	 * Constructor.
	 *
	 * @param AiSettings     $settings AI settings.
	 * @param CallLog        $log      Call log.
	 * @param PluginSettings $plugin   Plugin settings, for the AI agents' write switch (`ai_writes`).
	 */
	public function __construct(
		private readonly AiSettings $settings,
		private readonly CallLog $log,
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
	 * Register the routes.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/ai/settings',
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
	 * Current settings, the post types to choose from and the latest log entries.
	 *
	 * @return \WP_REST_Response
	 */
	public function show(): \WP_REST_Response {
		return $this->respond( $this->settings->all() );
	}

	/**
	 * Save settings from the JSON body. Only the known keys are used.
	 *
	 * @param \WP_REST_Request $request Request: enabled, post_types, exclude, ai_writes.
	 * @return \WP_REST_Response
	 */
	public function save( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		if ( array_key_exists( 'ai_writes', $body ) ) {
			$this->plugin->update( array( 'ai_writes' => $body['ai_writes'] ) );
		}
		if ( array_key_exists( 'ai_schema_writes', $body ) ) {
			$this->plugin->update( array( 'ai_schema_writes' => $body['ai_schema_writes'] ) );
		}
		if ( array_key_exists( 'post_types', $body ) && is_array( $body['post_types'] ) ) {
			$known   = array_keys( $this->postTypes() );
			$chosen  = $body['post_types'];
			$allowed = array();
			foreach ( $chosen as $type ) {
				if ( is_string( $type ) && in_array( $type, $known, true ) ) {
					$allowed[] = $type;
				}
			}
			$body['post_types'] = $allowed;
		}
		$changes = array_intersect_key( $body, array_flip( array( 'enabled', 'post_types', 'exclude' ) ) );
		return $this->respond( $this->settings->update( $changes ) );
	}

	/**
	 * Response body.
	 *
	 * @param array{enabled:string,post_types:string[],exclude:string[]} $settings Stored settings.
	 * @return \WP_REST_Response
	 */
	private function respond( array $settings ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'settings'         => $settings,
				'ai_writes'        => $this->plugin->all()['ai_writes'],
				'ai_schema_writes' => $this->plugin->all()['ai_schema_writes'],
				'post_types'       => array_values( $this->postTypes() ),
				'provider'         => CoreModel::connected(),
				'log'              => $this->entries(),
			)
		);
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Post types an admin can allow, by name.
	 *
	 * @return array<string,array{name:string,label:string}>
	 */
	private function postTypes(): array {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $name => $type ) {
			if ( in_array( $name, array( 'attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'wp_global_styles' ), true ) ) {
				continue;
			}
			$out[ $name ] = array(
				'name'  => (string) $name,
				'label' => wp_strip_all_tags( (string) ( $type->labels->name ?? $name ) ),
			);
		}
		return $out;
	}

	/**
	 * The latest log entries, newest first, with the user's display name.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function entries(): array {
		$rows  = array_reverse( array_slice( $this->log->entries(), -self::LOG_LIMIT ) );
		$names = array();
		$out   = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['user'] ?? 0 );
			if ( $id > 0 && ! isset( $names[ $id ] ) ) {
				$user         = get_userdata( $id );
				$names[ $id ] = $user ? (string) $user->display_name : '';
			}
			$out[] = array(
				'time'      => (int) ( $row['time'] ?? 0 ),
				'feature'   => (string) ( $row['feature'] ?? '' ),
				'user'      => $id,
				'user_name' => $names[ $id ] ?? '',
				'object'    => (string) ( $row['object'] ?? '' ),
				'tokens'    => isset( $row['tokens'] ) ? (int) $row['tokens'] : null,
				'status'    => (string) ( $row['status'] ?? '' ),
			);
		}
		return $out;
	}
}

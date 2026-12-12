<?php
/**
 * `GET /nf/v1/admin/collections`: admin-private list of every registered collection.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

use NF\Acf\LocalRegistry;

/**
 * Lists collections for the admin screen. Administrators only.
 *
 * Registered in every site mode (owner 2026-12-12: NF shows what ACF holds, it never hides it). With ACF off the
 * list is NF's registry; with ACF active it is ACF's own field groups (database, JSON and PHP), each marked with
 * the plugin that owns its values.
 */
final class AdminCollectionsController {

	/**
	 * Capability required for the admin routes.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry $registry       Collection registry (ACF off).
	 * @param \Closure|null $acfGroups      With ACF active: returns ACF's field groups, each with `nf_field_count` and `nf_source`.
	 * @param \Closure|null $ownsCollection With ACF active: whether NF owns a collection's values, by key.
	 */
	public function __construct(
		private readonly LocalRegistry $registry,
		private readonly ?\Closure $acfGroups = null,
		private readonly ?\Closure $ownsCollection = null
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
			'/admin/collections',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
	}

	/**
	 * Only users who can manage options, never anonymous.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * Every collection, active or not.
	 *
	 * @return \WP_REST_Response
	 */
	public function index(): \WP_REST_Response {
		$acf    = null !== $this->acfGroups;
		$groups = $acf ? (array) ( $this->acfGroups )() : $this->registry->groups();
		$out    = array();
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || ! isset( $group['key'] ) ) {
				continue;
			}
			$key   = (string) $group['key'];
			$owner = 'nf';
			if ( $acf ) {
				$owner = null !== $this->ownsCollection && ( $this->ownsCollection )( $key ) ? 'nf' : 'acf';
			}
			$out[] = array(
				'key'         => $key,
				'title'       => sanitize_text_field( (string) ( $group['title'] ?? '' ) ),
				'source'      => sanitize_key( (string) ( $group['nf_source'] ?? 'code' ) ),
				'owner'       => $owner,
				'active'      => ! isset( $group['active'] ) || (bool) $group['active'],
				'field_count' => isset( $group['nf_field_count'] ) ? (int) $group['nf_field_count'] : count( $this->registry->fields( $key ) ),
				'location'    => $this->locationSummary( $group['location'] ?? array() ),
			);
		}
		$response = new \WP_REST_Response( array( 'collections' => $out ) );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * One short text per OR group, such as `post_type == page`.
	 *
	 * @param mixed $location Location rules: a list of AND groups of rules.
	 * @return string[]
	 */
	private function locationSummary( mixed $location ): array {
		$out = array();
		if ( ! is_array( $location ) ) {
			return $out;
		}
		foreach ( $location as $and ) {
			$parts = array();
			foreach ( is_array( $and ) ? $and : array() as $rule ) {
				if ( is_array( $rule ) && isset( $rule['param'] ) ) {
					$bits    = array( $rule['param'], $rule['operator'] ?? '==', $rule['value'] ?? '' );
					$parts[] = implode( ' ', array_map( static fn( $b ): string => is_scalar( $b ) ? sanitize_text_field( (string) $b ) : '', $bits ) );
				}
			}
			if ( array() !== $parts ) {
				$out[] = implode( ' && ', $parts );
			}
		}
		return $out;
	}
}

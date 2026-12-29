<?php
/**
 * `nfields/v1/admin/network-sync`: push definitions from this site to other sites of a network.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Definitions\Bundle;
use NFields\Definitions\NetworkSync;
use NFields\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Network administrators only. The bundle is built on the server from the stored definitions of the site that answers
 * (the main site, when called from the network admin); a request names items and target sites, never a bundle.
 */
final class AdminNetworkSyncController {

	/**
	 * Constructor.
	 *
	 * @param Bundle      $bundle Export service for the site that answers.
	 * @param NetworkSync $sync   Pushes a bundle to other sites.
	 */
	public function __construct( private readonly Bundle $bundle, private readonly NetworkSync $sync ) {}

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
			'/admin/network-sync',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'overview' ),
				'permission_callback' => array( $this, 'canSync' ),
			)
		);
		foreach ( array( 'preview', 'push' ) as $route ) {
			register_rest_route(
				CollectionsController::NAMESPACE,
				'/admin/network-sync/' . $route,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $route ),
					'permission_callback' => array( $this, 'canSync' ),
				)
			);
		}
	}

	/**
	 * Whether the user may sync definitions across the network.
	 *
	 * @return bool
	 */
	public function canSync(): bool {
		return is_multisite() && current_user_can( 'manage_network' );
	}

	/**
	 * The stored items that can be pushed and the sites they can go to.
	 *
	 * @return \WP_REST_Response
	 */
	public function overview(): \WP_REST_Response {
		return $this->respond(
			array(
				'source' => $this->describe( get_current_blog_id() ),
				'items'  => $this->items(),
				'sites'  => $this->sites(),
			)
		);
	}

	/**
	 * Say what a push would do on each site, without writing.
	 *
	 * @param \WP_REST_Request $request Body: `selection`, `sites`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$built = $this->build( $request );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		$reports = $this->sync->preview( $built['bundle'], $built['sites'] );
		return is_wp_error( $reports ) ? $reports : $this->respond( array( 'reports' => $reports ) );
	}

	/**
	 * Push the selection to each site.
	 *
	 * @param \WP_REST_Request $request Body: `selection`, `sites`, `on_conflict` (`skip` or `replace`).
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function push( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$built = $this->build( $request );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		$conflict = sanitize_key( (string) $request->get_param( 'on_conflict' ) );
		if ( '' === $conflict ) {
			$conflict = 'skip';
		}
		if ( ! in_array( $conflict, array( 'skip', 'replace' ), true ) ) {
			return new \WP_Error( 'nfields_sync_bad_conflict', __( 'Choose skip or replace for items a site already has.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$choices = array();
		if ( 'replace' === $conflict ) {
			foreach ( $built['sites'] as $id ) {
				$choices[ $id ] = array_fill_keys( $built['items'], 'replace' );
			}
		}
		$reports = $this->sync->push( $built['bundle'], $built['sites'], $choices );
		return is_wp_error( $reports ) ? $reports : $this->respond( array( 'reports' => $reports ) );
	}

	/**
	 * Bundle, item ids and target sites for a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{bundle:array<string,mixed>,items:string[],sites:int[]}|\WP_Error
	 */
	private function build( \WP_REST_Request $request ): array|\WP_Error {
		$selection = array();
		$given     = $request->get_param( 'selection' );
		foreach ( is_array( $given ) ? $given : array() as $kind => $keys ) {
			$list = array_values( array_filter( array_map( 'sanitize_key', array_filter( (array) $keys, 'is_string' ) ) ) );
			// An empty list would mean every item of the kind in `Bundle::export()`; here it means none.
			if ( isset( Bundle::KINDS[ $kind ] ) && array() !== $list ) {
				$selection[ (string) $kind ] = $list;
			}
		}
		if ( array() === $selection ) {
			return new \WP_Error( 'nfields_selection_required', __( 'Choose what to push.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$sites = array();
		$given = $request->get_param( 'sites' );
		foreach ( is_array( $given ) ? $given : array() as $id ) {
			if ( is_scalar( $id ) ) {
				$sites[] = absint( $id );
			}
		}
		$bundle = $this->bundle->export( $selection );
		$items  = array();
		foreach ( $this->items( $bundle ) as $item ) {
			$items[] = $item['kind'] . ':' . $item['key'];
		}
		if ( array() === $items ) {
			return new \WP_Error( 'nfields_nothing_to_push', __( 'Nothing stored matches the choice.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		return array(
			'bundle' => $bundle,
			'items'  => $items,
			'sites'  => $sites,
		);
	}

	/**
	 * Items of a bundle (default: everything stored on this site) for the picker.
	 *
	 * @param array<string,mixed>|null $bundle Exported bundle.
	 * @return array<int,array{kind:string,key:string,label:string}>
	 */
	private function items( ?array $bundle = null ): array {
		$bundle = $bundle ?? $this->bundle->export();
		$out    = array();
		foreach ( Bundle::KINDS as $kind => $keyField ) {
			foreach ( is_array( $bundle[ $kind ] ?? null ) ? $bundle[ $kind ] : array() as $def ) {
				$key = is_array( $def ) && is_string( $def[ $keyField ] ?? null ) ? $def[ $keyField ] : '';
				if ( '' === $key ) {
					continue;
				}
				$label = $key;
				foreach ( array( 'plural', 'title', 'page_title', 'menu_title' ) as $field ) {
					if ( is_string( $def[ $field ] ?? null ) && '' !== $def[ $field ] ) {
						$label = $def[ $field ];
						break;
					}
				}
				$out[] = array(
					'kind'  => $kind,
					'key'   => $key,
					'label' => $label,
				);
			}
		}
		return $out;
	}

	/**
	 * Sites that can be targets: not the source, not archived, deleted or spam. Whether a site's NF database is up to date is read on the site.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function sites(): array {
		$found = get_sites(
			array(
				'fields'   => 'ids',
				'number'   => NetworkSync::MAX_SITES,
				'archived' => 0,
				'deleted'  => 0,
				'spam'     => 0,
				'orderby'  => 'id',
				'order'    => 'ASC',
			)
		);
		$out   = array();
		foreach ( array_map( 'intval', $found ) as $id ) {
			if ( get_current_blog_id() !== $id ) {
				$out[] = $this->describe( $id ) + array( 'current' => $this->schemaCurrent( $id ) );
			}
		}
		return $out;
	}

	/**
	 * A site's id, name and address.
	 *
	 * @param int $id Site id.
	 * @return array{id:int,name:string,url:string}
	 */
	private function describe( int $id ): array {
		$site = get_site( $id );
		return array(
			'id'   => $id,
			'name' => null === $site ? '' : (string) get_blog_option( $id, 'blogname', '' ),
			'url'  => null === $site ? '' : esc_url_raw( get_home_url( $id ) ),
		);
	}

	/**
	 * Whether a site's NF database is up to date (pushes skip a site that is behind).
	 *
	 * @param int $id Site id.
	 * @return bool
	 */
	private function schemaCurrent( int $id ): bool {
		switch_to_blog( $id );
		try {
			return Upgrader::isCurrent();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Response with no caching.
	 *
	 * @param array<string,mixed> $data Data.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}

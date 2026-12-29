<?php
/**
 * `nfields/v1/admin/options-pages`: list, create, update, duplicate, activate, deactivate and delete options pages.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Acf\LocalRegistry;
use NFields\Admin\OptionsPageRegistry;
use NFields\Admin\OptionsPages;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators only. Every write goes through the registry's one validator; pages added in code are read-only.
 */
final class AdminOptionsPagesController {

	/**
	 * Settings an administrator may send.
	 */
	private const FIELDS = array( 'title', 'menu_title', 'slug', 'parent', 'capability', 'position', 'icon', 'redirect', 'post_id', 'update_button', 'updated_message', 'active' );

	/**
	 * Constructor.
	 *
	 * @param OptionsPageRegistry $pages    Page definitions.
	 * @param LocalRegistry       $registry Collection registry, for the collections whose rules name a page.
	 */
	public function __construct( private readonly OptionsPageRegistry $pages, private readonly LocalRegistry $registry ) {}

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
		$ns   = CollectionsController::NAMESPACE;
		$slug = '(?P<slug>[a-z0-9_-]+)';
		register_rest_route(
			$ns,
			'/admin/options-pages',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/options-pages/' . $slug,
			array(
				array(
					'methods'             => 'PUT,PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
			)
		);
		foreach ( array( 'duplicate', 'activate', 'deactivate' ) as $action ) {
			register_rest_route(
				$ns,
				'/admin/options-pages/' . $slug . '/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $action ),
					'permission_callback' => array( $this, 'canManage' ),
				)
			);
		}
	}

	/**
	 * Whether the caller may manage options pages. This is also the only capability that may set a page's value location.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * Every page, and the choices for the form.
	 *
	 * @return \WP_REST_Response
	 */
	public function index(): \WP_REST_Response {
		$parents = array();
		foreach ( OptionsPageRegistry::coreMenus() as $slug => $label ) {
			$parents[] = array(
				'value' => $slug,
				'label' => $label,
				'kind'  => 'core',
			);
		}
		$pages = array_values( array_map( array( $this, 'shape' ), $this->pages->all( true ) ) );
		$pages = array_merge( $pages, $this->unlisted( $pages ) );
		foreach ( $pages as $page ) {
			if ( 'rule' === $page['source'] ) {
				continue; // Not a stored page yet: it cannot be a parent.
			}
			$parents[] = array(
				'value' => $page['slug'],
				'label' => $page['title'],
				'kind'  => 'nfields',
			);
		}
		return $this->respond(
			array(
				'pages'        => $pages,
				'parents'      => $parents,
				'capabilities' => self::capabilities(),
				'rule_choices' => OptionsPages::ruleChoices( $this->registry, $this->pages ),
			)
		);
	}

	/**
	 * Pages that only a location rule of an active collection names: they are in the menu with a title made from the slug.
	 *
	 * @param array<int,array<string,mixed>> $listed Pages that are defined.
	 * @return array<int,array<string,mixed>>
	 */
	private function unlisted( array $listed ): array {
		$known = array_column( $listed, 'slug' );
		$out   = array();
		foreach ( OptionsPages::slugs( $this->registry, $this->pages ) as $slug ) {
			$slug = (string) $slug;
			if ( in_array( $slug, $known, true ) ) {
				continue;
			}
			$page           = OptionsPages::definition( $slug, $this->pages );
			$page['source'] = 'rule';
			$out[]          = $this->shape( $page );
		}
		return $out;
	}

	/**
	 * Every capability a role of this site has, without the old user levels.
	 *
	 * @return string[]
	 */
	private static function capabilities(): array {
		$out = array();
		foreach ( wp_roles()->roles as $role ) {
			$out += (array) ( $role['capabilities'] ?? array() );
		}
		$out = array_filter( array_map( 'strval', array_keys( $out ) ), static fn( string $cap ): bool => sanitize_key( $cap ) === $cap && ! str_starts_with( $cap, 'level_' ) );
		sort( $out );
		return $out;
	}

	/**
	 * Create a page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$page = $this->pages->save( $this->input( $request ) );
		return is_wp_error( $page ) ? $page : $this->respond( $this->shape( $page ), 201 );
	}

	/**
	 * Update a stored page; settings that are not sent keep their value.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		$slug = $this->stored( $request );
		if ( is_wp_error( $slug ) ) {
			return $slug;
		}
		$page = $this->pages->save( $this->input( $request ), $slug );
		return is_wp_error( $page ) ? $page : $this->respond( $this->shape( $page ) );
	}

	/**
	 * Copy a page; the copy is inactive until turned on.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function duplicate( \WP_REST_Request $request ) {
		$page = $this->pages->duplicate( self::slug( $request ) );
		return is_wp_error( $page ) ? $page : $this->respond( $this->shape( $page ), 201 );
	}

	/**
	 * Turn a stored page on.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function activate( \WP_REST_Request $request ) {
		return $this->toggle( $request, true );
	}

	/**
	 * Turn a stored page off: it leaves the menu and its values stay.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function deactivate( \WP_REST_Request $request ) {
		return $this->toggle( $request, false );
	}

	/**
	 * Delete a stored page. Saved values are not touched.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ) {
		$slug = $this->stored( $request );
		if ( is_wp_error( $slug ) ) {
			return $slug;
		}
		$this->pages->delete( $slug );
		return $this->respond( array( 'deleted' => $slug ) );
	}

	/**
	 * Set `active` on a stored page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param bool             $active  New state.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function toggle( \WP_REST_Request $request, bool $active ) {
		$slug = $this->stored( $request );
		if ( is_wp_error( $slug ) ) {
			return $slug;
		}
		$page = $this->pages->save( array( 'active' => $active ), $slug );
		return is_wp_error( $page ) ? $page : $this->respond( $this->shape( $page ) );
	}

	/**
	 * The slug in the address. A body may carry a new `slug`, which `$request['slug']` would return instead.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private static function slug( \WP_REST_Request $request ): string {
		return sanitize_key( (string) ( $request->get_url_params()['slug'] ?? '' ) );
	}

	/**
	 * The slug of a stored page, or an error: pages added in code cannot be changed here.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string|\WP_Error
	 */
	private function stored( \WP_REST_Request $request ): string|\WP_Error {
		$slug = self::slug( $request );
		$page = $this->pages->find( $slug );
		if ( null === $page ) {
			return new \WP_Error( 'nfields_options_page_not_found', __( 'Options page not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		if ( 'code' === $page['source'] ) {
			return new \WP_Error( 'nfields_options_page_read_only', __( 'This page is registered in code and cannot be changed here.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		return $slug;
	}

	/**
	 * The settings sent in the body, and nothing else.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private function input( \WP_REST_Request $request ): array {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		$out  = array();
		foreach ( self::FIELDS as $field ) {
			if ( array_key_exists( $field, $body ) && ( is_scalar( $body[ $field ] ) || null === $body[ $field ] ) ) {
				$out[ $field ] = $body[ $field ];
			}
		}
		return $out;
	}

	/**
	 * A page as the screen reads it.
	 *
	 * @param array<string,mixed> $page Page.
	 * @return array<string,mixed>
	 */
	private function shape( array $page ): array {
		$page['read_only']   = 'db' !== $page['source'];
		$page['url']         = $page['active'] ? admin_url( 'admin.php?page=' . OptionsPages::PREFIX . $page['slug'] ) : '';
		$page['collections'] = array();
		$page['fixed_rules'] = array(); // Collections from code or a file: a new slug does not reach their rules.
		foreach ( $this->registry->groups() as $group ) {
			if ( ( ! isset( $group['active'] ) || $group['active'] ) && in_array( $page['slug'], OptionsPages::ruleSlugs( $group ), true ) ) {
				$title                 = (string) ( $group['title'] ?? $group['key'] );
				$page['collections'][] = $title;
				if ( 'database' !== ( $group['nfields_source'] ?? 'code' ) ) {
					$page['fixed_rules'][] = $title;
				}
			}
		}
		return $page;
	}

	/**
	 * Response with the no-store header.
	 *
	 * @param array<string,mixed> $data   Body.
	 * @param int                 $status Status.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}

<?php
/**
 * `nfields/v1/admin/taxonomies`: list, read, create, update, duplicate and delete taxonomy definitions.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Taxonomies\TaxonomyRegistry;
use NFields\Taxonomies\TaxonomyValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators only. Every write goes through the registry's one validator. Deleting a definition never deletes terms.
 */
final class AdminTaxonomiesController {

	/**
	 * Constructor.
	 *
	 * @param TaxonomyRegistry $taxonomies Definitions.
	 */
	public function __construct( private readonly TaxonomyRegistry $taxonomies ) {}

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
		$ns  = CollectionsController::NAMESPACE;
		$key = '(?P<key>[a-z0-9_-]+)';
		$can = array( $this, 'canManage' );
		register_rest_route(
			$ns,
			'/admin/taxonomies',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/taxonomies/' . $key,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'read' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'PUT,PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/taxonomies/' . $key . '/duplicate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'duplicate' ),
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * Whether the caller may manage taxonomies.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * Every stored definition, and the choices for the form.
	 *
	 * @return \WP_REST_Response
	 */
	public function index(): \WP_REST_Response {
		return $this->respond(
			array(
				'taxonomies'     => array_values( array_map( array( $this, 'shape' ), $this->taxonomies->all() ) ),
				'code'           => $this->codeTaxonomies(),
				'object_choices' => $this->objectChoices(),
				'meta_boxes'     => TaxonomyValidator::META_BOXES,
			)
		);
	}

	/**
	 * One definition.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function read( \WP_REST_Request $request ) {
		$def = $this->taxonomies->find( (string) $request['key'] );
		return null === $def ? $this->notFound() : $this->respond( $this->shape( $def ) );
	}

	/**
	 * Create a definition.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$def = $this->taxonomies->save( $this->input( $request ) );
		return is_wp_error( $def ) ? $def : $this->respond( $this->shape( $def ), 201 );
	}

	/**
	 * Update a definition; settings that are not sent keep their value.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		// The URL key, not `$request['key']`: a JSON body that carries a new `key` would shadow it.
		$old = (string) ( $request->get_url_params()['key'] ?? $request['key'] );
		$def = $this->taxonomies->save( $this->input( $request ), $old );
		return is_wp_error( $def ) ? $def : $this->respond( $this->shape( $def ) );
	}

	/**
	 * Copy a definition; the copy is inactive until turned on.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function duplicate( \WP_REST_Request $request ) {
		$def = $this->taxonomies->duplicate( (string) $request['key'] );
		return is_wp_error( $def ) ? $def : $this->respond( $this->shape( $def ), 201 );
	}

	/**
	 * Delete a definition. The terms stay in the database; the answer says how many there are.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ) {
		$key   = (string) $request['key'];
		$terms = $this->termCount( $key );
		if ( ! $this->taxonomies->delete( $key ) ) {
			return $this->notFound();
		}
		return $this->respond(
			array(
				'deleted' => $key,
				'kept'    => $terms,
			)
		);
	}

	/**
	 * Number of terms stored for a taxonomy, registered or not.
	 *
	 * @param string $key Taxonomy.
	 * @return int
	 */
	private function termCount( string $key ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The settings the request carries.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private function input( \WP_REST_Request $request ): array {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : $request->get_params();
		return array_intersect_key( $body, TaxonomyValidator::defaults() );
	}

	/**
	 * A definition as the admin gets it, with the term count and whether the taxonomy is registered now.
	 *
	 * @param array<string,mixed> $def Definition.
	 * @return array<string,mixed>
	 */
	private function shape( array $def ): array {
		return $def + array(
			'source'     => 'nfields',
			'registered' => taxonomy_exists( (string) $def['key'] ),
			'terms'      => $this->termCount( (string) $def['key'] ),
		);
	}

	/**
	 * Taxonomies a theme or plugin registered (not WordPress, not stored here), read-only.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function codeTaxonomies(): array {
		$stored = array_keys( $this->taxonomies->all() );
		$out    = array();
		foreach ( get_taxonomies( array( '_builtin' => false ), 'objects' ) as $key => $object ) {
			if ( in_array( $key, $stored, true ) || ! $object->show_ui ) {
				continue;
			}
			$out[] = array(
				'key'          => (string) $key,
				'plural'       => (string) $object->label,
				'singular'     => (string) ( $object->labels->singular_name ?? $object->label ),
				'object_types' => array_values( array_map( 'strval', (array) $object->object_type ) ),
				'source'       => 'code',
				'active'       => true,
			);
		}
		return $out;
	}

	/**
	 * Post types a taxonomy can attach to: every registered type with an admin screen, WordPress or NF.
	 *
	 * @return array<int,array{key:string,label:string}>
	 */
	private function objectChoices(): array {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $key => $object ) {
			$out[] = array(
				'key'   => (string) $key,
				'label' => (string) $object->label,
			);
		}
		return $out;
	}

	/**
	 * Not found error.
	 *
	 * @return \WP_Error
	 */
	private function notFound(): \WP_Error {
		return new \WP_Error( 'nfields_taxonomy_not_found', __( 'Taxonomy not found.', 'normalized-fields' ), array( 'status' => 404 ) );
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

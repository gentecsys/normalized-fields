<?php
/**
 * `nfields/v1/admin/ai/*`: AI helpers for the admin. They answer and never save.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Ai\CollectionGenerator;
use NFields\Collections\CollectionRepository;
use NFields\Plugin;
use NFields\SchemaIO\SchemaApplier;
use NFields\SchemaIO\SchemaReader;
use NFields\SchemaIO\StoredValueCounter;

/**
 * Administrators only. A POST here asks the model and checks the answer with the schema importer in dry-run mode;
 * nothing is written to NF tables.
 */
final class AdminAiController {

	/**
	 * Constructor.
	 *
	 * @param CollectionGenerator $generator Collection generator.
	 */
	public function __construct( private readonly CollectionGenerator $generator ) {}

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
			'/admin/ai/collection',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'collection' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
	}

	/**
	 * Whether the caller may manage collections.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * A collection from a prompt, or a changed one from a follow-up prompt.
	 *
	 * @param \WP_REST_Request $request Request: prompt, current (the collection being refined, optional).
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function collection( \WP_REST_Request $request ) {
		if ( ! Plugin::standalone() ) {
			return new \WP_Error( 'nfields_schema_acf', __( 'ACF still holds the collections. Switch to standalone first.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$body    = $request->get_json_params();
		$body    = is_array( $body ) ? $body : array();
		$prompt  = is_string( $body['prompt'] ?? null ) ? $body['prompt'] : '';
		$current = isset( $body['current'] ) && is_array( $body['current'] ) ? $body['current'] : null;
		$made    = $this->generator->generate( $prompt, $current );
		if ( $made instanceof \WP_Error ) {
			return $made;
		}
		$read = ( new SchemaReader() )->readData( array( $made['collection'] ) );
		$plan = array();
		$diff = array();
		if ( array() !== $read['collections'] ) {
			$applied = ( new SchemaApplier( new CollectionRepository(), new StoredValueCounter( nfields_db(), Plugin::fields() ) ) )->apply( $read['collections'], array(), 'update', true );
			if ( $applied instanceof \WP_Error ) {
				return $applied;
			}
			$plan = $applied['results'];
			$diff = $applied['diff'];
		}
		$response = new \WP_REST_Response(
			array(
				'ok'         => (bool) $read['ok'],
				'collection' => $made['collection'],
				'changes'    => $made['changes'],
				'errors'     => $read['errors'],
				'warnings'   => $read['warnings'],
				'plan'       => $plan,
				'diff'       => $diff,
				'saved'      => false,
			),
			200
		);
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}

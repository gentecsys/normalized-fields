<?php
/**
 * `nfields/v1/admin/definitions`: export and import post types, taxonomies and options pages as NF JSON.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Definitions\Bundle;
use NFields\Definitions\CodeRegistrations;
use NFields\Definitions\PhpExporter;
use NFields\Definitions\TakeOver;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators only. An import is previewed first; every write goes through the registries' own validators.
 */
final class AdminDefinitionsController {

	/**
	 * Constructor.
	 *
	 * @param Bundle                 $bundle Export and import service.
	 * @param CodeRegistrations|null $code     Items registered in code.
	 * @param TakeOver|null          $takeOver Finds ACF, CPT UI and code registrations to take over.
	 */
	public function __construct( private readonly Bundle $bundle, private readonly ?CodeRegistrations $code = null, private readonly ?TakeOver $takeOver = null ) {}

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
			'/admin/definitions/export/php'     => 'exportPhp',
			'/admin/definitions/import/preview' => 'preview',
			'/admin/definitions/import'         => 'import',
			'/admin/definitions/move-to-code'   => 'moveToCode',
			'/admin/definitions/take-back'      => 'takeBack',
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/definitions/code',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'codeStatus' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/definitions/take-over',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'takeOverCandidates' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		$routes['/admin/definitions/take-over/preview'] = 'takeOverPreview';
		$routes['/admin/definitions/take-over']         = 'takeOverImport';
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
		return $this->respond( $this->bundle->export( $this->selection( $request ) ) );
	}

	/**
	 * Export the chosen definitions as PHP for a theme.
	 *
	 * @param \WP_REST_Request $request Body: `selection`, `text_domain` (default: this site's theme), `function`.
	 * @return \WP_REST_Response
	 */
	public function exportPhp( \WP_REST_Request $request ): \WP_REST_Response {
		$domain = PhpExporter::clean( (string) $request->get_param( 'text_domain' ), PhpExporter::clean( (string) get_stylesheet(), 'default' ) );
		$name   = PhpExporter::clean( (string) $request->get_param( 'function' ), 'nfields_registrations' );
		$bundle = $this->bundle->export( $this->selection( $request ) );
		$code   = ( new PhpExporter() )->emit( $bundle, $domain, $name );
		return $this->respond(
			array(
				'code'        => $code,
				'filename'    => basename( PhpExporter::TARGET ),
				'target'      => PhpExporter::TARGET,
				'text_domain' => $domain,
			)
		);
	}

	/**
	 * Export the chosen definitions as PHP and mark them as registered in code: NF stops registering them.
	 *
	 * @param \WP_REST_Request $request Body: `selection`, `text_domain`, `function`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function moveToCode( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( null === $this->code ) {
			return $this->unavailable();
		}
		$data  = $this->exportPhp( $request )->get_data();
		$moved = $this->code->mark( $this->selection( $request ), (string) ( $data['text_domain'] ?? '' ) );
		return $this->respond( $data + array( 'moved' => $moved ) );
	}

	/**
	 * Let NF register items again.
	 *
	 * @param \WP_REST_Request $request Body: `selection`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function takeBack( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( null === $this->code ) {
			return $this->unavailable();
		}
		return $this->respond( array( 'taken_back' => $this->code->takeBack( $this->selection( $request ) ) ) );
	}

	/**
	 * Marked items with their status and what changed since the export.
	 *
	 * @return \WP_REST_Response
	 */
	public function codeStatus(): \WP_REST_Response {
		return $this->respond( array( 'items' => null === $this->code ? array() : $this->code->report() ) );
	}

	/**
	 * What NF could take over: ACF post types and taxonomies, CPT UI settings and types registered in code.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function takeOverCandidates(): \WP_REST_Response|\WP_Error {
		if ( null === $this->takeOver ) {
			return $this->unavailable();
		}
		return $this->respond( array( 'items' => $this->takeOver->candidates()['items'] ) );
	}

	/**
	 * Say what taking over the selected items would do. The bundle is built on the server from what is registered.
	 *
	 * @param \WP_REST_Request $request Body: `selection`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function takeOverPreview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( null === $this->takeOver ) {
			return $this->unavailable();
		}
		$chosen = $this->takeOver->select( $this->selection( $request ) );
		$result = $this->bundle->preview( $chosen['bundle'], $chosen['take_over'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$sources = array();
		foreach ( $chosen['items'] as $item ) {
			$sources[ $item['kind'] . ':' . $item['key'] ] = array(
				'source' => $item['source'],
				'notes'  => $item['notes'],
			);
		}
		foreach ( $result['items'] as $i => $row ) {
			$result['items'][ $i ] += $sources[ $row['kind'] . ':' . $row['key'] ] ?? array();
		}
		return $this->respond( $result );
	}

	/**
	 * Take over the selected items. Nothing is written when any chosen item is not valid (status 422).
	 *
	 * @param \WP_REST_Request $request Body: `selection`, `choices`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function takeOverImport( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( null === $this->takeOver ) {
			return $this->unavailable();
		}
		$selection = $this->selection( $request );
		if ( array() === $selection ) {
			return new \WP_Error( 'nfields_selection_required', __( 'Choose what to take over.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$choices = $request->get_param( 'choices' );
		$chosen  = $this->takeOver->select( $selection );
		$result  = $this->bundle->apply( $chosen['bundle'], is_array( $choices ) ? $choices : array(), $chosen['take_over'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->respond( $result, array() === $result['errors'] ? 200 : 422 );
	}

	/**
	 * Error for a missing service.
	 *
	 * @return \WP_Error
	 */
	private function unavailable(): \WP_Error {
		return new \WP_Error( 'nfields_unavailable', __( 'Moving to code is not available.', 'normalized-fields' ), array( 'status' => 500 ) );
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
	 * The `selection` sent: kind => keys.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,string[]>
	 */
	private function selection( \WP_REST_Request $request ): array {
		$selection = array();
		$given     = $request->get_param( 'selection' );
		foreach ( is_array( $given ) ? $given : array() as $kind => $keys ) {
			if ( isset( Bundle::KINDS[ $kind ] ) ) {
				$selection[ (string) $kind ] = array_map( 'sanitize_key', array_filter( (array) $keys, 'is_string' ) );
			}
		}
		return $selection;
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

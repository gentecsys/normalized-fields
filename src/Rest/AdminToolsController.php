<?php
/**
 * `nf/v1/admin/tools/*`: scan, port and verify ACF data from the admin.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

use NF\Core\Jobs\JobRunner;
use NF\Install\Upgrader;
use NF\Migration\ScanReport;
use NF\Pivot\SlotSync;

/**
 * Starts and reports the same jobs as `wp nf port`. Administrators only.
 */
final class AdminToolsController {

	/**
	 * Port actions and the job each one starts.
	 */
	private const ACTIONS = array(
		'port'   => 'port_posts',
		'verify' => 'port_verify',
	);

	/**
	 * Constructor.
	 *
	 * @param JobRunner  $jobs  Job runner.
	 * @param ScanReport $scan  Scan report builder.
	 * @param SlotSync   $slots Assigns the slots of the ported post type.
	 */
	public function __construct( private readonly JobRunner $jobs, private readonly ScanReport $scan, private readonly SlotSync $slots = new SlotSync() ) {}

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
			'/admin/tools/scan',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'scan' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/tools/port',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'start' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/tools/jobs/(?P<id>[a-z0-9_-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'status' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
	}

	/**
	 * Whether the caller may use the tools.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * The dry-run report.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function scan() {
		if ( ! $this->scan->available() ) {
			return new \WP_Error( 'nf_acf_inactive', __( 'ACF (or Secure Custom Fields) is not active.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		return $this->respond( $this->scan->build() );
	}

	/**
	 * Start a port or verify job for one post type.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start( \WP_REST_Request $request ) {
		$body   = $request->get_json_params();
		$body   = is_array( $body ) ? $body : array();
		$action = is_string( $body['action'] ?? null ) ? sanitize_key( $body['action'] ) : '';
		$type   = is_string( $body['post_type'] ?? null ) ? sanitize_key( $body['post_type'] ) : '';
		if ( ! isset( self::ACTIONS[ $action ] ) ) {
			return new \WP_Error( 'nf_bad_action', __( 'The action must be port or verify.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( '' === $type || ! post_type_exists( $type ) ) {
			return new \WP_Error( 'nf_bad_post_type', __( 'Choose a registered post type.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( ! $this->scan->available() ) {
			return new \WP_Error( 'nf_acf_inactive', __( 'ACF (or Secure Custom Fields) is not active.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		if ( ! Upgrader::isCurrent() ) {
			return new \WP_Error( 'nf_rest_schema_outdated', __( 'The NF database needs updating first.', 'normalized-fields' ), array( 'status' => 503 ) );
		}
		if ( 'port' === $action ) {
			// Now, while an administrator asks: the job runs on cron, which may not assign slots.
			$this->slots->syncPostType( $type );
		}
		$id = $this->jobs->start( self::ACTIONS[ $action ], array( 'post_type' => $type ) );
		if ( '' === $id ) {
			return new \WP_Error( 'nf_job_not_started', __( 'The job could not be started.', 'normalized-fields' ), array( 'status' => 500 ) );
		}
		return $this->respond( array( 'id' => $id ), 202 );
	}

	/**
	 * Status and state of a job.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function status( \WP_REST_Request $request ) {
		$record = $this->jobs->record( sanitize_key( (string) $request['id'] ) );
		if ( null === $record || ! in_array( $record['key'], self::ACTIONS, true ) ) {
			return new \WP_Error( 'nf_job_not_found', __( 'No such job.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		// A job can end with an error of its own, such as ACF being switched off halfway.
		$error = (string) ( $record['state']['error'] ?? '' );
		return $this->respond(
			array(
				'id'     => sanitize_key( (string) $request['id'] ),
				'key'    => $record['key'],
				'args'   => $record['args'],
				'status' => $record['status'],
				'steps'  => $record['steps'],
				'state'  => $record['state'],
				'error'  => '' !== $error ? $error : (string) ( $record['error'] ?? '' ),
			)
		);
	}

	/**
	 * Build a private response.
	 *
	 * @param array<string,mixed> $data   Body.
	 * @param int                 $status HTTP status.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}

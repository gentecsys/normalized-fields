<?php
/**
 * `nfields/v1/admin/tools/*`: scan, port and verify ACF data from the admin.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Core\Jobs\JobRunner;
use NFields\Install\Upgrader;
use NFields\Migration\GroupPortJob;
use NFields\Migration\ScanReport;
use NFields\Compat\AdapterRegistry;
use NFields\Compat\IntegrationScanner;
use NFields\Migration\SwitchReport;
use NFields\Pivot\SlotSync;
use NFields\Plugin;

/**
 * Starts and reports the same jobs as `wp nfields port`. Administrators only.
 */
final class AdminToolsController {

	/**
	 * Port actions and the job each one starts.
	 */
	private const ACTIONS = array(
		'port'   => GroupPortJob::PORT,
		'verify' => GroupPortJob::VERIFY,
	);

	/**
	 * Constructor.
	 *
	 * @param JobRunner            $jobs      Job runner.
	 * @param ScanReport           $scan      Scan report builder.
	 * @param SlotSync             $slots     Assigns the slots of the ported field group.
	 * @param SwitchReport         $readiness What stands between a collection and standalone.
	 * @param AdapterRegistry|null $adapters  Adapter registry, for the integrations report.
	 */
	public function __construct( private readonly JobRunner $jobs, private readonly ScanReport $scan, private readonly SlotSync $slots = new SlotSync(), private readonly SwitchReport $readiness = new SwitchReport(), private readonly ?AdapterRegistry $adapters = null ) {}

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
			'/admin/tools/switch',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'switchState' ),
					'permission_callback' => array( $this, 'canManage' ),
					'args'                => array(
						'fresh' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'decide' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/tools/integrations',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'integrations' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'approveIntegrations' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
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
			return new \WP_Error( 'nfields_acf_inactive', __( 'ACF (or Secure Custom Fields) is not active.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		return $this->respond( $this->scan->build() );
	}

	/**
	 * Start a port or verify job for one ACF field group, or all of them.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start( \WP_REST_Request $request ) {
		$body   = $request->get_json_params();
		$body   = is_array( $body ) ? $body : array();
		$action = is_string( $body['action'] ?? null ) ? sanitize_key( $body['action'] ) : '';
		$group  = is_string( $body['group'] ?? null ) ? $body['group'] : ''; // Only compared with the groups; it may hold capitals.
		if ( ! isset( self::ACTIONS[ $action ] ) ) {
			return new \WP_Error( 'nfields_bad_action', __( 'The action must be port or verify.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( ! $this->scan->available() ) {
			return new \WP_Error( 'nfields_acf_inactive', __( 'ACF (or Secure Custom Fields) is not active.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		if ( ! Upgrader::isCurrent() ) {
			return new \WP_Error( 'nfields_rest_schema_outdated', __( 'The NF database needs updating first.', 'normalized-fields' ), array( 'status' => 503 ) );
		}
		if ( ! $this->scan->portable( $group ) ) {
			return new \WP_Error( 'nfields_bad_group', __( 'Choose an ACF field group that can be ported.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( 'port' === $action ) {
			// Now, while an administrator asks: the job runs on cron, which may not assign slots.
			$this->slots->syncGroup( $group );
		}
		$id = $this->jobs->start( self::ACTIONS[ $action ], array( 'group' => $group ) );
		if ( '' === $id ) {
			return new \WP_Error( 'nfields_job_not_started', __( 'The job could not be started.', 'normalized-fields' ), array( 'status' => 500 ) );
		}
		return $this->respond( array( 'id' => $id ), 202 );
	}

	/**
	 * Every collection with its stage, its flagged fields, their decisions and what keeps it from going standalone.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function switchState( \WP_REST_Request $request ) {
		if ( ! $this->scan->available() ) {
			return new \WP_Error( 'nfields_acf_inactive', __( 'ACF (or Secure Custom Fields) is not active.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$report = $this->readiness->build( 'GET' === $request->get_method() && (bool) $request['fresh'] );
		foreach ( $report['collections'] as &$collection ) {
			$collection['stage'] = Plugin::ownership()->stage( $collection['key'] )->value;
			foreach ( $collection['fields'] as &$field ) {
				$user                = $field['decided_by'] > 0 ? get_userdata( $field['decided_by'] ) : false;
				$field['decided_by'] = $user ? $user->display_name : '';
				$field['decided_at'] = $field['decided_at'] > 0 ? gmdate( 'c', $field['decided_at'] ) : '';
			}
			unset( $field );
		}
		unset( $collection );
		return $this->respond( $report );
	}

	/**
	 * Record a decision for a flagged field and return the new state.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function decide( \WP_REST_Request $request ) {
		if ( ! $this->scan->available() ) {
			return new \WP_Error( 'nfields_acf_inactive', __( 'ACF (or Secure Custom Fields) is not active.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$body     = $request->get_json_params();
		$key      = is_array( $body ) && is_string( $body['field_key'] ?? null ) ? $body['field_key'] : '';
		$decision = is_array( $body ) && is_string( $body['decision'] ?? null ) ? $body['decision'] : '';
		// The key is only compared with the flagged fields; it may hold capitals, so it is not cleaned.
		$done = $this->readiness->decide( $key, $decision, get_current_user_id() );
		if ( null === $done ) {
			return new \WP_Error( 'nfields_bad_field', __( 'That field does not need a decision.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( ! $done ) {
			return new \WP_Error( 'nfields_bad_decision', __( 'The decision must be mirror, adapter or unsupported.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		return $this->switchState( $request );
	}

	/**
	 * Active known plugins, the cover each needs and the suggested configuration. Changes nothing.
	 *
	 * @return \WP_REST_Response
	 */
	public function integrations() {
		$ids      = null === $this->adapters ? array() : $this->adapters->ids();
		$disabled = array_map( 'strval', (array) get_option( AdapterRegistry::DISABLED_OPTION, array() ) );
		$active   = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$sql = array();
		if ( $this->scan->available() ) {
			foreach ( $this->readiness->build()['collections'] as $collection ) {
				foreach ( $collection['fields'] as $field ) {
					if ( in_array( SwitchReport::SQL, $field['reasons'], true ) && '' === $field['decision'] ) {
						$sql[] = $field['key'];
					}
				}
			}
		}
		return $this->respond( IntegrationScanner::report( $active, $ids, $disabled, $sql ) );
	}

	/**
	 * The admin approves the suggestion: the adapters it names are switched on. Shim and mirror decisions stay with their own screens.
	 *
	 * @return \WP_REST_Response
	 */
	public function approveIntegrations() {
		$report   = $this->integrations()->get_data();
		$disabled = array_map( 'strval', (array) get_option( AdapterRegistry::DISABLED_OPTION, array() ) );
		update_option( AdapterRegistry::DISABLED_OPTION, IntegrationScanner::approve( $disabled, $report['suggested']['adapters_enable'] ), false );
		return $this->integrations();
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
			return new \WP_Error( 'nfields_job_not_found', __( 'No such job.', 'normalized-fields' ), array( 'status' => 404 ) );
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

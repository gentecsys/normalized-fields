<?php
/**
 * `nfields/v1/admin/backend`: read-only backend status, provider presets, wp-config snippet and a connection test.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use InvalidArgumentException;
use NFields\Backend\BackendStatus;
use NFields\Backend\ProviderPresets;
use NFields\Core\Jobs\JobRunner;
use NFields\Migration\Backend\BackendCopyJob;
use NFields\Migration\Backend\CopyGuard;
use NFields\Outbox\OutboxStore;
use NFields\Plugin;

/**
 * Nothing here writes: settings live in wp-config.php or the environment, never in the database. No response holds the
 * password or the connection string.
 */
final class AdminBackendController {

	/**
	 * Constructor.
	 *
	 * @param BackendStatus    $status Status service.
	 * @param JobRunner|null   $jobs   Job runner; null for the plugin's own.
	 * @param OutboxStore|null $outbox Outbox of queued PostgreSQL writes; null for the default.
	 */
	public function __construct( private readonly BackendStatus $status = new BackendStatus(), private readonly ?JobRunner $jobs = null, private readonly ?OutboxStore $outbox = null ) {}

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
			'/admin/backend',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'report' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/backend/snippet',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'snippet' ),
				'permission_callback' => array( $this, 'canManage' ),
				'args'                => array(
					'provider'    => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array_keys( ProviderPresets::all() ),
					),
					'host'        => array( 'type' => 'string' ),
					'port'        => array( 'type' => array( 'string', 'integer' ) ),
					'dbname'      => array( 'type' => 'string' ),
					'user'        => array( 'type' => 'string' ),
					'sslrootcert' => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/backend/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'test' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		$this->registerCopyRoutes();
	}

	/**
	 * Register the copy routes.
	 *
	 * @return void
	 */
	private function registerCopyRoutes(): void {
		$ns = CollectionsController::NAMESPACE;
		register_rest_route(
			$ns,
			'/admin/backend/copy',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'copyReadiness' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'copyStart' ),
					'permission_callback' => array( $this, 'canManage' ),
					'args'                => array(
						'direction' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( BackendCopyJob::FROM_MYSQL, BackendCopyJob::TO_MYSQL ),
						),
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/backend/copy/(?P<direction>from-mysql|to-mysql)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'copyProgress' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
	}

	/**
	 * Administrators only.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		// The settings live in wp-config.php or the server environment and serve every site of a network, so on
		// multisite only a network admin sees them or tests the connection.
		return current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' );
	}

	/**
	 * Status and presets.
	 *
	 * @return \WP_REST_Response
	 */
	public function report(): \WP_REST_Response {
		return $this->respond(
			array(
				'status'    => $this->status->report(),
				'providers' => ProviderPresets::all(),
			)
		);
	}

	/**
	 * A wp-config.php snippet for a provider.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function snippet( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$values = array();
		foreach ( array( 'host', 'port', 'dbname', 'user', 'sslrootcert' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_int( $value ) ) {
				$value = (string) $value;
			}
			if ( is_string( $value ) ) {
				$values[ $key ] = sanitize_text_field( $value );
			}
		}
		try {
			$snippet = ProviderPresets::snippet( sanitize_key( (string) $request->get_param( 'provider' ) ), $values );
		} catch ( InvalidArgumentException ) {
			return new \WP_Error( 'nfields_invalid_backend_setting', __( 'A value is not allowed in the snippet: no spaces, quotes, semicolons, backslashes or $ signs, and the port must be 1 to 65535.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		return $this->respond( array( 'snippet' => $snippet ) );
	}

	/**
	 * Try the connection once.
	 *
	 * @return \WP_REST_Response
	 */
	public function test(): \WP_REST_Response {
		return $this->respond( $this->status->test() );
	}

	/**
	 * What a copy needs and what the last copy of each direction did.
	 *
	 * @return \WP_REST_Response
	 */
	public function copyReadiness(): \WP_REST_Response {
		return $this->respond(
			array(
				'configured' => null !== Plugin::copyBackends( BackendCopyJob::FROM_MYSQL ),
				'paused'     => CopyGuard::writesPaused(),
				'outbox'     => ( $this->outbox ?? new OutboxStore() )->count(),
				'multisite'  => is_multisite(),
				'copies'     => array(
					BackendCopyJob::FROM_MYSQL => $this->describe( BackendCopyJob::FROM_MYSQL ),
					BackendCopyJob::TO_MYSQL   => $this->describe( BackendCopyJob::TO_MYSQL ),
				),
			)
		);
	}

	/**
	 * Start a copy of this site's NF tables (the same job as `wp nfields backend copy`).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function copyStart( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$direction = BackendCopyJob::TO_MYSQL === $request->get_param( 'direction' ) ? BackendCopyJob::TO_MYSQL : BackendCopyJob::FROM_MYSQL;
		if ( null === Plugin::copyBackends( $direction ) ) {
			return new \WP_Error( 'nfields_copy_refused', CopyGuard::message( 'pgsql_not_configured' ), array( 'status' => 409 ) );
		}
		if ( ! CopyGuard::writesPaused() ) {
			return new \WP_Error( 'nfields_copy_refused', __( 'Writes are not paused. Stop traffic at the web server and define NFIELDS_WRITES_PAUSED as true in wp-config.php. Maintenance mode also stops this screen and WP-Cron.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		if ( ( $this->outbox ?? new OutboxStore() )->count() > 0 ) {
			return new \WP_Error( 'nfields_copy_refused', CopyGuard::message( CopyGuard::OUTBOX_FILLED ), array( 'status' => 409 ) );
		}
		$id = $this->runner()->start( 'backend_copy', $this->args( $direction ) );
		if ( '' === $id ) {
			return new \WP_Error( 'nfields_copy_refused', __( 'The NF schema is behind. Update the NF database first.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		return $this->respond( $this->describe( $direction ) );
	}

	/**
	 * Progress of the last copy in one direction.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function copyProgress( \WP_REST_Request $request ): \WP_REST_Response {
		$direction = BackendCopyJob::TO_MYSQL === $request['direction'] ? BackendCopyJob::TO_MYSQL : BackendCopyJob::FROM_MYSQL;
		return $this->respond( $this->describe( $direction ) );
	}

	/**
	 * Job arguments; the same as the WP-CLI command uses, so both follow one job.
	 *
	 * @param string $direction Direction.
	 * @return array<string,mixed>
	 */
	private function args( string $direction ): array {
		return array(
			'direction' => $direction,
			'chunk'     => BackendCopyJob::CHUNK,
		);
	}

	/**
	 * The job runner.
	 *
	 * @return JobRunner
	 */
	private function runner(): JobRunner {
		return $this->jobs ?? Plugin::jobs();
	}

	/**
	 * A plain description of the last copy in a direction, or null when none ran.
	 *
	 * @param string $direction Direction.
	 * @return array<string,mixed>|null
	 */
	private function describe( string $direction ): ?array {
		$runner = $this->runner();
		$record = $runner->record( JobRunner::idFor( 'backend_copy', $this->args( $direction ) ) );
		if ( null === $record ) {
			return null;
		}
		$state  = $record['state'];
		$total  = count( BackendCopyJob::tables() );
		$phase  = (string) ( $state['phase'] ?? 'copy' );
		$error  = (string) ( $state['error'] ?? '' );
		$failed = 'failed' === $record['status'];
		if ( '' === $error && $failed ) {
			$error = (string) ( $record['error'] ?? '' );
		}
		$rows = 0;
		foreach ( (array) ( $state['copied'] ?? array() ) as $count ) {
			$rows += absint( $count );
		}
		$mismatches = absint( $state['mismatches'] ?? 0 );
		$done       = 'done' === $record['status'];
		return array(
			'status'     => $record['status'],
			'phase'      => $phase,
			'table'      => $done ? $total : absint( $state['table'] ?? 0 ),
			'tables'     => $total,
			'rows'       => $rows,
			'mismatches' => $mismatches,
			'list'       => array_map( 'sanitize_text_field', array_map( 'strval', array_slice( (array) ( $state['list'] ?? array() ), 0, BackendCopyJob::MAX_LIST ) ) ),
			'error'      => '' === $error ? '' : ( CopyGuard::NOT_PAUSED === $error ? __( 'Writes are not paused. Stop traffic at the web server and define NFIELDS_WRITES_PAUSED as true in wp-config.php.', 'normalized-fields' ) : CopyGuard::message( $error ) ),
			'ok'         => $done && '' === $error && 0 === $mismatches,
			'started'    => $record['started'],
			'updated'    => $record['updated'],
		);
	}

	/**
	 * Private, uncached response.
	 *
	 * @param array<string,mixed>|null $data Body.
	 * @return \WP_REST_Response
	 */
	private function respond( ?array $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}

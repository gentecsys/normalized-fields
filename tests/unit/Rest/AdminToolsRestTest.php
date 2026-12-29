<?php
/**
 * `nfields/v1/admin/tools/*`: scan, port and verify routes.
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Core\Jobs\JobInterface;
use NFields\Core\Jobs\JobRunner;
use NFields\Install\Upgrader;
use NFields\Migration\AcfSource;
use NFields\Migration\ScanReport;
use NFields\Rest\AdminToolsController;

/**
 * Routes with a stub ACF source and a stub job.
 */
class AdminToolsRestTest extends WP_UnitTestCase {

	/**
	 * Job runner behind the routes.
	 *
	 * @var JobRunner
	 */
	private JobRunner $jobs;

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Register the routes with stubs and sign in as an administrator.
	 *
	 * @param bool   $acf        Whether the stub ACF source is available.
	 * @param bool   $standalone Whether NF serves the ACF API itself.
	 * @param string $error      Error the stub job ends with.
	 * @return WP_REST_Server
	 */
	private function server( bool $acf = true, bool $standalone = false, string $error = '' ): WP_REST_Server {
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		foreach ( $GLOBALS['wp_filter']['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AdminToolsController ) {
					remove_action( 'rest_api_init', $callback['function'], $priority );
				}
			}
		}
		$source     = new class( $acf ) extends AcfSource {
			/**
			 * Constructor.
			 *
			 * @param bool $on Available.
			 */
			public function __construct( private bool $on ) {}

			/**
			 * Available.
			 *
			 * @return bool
			 */
			public function available(): bool {
				return $this->on;
			}

			/**
			 * One simple group.
			 *
			 * @return array<int,array<string,mixed>>
			 */
			public function groups(): array {
				return array( array( 'key' => 'group_t', 'title' => 'T', 'fields' => array( array( 'key' => 'field_t', 'name' => 't', 'label' => 'T', 'type' => 'text' ) ) ) );
			}
		};
		$job        = new class( $error ) implements JobInterface {
			/**
			 * Constructor.
			 *
			 * @param string $error Error to end with.
			 */
			public function __construct( private string $error ) {}

			/**
			 * Key.
			 *
			 * @return string
			 */
			public function key(): string {
				return 'port_group';
			}

			/**
			 * Init.
			 *
			 * @param array<string,mixed> $args Args.
			 * @return array<string,mixed>
			 */
			public function init( array $args ): array {
				return $args;
			}

			/**
			 * Step.
			 *
			 * @param array<string,mixed> $state State.
			 * @return array<string,mixed>
			 */
			public function step( array $state ): array {
				return array( 'done' => true, 'error' => $this->error ) + $state;
			}
		};
		$this->jobs = new JobRunner( array( 'port_group' => $job ) );
		( new AdminToolsController( $this->jobs, new ScanReport( $source, $standalone ) ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		return rest_get_server();
	}

	/**
	 * Send a JSON request.
	 *
	 * @param WP_REST_Server      $server Server.
	 * @param string              $method Method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $body   Body.
	 * @return WP_REST_Response
	 */
	private function send( WP_REST_Server $server, string $method, string $route, array $body = array() ): WP_REST_Response {
		$req = new WP_REST_Request( $method, $route );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( (string) wp_json_encode( $body ) );
		return $server->dispatch( $req );
	}

	/**
	 * Only administrators may use the routes.
	 */
	public function test_refuses_non_admins(): void {
		$server = $this->server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->send( $server, 'GET', '/nfields/v1/admin/tools/scan' )->get_status() );
		$this->assertSame( 403, $this->send( $server, 'POST', '/nfields/v1/admin/tools/port', array( 'action' => 'port', 'group' => 'group_t' ) )->get_status() );
		$this->assertSame( 403, $this->send( $server, 'GET', '/nfields/v1/admin/tools/jobs/port_group-abc' )->get_status() );
	}

	/**
	 * The scan returns the report and is never cached.
	 */
	public function test_scan_returns_report(): void {
		$res = $this->send( $this->server(), 'GET', '/nfields/v1/admin/tools/scan' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertArrayHasKey( 'collections', $res->get_data() );
		$this->assertArrayHasKey( 'offtype', $res->get_data() );
		$this->assertSame( 'private, no-store', $res->get_headers()['Cache-Control'] );
	}

	/**
	 * Without ACF the scan and the start are refused with a clear error.
	 */
	public function test_refused_without_acf(): void {
		$server = $this->server( false );
		$this->assertSame( 409, $this->send( $server, 'GET', '/nfields/v1/admin/tools/scan' )->get_status() );
		$res = $this->send( $server, 'POST', '/nfields/v1/admin/tools/port', array( 'action' => 'port', 'group' => 'group_t' ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'nfields_acf_inactive', $res->get_data()['code'] );
	}

	/**
	 * NF's own ACF functions are not ACF: a verify would compare NF with itself.
	 */
	public function test_refused_when_nfields_is_standalone(): void {
		$server = $this->server( true, true );
		$this->assertSame( 409, $this->send( $server, 'GET', '/nfields/v1/admin/tools/scan' )->get_status() );
		$this->assertSame( 409, $this->send( $server, 'POST', '/nfields/v1/admin/tools/port', array( 'action' => 'verify', 'group' => 'group_t' ) )->get_status() );
	}

	/**
	 * Nothing starts while the schema is behind.
	 */
	public function test_refused_while_schema_is_behind(): void {
		$server = $this->server();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION - 1 );
		$res = $this->send( $server, 'POST', '/nfields/v1/admin/tools/port', array( 'action' => 'port', 'group' => 'group_t' ) );
		$this->assertSame( 503, $res->get_status() );
		$this->assertSame( 'nfields_rest_schema_outdated', $res->get_data()['code'] );
	}

	/**
	 * An error a job ends with is reported, although the job itself is done.
	 */
	public function test_status_reports_the_jobs_own_error(): void {
		$server = $this->server( true, false, 'acf_unavailable' );
		$id     = $this->send( $server, 'POST', '/nfields/v1/admin/tools/port', array( 'action' => 'port', 'group' => 'group_t' ) )->get_data()['id'];
		$this->jobs->run( $id );
		$data = $this->send( $server, 'GET', '/nfields/v1/admin/tools/jobs/' . $id )->get_data();
		$this->assertSame( array( 'done', 'acf_unavailable' ), array( $data['status'], $data['error'] ) );
	}

	/**
	 * Bad input is refused.
	 */
	public function test_start_validates_input(): void {
		$server = $this->server();
		$this->assertSame( 400, $this->send( $server, 'POST', '/nfields/v1/admin/tools/port', array( 'action' => 'drop', 'group' => 'group_t' ) )->get_status() );
		$this->assertSame( 400, $this->send( $server, 'POST', '/nfields/v1/admin/tools/port', array( 'action' => 'port', 'group' => 'group_gone' ) )->get_status() );
		$this->assertSame( 400, $this->send( $server, 'POST', '/nfields/v1/admin/tools/port', array( 'action' => array( 'port' ), 'group' => array( 'group_t' ) ) )->get_status() );
	}

	/**
	 * A started job can be read back; other job types and unknown ids are not exposed.
	 */
	public function test_start_then_status(): void {
		$server = $this->server();
		$res    = $this->send( $server, 'POST', '/nfields/v1/admin/tools/port', array( 'action' => 'port', 'group' => 'group_t' ) );
		$this->assertSame( 202, $res->get_status() );
		$id = $res->get_data()['id'];
		$st = $this->send( $server, 'GET', '/nfields/v1/admin/tools/jobs/' . $id );
		$this->assertSame( 200, $st->get_status() );
		$this->assertSame( 'queued', $st->get_data()['status'] );
		$this->assertSame( 'port_group', $st->get_data()['key'] );
		$this->assertSame( 404, $this->send( $server, 'GET', '/nfields/v1/admin/tools/jobs/nope-123' )->get_status() );
	}
}

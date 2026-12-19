<?php
/**
 * `nf/v1/admin/tools/*`: scan, port and verify routes (WP 4.4a).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NF\Core\Jobs\JobInterface;
use NF\Core\Jobs\JobRunner;
use NF\Migration\AcfSource;
use NF\Migration\ScanReport;
use NF\Rest\AdminToolsController;

/**
 * Routes with a stub ACF source and a stub job.
 */
class AdminToolsRestTest extends WP_UnitTestCase {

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
	 * @param bool $acf Whether the stub ACF source is available.
	 * @return WP_REST_Server
	 */
	private function server( bool $acf = true ): WP_REST_Server {
		foreach ( $GLOBALS['wp_filter']['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AdminToolsController ) {
					remove_action( 'rest_api_init', $callback['function'], $priority );
				}
			}
		}
		$source = new class( $acf ) extends AcfSource {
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
		$job    = new class() implements JobInterface {
			/**
			 * Key.
			 *
			 * @return string
			 */
			public function key(): string {
				return 'port_posts';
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
				return $state + array( 'done' => true );
			}
		};
		( new AdminToolsController( new JobRunner( array( 'port_posts' => $job ) ), new ScanReport( $source ) ) )->register();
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
		$this->assertSame( 403, $this->send( $server, 'GET', '/nf/v1/admin/tools/scan' )->get_status() );
		$this->assertSame( 403, $this->send( $server, 'POST', '/nf/v1/admin/tools/port', array( 'action' => 'port', 'post_type' => 'post' ) )->get_status() );
		$this->assertSame( 403, $this->send( $server, 'GET', '/nf/v1/admin/tools/jobs/port_posts-abc' )->get_status() );
	}

	/**
	 * The scan returns the report and is never cached.
	 */
	public function test_scan_returns_report(): void {
		$res = $this->send( $this->server(), 'GET', '/nf/v1/admin/tools/scan' );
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
		$this->assertSame( 409, $this->send( $server, 'GET', '/nf/v1/admin/tools/scan' )->get_status() );
		$res = $this->send( $server, 'POST', '/nf/v1/admin/tools/port', array( 'action' => 'port', 'post_type' => 'post' ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'nf_acf_inactive', $res->get_data()['code'] );
	}

	/**
	 * Bad input is refused.
	 */
	public function test_start_validates_input(): void {
		$server = $this->server();
		$this->assertSame( 400, $this->send( $server, 'POST', '/nf/v1/admin/tools/port', array( 'action' => 'drop', 'post_type' => 'post' ) )->get_status() );
		$this->assertSame( 400, $this->send( $server, 'POST', '/nf/v1/admin/tools/port', array( 'action' => 'port', 'post_type' => 'no_such_type' ) )->get_status() );
	}

	/**
	 * A started job can be read back; other job types and unknown ids are not exposed.
	 */
	public function test_start_then_status(): void {
		$server = $this->server();
		$res    = $this->send( $server, 'POST', '/nf/v1/admin/tools/port', array( 'action' => 'port', 'post_type' => 'post' ) );
		$this->assertSame( 202, $res->get_status() );
		$id = $res->get_data()['id'];
		$st = $this->send( $server, 'GET', '/nf/v1/admin/tools/jobs/' . $id );
		$this->assertSame( 200, $st->get_status() );
		$this->assertSame( 'queued', $st->get_data()['status'] );
		$this->assertSame( 'port_posts', $st->get_data()['key'] );
		$this->assertSame( 404, $this->send( $server, 'GET', '/nf/v1/admin/tools/jobs/nope-123' )->get_status() );
	}
}

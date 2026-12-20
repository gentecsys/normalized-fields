<?php
/**
 * `nf/v1/admin/health`.
 *
 * @package NF
 */

use NF\Install\Upgrader;
use NF\Rest\AdminHealthController;

/**
 * The Health tab's route.
 */
class AdminHealthRestTest extends WP_UnitTestCase {

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		delete_option( 'nf_job_port_group-abc123' );
		delete_option( 'nf_job_port_group-abc123_lock' );
		parent::tear_down();
	}

	/**
	 * Send the request as a user of the role.
	 *
	 * @param string $role Role, or '' for a visitor.
	 * @return WP_REST_Response
	 */
	private function get( string $role ): WP_REST_Response {
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		foreach ( $GLOBALS['wp_filter']['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AdminHealthController ) {
					remove_action( 'rest_api_init', $callback['function'], $priority );
				}
			}
		}
		( new AdminHealthController() )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/nf/v1/admin/health' ) );
	}

	/**
	 * Only administrators read it.
	 */
	public function test_requires_administrator(): void {
		$this->assertSame( 401, $this->get( '' )->get_status() );
		$this->assertSame( 403, $this->get( 'editor' )->get_status() );
	}

	/**
	 * Schema, cache and slot sections.
	 */
	public function test_reports_schema_cache_and_slots(): void {
		$response = $this->get( 'administrator' );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'no-store', (string) $response->get_headers()['Cache-Control'] );
		$this->assertTrue( $data['schema']['up_to_date'] );
		$this->assertSame( Upgrader::SCHEMA_VERSION, $data['schema']['installed'] );
		$this->assertSame( Upgrader::SCHEMA_VERSION, $data['schema']['current'] );
		$this->assertIsBool( $data['cache']['counters'] );
		$this->assertSame( 2, $data['slots']['count']['size'] );
		$this->assertSame( 4, $data['slots']['list']['size'] );
		$this->assertSame( 2, $data['slots']['list']['share'] );
	}

	/**
	 * Jobs are listed without their locks, newest first, with their error.
	 */
	public function test_lists_jobs_without_locks(): void {
		update_option(
			'nf_job_port_group-abc123',
			array(
				'key'     => 'port_group',
				'args'    => array(),
				'state'   => array( 'error' => 'acf_unavailable' ),
				'status'  => 'failed',
				'steps'   => 3,
				'started' => 100,
				'updated' => 200,
			),
			false
		);
		update_option( 'nf_job_port_group-abc123_lock', (string) time(), false );
		$jobs = $this->get( 'administrator' )->get_data()['jobs'];
		$ids  = wp_list_pluck( $jobs, 'id' );
		$this->assertContains( 'port_group-abc123', $ids );
		$this->assertNotContains( 'port_group-abc123_lock', $ids );
		$job = $jobs[ array_search( 'port_group-abc123', $ids, true ) ];
		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'acf_unavailable', $job['error'] );
	}

	/**
	 * A behind schema is reported.
	 */
	public function test_reports_a_schema_that_is_behind(): void {
		$this->get( 'administrator' );
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION - 1 );
		$data = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/nf/v1/admin/health' ) )->get_data();
		$this->assertFalse( $data['schema']['up_to_date'] );
		$this->assertSame( Upgrader::SCHEMA_VERSION - 1, $data['schema']['installed'] );
	}
}

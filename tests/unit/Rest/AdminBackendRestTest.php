<?php
/**
 * `nfields/v1/admin/backend`.
 *
 * @package NF
 */

/**
 * Permissions, the snippet route and the test route.
 */
class AdminBackendRestTest extends WP_UnitTestCase {

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Dispatch as a user of the role.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Route.
	 * @param string               $role   Role, or '' for a visitor.
	 * @param array<string,string> $params Body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $path, string $role, array $params = array() ): WP_REST_Response {
		$GLOBALS['wp_rest_server'] = null;
		$user                      = '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) );
		if ( $user && 'administrator' === $role && is_multisite() ) {
			grant_super_admin( $user ); // On a network these routes are for network admins.
		}
		wp_set_current_user( $user );
		$request = new WP_REST_Request( $method, '/nfields/v1/admin/backend' . $path );
		$request->set_body_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Administrators only, on every route.
	 */
	public function test_requires_administrator(): void {
		foreach ( array( array( 'GET', '', array() ), array( 'POST', '/test', array() ), array( 'POST', '/snippet', array( 'provider' => 'neon' ) ) ) as $route ) {
			$this->assertSame( 401, $this->call( $route[0], $route[1], '', $route[2] )->get_status() );
			$this->assertSame( 403, $this->call( $route[0], $route[1], 'editor', $route[2] )->get_status() );
		}
	}

	/**
	 * On a network the settings serve every site, so a site administrator is refused and a super admin allowed.
	 */
	public function test_network_admin_only_on_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( array( 'GET', '' ), array( 'POST', '/test' ) ) as $route ) {
			$this->assertSame( 403, rest_get_server()->dispatch( new WP_REST_Request( $route[0], '/nfields/v1/admin/backend' . $route[1] ) )->get_status(), 'Site administrator on ' . $route[1] );
		}
		$this->assertSame( 200, $this->call( 'GET', '', 'administrator' )->get_status(), 'Network admin' );
	}

	/**
	 * Status and providers, private and uncached, with no secrets.
	 */
	public function test_report(): void {
		$response = $this->call( 'GET', '', 'administrator' );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'no-store', (string) $response->get_headers()['Cache-Control'] );
		$this->assertArrayHasKey( 'backend', $data['status'] );
		$this->assertArrayHasKey( 'neon', $data['providers'] );
		$this->assertNull( $data['status']['settings']['password']['value'] );
	}

	/**
	 * A snippet, and a 400 for an unsafe value.
	 */
	public function test_snippet(): void {
		$ok = $this->call( 'POST', '/snippet', 'administrator', array( 'provider' => 'neon' ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertStringContainsString( 'NFIELDS_PGSQL_HOST', $ok->get_data()['snippet'] );
		$bad = $this->call(
			'POST',
			'/snippet',
			'administrator',
			array(
				'provider' => 'neon',
				'host'     => "x');evil();//",
			)
		);
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/snippet', 'administrator', array( 'provider' => 'nope' ) )->get_status() );
	}

	/**
	 * The test route answers on MySQL without connecting anywhere.
	 */
	public function test_connection_test(): void {
		$response = $this->call( 'POST', '/test', 'administrator' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'ok', $response->get_data() );
	}

	/**
	 * The copy routes are for administrators only.
	 */
	public function test_copy_routes_require_administrator(): void {
		foreach ( array( array( 'GET', '/copy', array() ), array( 'POST', '/copy', array( 'direction' => 'from-mysql' ) ), array( 'GET', '/copy/to-mysql', array() ) ) as $route ) {
			$this->assertSame( 401, $this->call( $route[0], $route[1], '', $route[2] )->get_status() );
			$this->assertSame( 403, $this->call( $route[0], $route[1], 'editor', $route[2] )->get_status() );
		}
	}

	/**
	 * Readiness reports the pause, the outbox and both directions, with no secret.
	 */
	public function test_copy_readiness_shape(): void {
		$data = $this->call( 'GET', '/copy', 'administrator' )->get_data();
		foreach ( array( 'configured', 'paused', 'outbox', 'multisite', 'copies' ) as $key ) {
			$this->assertArrayHasKey( $key, $data );
		}
		$this->assertArrayHasKey( 'from-mysql', $data['copies'] );
		$this->assertArrayHasKey( 'to-mysql', $data['copies'] );
		$this->assertStringNotContainsStringIgnoringCase( 'password', (string) wp_json_encode( $data ) );
	}

	/**
	 * Without PostgreSQL settings a copy is refused, and an unknown direction is a 400.
	 */
	public function test_copy_start_refused_without_postgresql(): void {
		if ( \NFields\Backend\BackendFactory::isPgsql() ) {
			$this->markTestSkipped( 'MySQL-only check.' );
		}
		$response = $this->call( 'POST', '/copy', 'administrator', array( 'direction' => 'from-mysql' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'nfields_copy_refused', $response->get_data()['code'] );
		$this->assertSame( 400, $this->call( 'POST', '/copy', 'administrator', array( 'direction' => 'sideways' ) )->get_status() );
	}

	/**
	 * A queued copy (from the CLI or this screen) is described the same way.
	 */
	public function test_copy_progress_describes_the_job(): void {
		$this->assertNull( $this->call( 'GET', '/copy/from-mysql', 'administrator' )->get_data() );
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION ); // A job starts only on a current schema.
		$id = \NFields\Plugin::jobs()->start(
			'backend_copy',
			array(
				'direction' => 'from-mysql',
				'chunk'     => \NFields\Migration\Backend\BackendCopyJob::CHUNK,
			)
		);
		$this->assertNotSame( '', $id );
		$data = $this->call( 'GET', '/copy/from-mysql', 'administrator' )->get_data();
		$this->assertSame( 'queued', $data['status'] );
		$this->assertSame( 'copy', $data['phase'] );
		$this->assertSame( 0, $data['mismatches'] );
		$this->assertFalse( $data['ok'] );
		delete_option( \NFields\Core\Jobs\JobRunner::OPTION_PREFIX . $id );
	}

	/**
	 * Seed a copy job record and read it through the route code.
	 *
	 * @param array<string,mixed> $record Fields to override.
	 * @return array<string,mixed>
	 */
	private function describe_seeded( array $record ): array {
		$args = array(
			'direction' => 'to-mysql',
			'chunk'     => \NFields\Migration\Backend\BackendCopyJob::CHUNK,
		);
		$id   = \NFields\Core\Jobs\JobRunner::idFor( 'backend_copy', $args );
		update_option(
			\NFields\Core\Jobs\JobRunner::OPTION_PREFIX . $id,
			array_replace(
				array(
					'key'     => 'backend_copy',
					'args'    => $args,
					'state'   => array(),
					'status'  => 'done',
					'steps'   => 3,
					'started' => 1,
					'updated' => 2,
				),
				$record
			)
		);
		$controller = new \NFields\Rest\AdminBackendController();
		$request    = new WP_REST_Request( 'GET', '/nfields/v1/admin/backend/copy/to-mysql' );
		$request->set_url_params( array( 'direction' => 'to-mysql' ) );
		$data = $controller->copyProgress( $request )->get_data();
		delete_option( \NFields\Core\Jobs\JobRunner::OPTION_PREFIX . $id );
		return $data;
	}

	/**
	 * Done with no mismatches is ok; mismatches or an error are not.
	 */
	public function test_copy_description_maps_state(): void {
		$clean = $this->describe_seeded(
			array(
				'state' => array(
					'copied'     => array(
						'a' => 3,
						'b' => 4,
					),
					'mismatches' => 0,
					'error'      => '',
				),
			)
		);
		$this->assertTrue( $clean['ok'] );
		$this->assertSame( 7, $clean['rows'] );
		$this->assertSame( count( \NFields\Migration\Backend\BackendCopyJob::tables() ), $clean['table'] );

		$bad = $this->describe_seeded(
			array(
				'state' => array(
					'mismatches' => 2,
					'list'       => array( 'nfields_pivot: differs 1' ),
				),
			)
		);
		$this->assertFalse( $bad['ok'] );
		$this->assertSame( 2, $bad['mismatches'] );
		$this->assertSame( array( 'nfields_pivot: differs 1' ), $bad['list'] );

		$stopped = $this->describe_seeded( array( 'state' => array( 'error' => 'target_not_empty' ) ) );
		$this->assertFalse( $stopped['ok'] );
		$this->assertStringContainsString( 'empty target', $stopped['error'] );

		$failed = $this->describe_seeded(
			array(
				'status' => 'failed',
				'error'  => 'boom',
			)
		);
		$this->assertFalse( $failed['ok'] );
		$this->assertSame( 'boom', $failed['error'] );
	}
}

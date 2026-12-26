<?php
/**
 * `nf/v1/admin/backend`.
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
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
		$request = new WP_REST_Request( $method, '/nf/v1/admin/backend' . $path );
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
		$this->assertStringContainsString( 'NF_PGSQL_HOST', $ok->get_data()['snippet'] );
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
}

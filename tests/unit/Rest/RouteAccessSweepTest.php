<?php
/**
 * Access sweep over every registered `nf/v1` route.
 *
 * @package NF
 */

/**
 * Every route outside the public list refuses visitors and subscribers.
 */
class RouteAccessSweepTest extends WP_UnitTestCase {

	/**
	 * Routes that visitors may read (matched by regex against the route).
	 *
	 * @var string[]
	 */
	private const PUBLIC_READS = array(
		'#^/nf/v1/collections(/.*)?$#',
		'#^/nf/v1/query/#',
		'#^/nf/v1/facets/#',
		'#^/nf/v1/\(\?P<type>[^/]+/\(\?P<id>[^/]+/fields$#',
	);

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Whether a visitor may use the method on the route.
	 *
	 * @param string $route  Route pattern.
	 * @param string $method HTTP method.
	 * @return bool
	 */
	private function is_public( string $route, string $method ): bool {
		if ( 'GET' !== $method ) {
			return false;
		}
		foreach ( self::PUBLIC_READS as $pattern ) {
			if ( 1 === preg_match( $pattern, $route ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Admin and write routes answer 401 or 403 to a visitor and a subscriber.
	 */
	public function test_non_public_routes_refuse_low_privilege_users(): void {
		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();
		$subscriber                = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$checked                   = 0;
		$leaks                     = array();

		foreach ( array_keys( $server->get_routes( 'nf/v1' ) ) as $route ) {
			$url = preg_replace( '#\(\?P<[^>]+>[^)]*\)#', '1', $route );
			foreach ( array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ) as $method ) {
				if ( $this->is_public( $route, $method ) ) {
					continue;
				}
				$registered = false;
				foreach ( $server->get_routes( 'nf/v1' )[ $route ] as $handler ) {
					if ( ! empty( $handler['methods'][ $method ] ) ) {
						$registered = true;
					}
				}
				if ( ! $registered ) {
					continue;
				}
				foreach ( array( 0, $subscriber ) as $user ) {
					wp_set_current_user( $user );
					$status = $server->dispatch( new WP_REST_Request( $method, $url ) )->get_status();
					++$checked;
					// Object routes resolve the target first; a missing target is a 404 that reveals nothing.
					$allowed = str_contains( $route, '(?P<type>' ) ? array( 401, 403, 404 ) : array( 401, 403 );
					if ( ! in_array( $status, $allowed, true ) ) {
						$leaks[] = sprintf( '%s %s as user %d: %d', $method, $route, $user, $status );
					}
				}
			}
		}

		$this->assertGreaterThan( 50, $checked, 'The sweep should cover the admin routes.' );
		$this->assertSame( array(), $leaks );
	}
}

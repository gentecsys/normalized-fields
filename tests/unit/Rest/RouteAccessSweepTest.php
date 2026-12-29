<?php
/**
 * Access sweep over every registered `nfields/v1` route.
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
		'#^/nfields/v1/collections(/.*)?$#',
		'#^/nfields/v1/query/#',
		'#^/nfields/v1/facets/#',
		'#^/nfields/v1/\(\?P<type>[^/]+/\(\?P<id>[^/]+/fields$#',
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
	 * A value that matches a route placeholder's own pattern.
	 *
	 * @param string $pattern The placeholder's regex.
	 * @return string
	 */
	private function sample( string $pattern ): string {
		foreach ( array( '1', 'post', 'group_sweep', 'field_sweep', 'from-mysql', 'sweep' ) as $candidate ) {
			if ( 1 === preg_match( '#^(?:' . $pattern . ')$#', $candidate ) ) {
				return $candidate;
			}
		}
		return '1';
	}

	/**
	 * Every non-public route's permission check refuses a visitor and a subscriber.
	 *
	 * The check is called directly: WordPress validates arguments before it asks for permission,
	 * so dispatching an empty request would stop at a 400 and prove nothing about access.
	 */
	public function test_non_public_routes_refuse_low_privilege_users(): void {
		$GLOBALS['wp_rest_server'] = null;
		$routes                    = rest_get_server()->get_routes( 'nfields/v1' );
		$subscriber                = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$checked                   = 0;
		$leaks                     = array();

		foreach ( $routes as $route => $handlers ) {
			if ( '/nfields/v1' === $route ) {
				continue; // The namespace index, served by core.
			}
			$params = array();
			preg_match_all( '#\(\?P<([a-z_]+)>([^)]*)\)#', $route, $groups, PREG_SET_ORDER );
			foreach ( $groups as $group ) {
				$params[ $group[1] ] = $this->sample( $group[2] );
			}
			foreach ( $handlers as $handler ) {
				foreach ( array_keys( array_filter( (array) $handler['methods'] ) ) as $method ) {
					if ( $this->is_public( $route, (string) $method ) ) {
						continue;
					}
					$this->assertIsCallable( $handler['permission_callback'] ?? null, "{$method} {$route} has a permission check." );
					foreach ( array( 0, $subscriber ) as $user ) {
						wp_set_current_user( $user );
						$request = new WP_REST_Request( (string) $method, $route );
						$request->set_url_params( $params );
						$result = call_user_func( $handler['permission_callback'], $request );
						++$checked;
						if ( true === $result ) {
							$leaks[] = sprintf( '%s %s as user %d', $method, $route, $user );
						}
					}
				}
			}
		}

		$this->assertGreaterThan( 50, $checked, 'The sweep should cover the admin routes.' );
		$this->assertSame( array(), $leaks, 'Routes that let a visitor or subscriber in.' );
	}
}

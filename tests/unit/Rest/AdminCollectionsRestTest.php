<?php
/**
 * Admin collections list route (WP 4.2a).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NF\Acf\LocalRegistry;
use NF\Rest\AdminCollectionsController;

/**
 * Permissions and payload of the admin list.
 */
class AdminCollectionsRestTest extends WP_UnitTestCase {

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Build a server with the route.
	 *
	 * @return WP_REST_Server
	 */
	private function server(): WP_REST_Server {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_one',
				'title'    => 'One',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array( array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text' ) ),
			)
		);
		$r->addGroup(
			array(
				'key'    => 'group_off',
				'title'  => 'Off',
				'active' => false,
				'fields' => array(),
			)
		);
		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();
		( new AdminCollectionsController( $r ) )->registerRoutes();
		return $server;
	}

	/**
	 * Visitors and editors are refused.
	 */
	public function test_refuses_non_admins(): void {
		$server = $this->server();
		$res    = $server->dispatch( new WP_REST_Request( 'GET', '/nf/v1/admin/collections' ) );
		$this->assertContains( $res->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$res = $server->dispatch( new WP_REST_Request( 'GET', '/nf/v1/admin/collections' ) );
		$this->assertSame( 403, $res->get_status() );
	}

	/**
	 * Administrators see every collection, with counts and location text.
	 */
	public function test_lists_all_for_admin(): void {
		$server = $this->server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res  = $server->dispatch( new WP_REST_Request( 'GET', '/nf/v1/admin/collections' ) );
		$data = $res->get_data();
		$this->assertSame( 200, $res->get_status() );
		$this->assertCount( 2, $data['collections'] );
		$by = array_column( $data['collections'], null, 'key' );
		$this->assertSame( 1, $by['group_one']['field_count'] );
		$this->assertSame( array( 'post_type == page' ), $by['group_one']['location'] );
		$this->assertFalse( $by['group_off']['active'] );
		$this->assertStringContainsString( 'no-store', $res->get_headers()['Cache-Control'] );
	}
}

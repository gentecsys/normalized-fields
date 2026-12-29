<?php
/**
 * Admin collections list route (WP 4.2a).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Rest\AdminCollectionsController;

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
	 * @param Closure|null $acf_groups ACF's field groups (ACF active), or null for the NF registry.
	 * @param Closure|null $owns       Whether NF owns a collection's values.
	 * @return WP_REST_Server
	 */
	private function server( ?Closure $acf_groups = null, ?Closure $owns = null ): WP_REST_Server {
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
		$this->dropPluginRoutes();
		( new AdminCollectionsController( $r, $acf_groups, $owns ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		return rest_get_server();
	}

	/**
	 * Remove the plugin's own admin route (empty registry) so only this test's route exists.
	 */
	private function dropPluginRoutes(): void {
		global $wp_filter;
		if ( ! isset( $wp_filter['rest_api_init'] ) ) {
			return;
		}
		foreach ( $wp_filter['rest_api_init']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( is_array( $fn ) && $fn[0] instanceof AdminCollectionsController ) {
					remove_action( 'rest_api_init', $fn, $priority );
				}
			}
		}
	}

	/**
	 * Visitors and editors are refused.
	 */
	public function test_refuses_non_admins(): void {
		$server = $this->server();
		$res    = $server->dispatch( new WP_REST_Request( 'GET', '/nfields/v1/admin/collections' ) );
		$this->assertContains( $res->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$res = $server->dispatch( new WP_REST_Request( 'GET', '/nfields/v1/admin/collections' ) );
		$this->assertSame( 403, $res->get_status() );
	}

	/**
	 * Administrators see every collection, with counts and location text.
	 */
	public function test_lists_all_for_admin(): void {
		$server = $this->server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res  = $server->dispatch( new WP_REST_Request( 'GET', '/nfields/v1/admin/collections' ) );
		$data = $res->get_data();
		$this->assertSame( 200, $res->get_status() );
		$this->assertCount( 2, $data['collections'] );
		$by = array_column( $data['collections'], null, 'key' );
		$this->assertSame( 1, $by['group_one']['field_count'] );
		$this->assertSame( array( 'post_type == page' ), $by['group_one']['location'] );
		$this->assertFalse( $by['group_off']['active'] );
		$this->assertSame( 'code', $by['group_one']['source'] );
		$this->assertSame( 'nfields', $by['group_one']['owner'] );
		$this->assertStringContainsString( 'no-store', $res->get_headers()['Cache-Control'] );
	}

	/**
	 * With ACF active the list is ACF's field groups, shown with the plugin that owns their values.
	 */
	public function test_lists_acf_groups_while_acf_is_active(): void {
		$acf    = static fn(): array => array(
			array( 'key' => 'group_db', 'title' => 'In the database', 'ID' => 12, 'nfields_source' => 'database', 'nfields_field_count' => 4, 'location' => array() ),
			array( 'key' => 'group_json', 'title' => 'From JSON', 'nfields_source' => 'json', 'nfields_field_count' => 2, 'active' => false, 'location' => array() ),
		);
		$server = $this->server( $acf, static fn( string $key ): bool => 'group_json' === $key );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $server->dispatch( new WP_REST_Request( 'GET', '/nfields/v1/admin/collections' ) );
		$this->assertSame( 200, $res->get_status() );
		$by = array_column( $res->get_data()['collections'], null, 'key' );
		$this->assertSame( array( 'group_db', 'group_json' ), array_keys( $by ), 'ACF groups listed, the NF registry is not used' );
		$this->assertSame( 'acf', $by['group_db']['owner'] );
		$this->assertSame( 'database', $by['group_db']['source'] );
		$this->assertSame( 4, $by['group_db']['field_count'] );
		$this->assertSame( 'nfields', $by['group_json']['owner'] );
		$this->assertSame( 'json', $by['group_json']['source'] );
		$this->assertFalse( $by['group_json']['active'] );
	}
}

<?php
/**
 * Collections routes and exposure rules for nfields/v1 (WP 3.9a).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Rest\CollectionsController;
use NFields\Rest\Exposure;

/**
 * Exposure and the two routes, with a private registry.
 */
class CollectionsRestTest extends WP_UnitTestCase {

	/**
	 * Reset the current user.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Registry with one partly exposed group, one hidden group and one inactive group.
	 *
	 * @return LocalRegistry
	 */
	private function registry(): LocalRegistry {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'    => 'group_pub',
				'title'  => 'Public',
				'fields' => array(
					array( 'key' => 'field_a', 'name' => 'a', 'label' => 'A', 'type' => 'text', 'show_in_rest' => 1, 'nfields' => array( 'rest_filterable' => true ) ),
					array( 'key' => 'field_b', 'name' => 'b', 'label' => 'B', 'type' => 'text' ),
					array(
						'key'          => 'field_rep',
						'name'         => 'rows',
						'type'         => 'repeater',
						'show_in_rest' => 1,
						'sub_fields'   => array(
							array( 'key' => 'field_s1', 'name' => 's1', 'type' => 'text', 'show_in_rest' => 1 ),
							array( 'key' => 'field_s2', 'name' => 's2', 'type' => 'text' ),
						),
					),
				),
			)
		);
		$r->addGroup(
			array(
				'key'    => 'group_hidden',
				'title'  => 'Hidden',
				'fields' => array( array( 'key' => 'field_h', 'name' => 'h', 'type' => 'text' ) ),
			)
		);
		$r->addGroup(
			array(
				'key'    => 'group_off',
				'title'  => 'Off',
				'active' => false,
				'fields' => array( array( 'key' => 'field_o', 'name' => 'o', 'type' => 'text', 'show_in_rest' => 1 ) ),
			)
		);
		return $r;
	}

	/**
	 * Both flags default to false; filterable needs exposure too.
	 */
	public function test_exposure_flags(): void {
		$e = new Exposure();
		$this->assertFalse( $e->isExposed( array( 'key' => 'x' ) ) );
		$this->assertFalse( $e->isFilterable( array( 'nfields' => array( 'rest_filterable' => true ) ) ) );
		$this->assertTrue( $e->isExposed( array( 'show_in_rest' => 1 ) ) );
		$this->assertFalse( $e->isFilterable( array( 'show_in_rest' => 1 ) ) );
		$this->assertTrue( $e->isFilterable( array( 'show_in_rest' => 1, 'nfields' => array( 'rest_filterable' => true ) ) ) );
	}

	/**
	 * Unexposed fields and sub-fields are dropped; a collection with nothing exposed has no description.
	 */
	public function test_describe_collection_hides_unexposed(): void {
		$r     = $this->registry();
		$e     = new Exposure();
		$pub   = $e->describeCollection( $r->group( 'group_pub' ), $r->fields( 'group_pub' ) );
		$names = array_column( $pub['fields'], 'name' );
		$this->assertSame( array( 'a', 'rows' ), $names );
		$this->assertTrue( $pub['fields'][0]['filterable'] );
		$this->assertFalse( $pub['fields'][0]['required'] );
		wp_set_current_user( 0 );
		$this->assertArrayNotHasKey( 'location', $pub );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$staff = $e->describeCollection( $r->group( 'group_pub' ), $r->fields( 'group_pub' ) );
		$this->assertArrayHasKey( 'location', $staff );
		wp_set_current_user( 0 );
		$this->assertSame( array( 's1' ), array_column( $pub['fields'][1]['sub_fields'], 'name' ) );
		$this->assertNull( $e->describeCollection( $r->group( 'group_hidden' ), $r->fields( 'group_hidden' ) ) );
	}

	/**
	 * Index lists only active, partly exposed collections; anonymous gets public cache headers.
	 */
	public function test_index_and_cache_headers(): void {
		$c = new CollectionsController( $this->registry(), new Exposure() );
		wp_set_current_user( 0 );
		$res = $c->index();
		$this->assertSame( array( 'group_pub' ), array_column( $res->get_data()['collections'], 'key' ) );
		$this->assertStringContainsString( 's-maxage=300', $res->get_headers()['Cache-Control'] );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 'private, no-store', $c->index()->get_headers()['Cache-Control'] );
	}

	/**
	 * Show returns the collection, and 404 with the contract code for hidden, inactive or unknown keys.
	 */
	public function test_show_and_not_found(): void {
		$c = new CollectionsController( $this->registry(), new Exposure() );
		$this->assertInstanceOf( WP_Error::class, $c->show( $this->req( 'group_hidden' ) ) );
		$this->assertInstanceOf( WP_Error::class, $c->show( $this->req( 'group_off' ) ) );
		$err = $c->show( $this->req( 'nope' ) );
		$this->assertSame( 'nfields_rest_collection_not_found', $err->get_error_code() );
		$this->assertSame( 404, $err->get_error_data()['status'] );
		$this->assertSame( 'group_pub', $c->show( $this->req( 'group_pub' ) )->get_data()['key'] );
	}

	/**
	 * Routes are registered with batch support and dispatch through the real server.
	 */
	public function test_routes_dispatch(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		$exposure       = new Exposure();
		( new \NFields\Rest\Server( new CollectionsController( $this->registry(), $exposure ), new \NFields\Rest\ObjectFieldsController( $this->registry(), $exposure, new \NFields\Rest\Headers() ), new \NFields\Rest\QueryController( $this->registry(), $exposure, new \NFields\Rest\Headers() ) ) )->register();
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/nfields/v1/collections', $routes );
		$this->assertSame( array( 'v1' => true ), $routes['/nfields/v1/collections'][0]['allow_batch'] );
		$res = rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/collections/nope' ) );
		$this->assertSame( 404, $res->get_status() );
	}

	/**
	 * Build a request with a key param.
	 *
	 * @param string $key Collection key.
	 * @return WP_REST_Request
	 */
	private function req( string $key ): WP_REST_Request {
		$r = new WP_REST_Request( 'GET', '/nfields/v1/collections/' . $key );
		$r->set_param( 'key', $key );
		return $r;
	}
}

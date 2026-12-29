<?php
/**
 * Read-only abilities.
 *
 * @package NF
 */

use NFields\Abilities\Registrar;
use NFields\Acf\LocalRegistry;
use NFields\Rest\AdminHealthController;
use NFields\Rest\CollectionsController;
use NFields\Rest\Exposure;

/**
 * The `nfields` abilities report what the REST routes report and refuse visitors.
 */
class AbilitiesRegistrarTest extends WP_UnitTestCase {

	/**
	 * Reset the user.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Build the service.
	 *
	 * @return Registrar
	 */
	private function registrar(): Registrar {
		return new Registrar( new CollectionsController( new LocalRegistry(), new Exposure() ), new AdminHealthController() );
	}

	/**
	 * Visitors are refused by both permission callbacks.
	 */
	public function test_visitor_is_refused(): void {
		wp_set_current_user( 0 );
		$this->assertFalse( $this->registrar()->canRead() );
		$this->assertFalse( $this->registrar()->canManage() );
	}

	/**
	 * Capability matrix: editors read the schema, only administrators read health.
	 */
	public function test_capability_matrix(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $this->registrar()->canRead() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->registrar()->canRead() );
		$this->assertFalse( $this->registrar()->canManage() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $this->registrar()->canManage() );
	}

	/**
	 * The schema ability returns the REST payload.
	 */
	public function test_describe_schema_matches_rest(): void {
		$rest = ( new CollectionsController( new LocalRegistry(), new Exposure() ) )->index()->get_data();
		$this->assertSame( $rest, $this->registrar()->describeSchema() );
		$this->assertArrayHasKey( 'collections', $this->registrar()->describeSchema() );
	}

	/**
	 * The health ability returns the schema block of the Health route.
	 */
	public function test_health_reports_schema(): void {
		$data = $this->registrar()->health();
		$this->assertArrayHasKey( 'schema', $data );
		$this->assertArrayHasKey( 'up_to_date', $data['schema'] );
	}

	/**
	 * Both abilities run over REST without an `input` value, as core's own read-only abilities do; visitors are refused.
	 */
	public function test_rest_run_without_input(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'No Abilities API.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( 'nfields/describe-schema', 'nfields/health' ) as $name ) {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name . '/run' ) );
			$this->assertSame( 200, $response->get_status(), $name );
		}
		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/nfields/describe-schema/run' ) );
		$this->assertNotSame( 200, $response->get_status() );
	}

	/**
	 * The service hooks both registration actions.
	 */
	public function test_register_hooks_actions(): void {
		$registrar = $this->registrar();
		$registrar->register();
		$this->assertNotFalse( has_action( 'wp_abilities_api_init', array( $registrar, 'registerAbilities' ) ) );
		$this->assertNotFalse( has_action( 'wp_abilities_api_categories_init', array( $registrar, 'registerCategory' ) ) );
	}

	/**
	 * Answer the REST query route with a fixed body and record what was asked.
	 *
	 * @param array<string,mixed> $seen Receives route and params.
	 */
	private function stubQueryRoute( array &$seen ): void {
		add_filter(
			'rest_pre_dispatch',
			static function ( $result, $server, $request ) use ( &$seen ) {
				if ( 0 !== strpos( $request->get_route(), '/nfields/v1/query/' ) ) {
					return $result;
				}
				$seen = array(
					'route'  => $request->get_route(),
					'params' => $request->get_query_params(),
				);
				return new WP_REST_Response(
					array(
						'items'        => array( array( 'id' => 7 ) ),
						'total'        => 3,
						'total_capped' => false,
						'next'         => null,
					)
				);
			},
			10,
			3
		);
	}

	/**
	 * The query ability sends the allowlisted spec and limits to the REST route and returns its body.
	 */
	public function test_query_maps_to_rest_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$seen = array();
		$this->stubQueryRoute( $seen );
		$got = $this->registrar()->query(
			array(
				'post_type' => 'post',
				'limit'     => 2,
				'spec'      => array(
					'where'   => array( 'price' => array( 'lt' => 50 ) ),
					'orderby' => 'date',
					'sql'     => 'DROP TABLE x',
				),
			)
		);
		$this->assertSame( array( array( 'id' => 7 ) ), $got['items'] );
		$this->assertSame( '/nfields/v1/query/post', $seen['route'] );
		$this->assertSame( '2', (string) $seen['params']['per_page'] );
		$this->assertSame( array( 'price' => array( 'lt' => '50' ) ), $seen['params']['where'] );
		$this->assertArrayNotHasKey( 'sql', $seen['params'] );
	}

	/**
	 * The count ability asks for one item with an exact total and returns only the total.
	 */
	public function test_count_maps_to_rest_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$seen = array();
		$this->stubQueryRoute( $seen );
		$count = $this->registrar()->count(
			array(
				'post_type' => 'post',
				'spec'      => array(
					'search'  => 'x',
					'orderby' => 'date',
				),
			)
		);
		$this->assertSame(
			array(
				'total'        => 3,
				'total_capped' => false,
			),
			$count
		);
		$this->assertSame( '1', (string) $seen['params']['per_page'] );
		$this->assertSame( 'exact', $seen['params']['count'] );
		$this->assertSame( 'x', $seen['params']['search'] );
		$this->assertArrayNotHasKey( 'orderby', $seen['params'] );
	}

	/**
	 * A user under the visitor limits (no edit_posts) can query and count without a limit, as over REST: the
	 * abilities send no page-size or count parameter the visitor query profile may refuse, and the count comes from
	 * the route's plain answer.
	 */
	public function test_limited_user_query_and_count(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertTrue( NFields\Rest\LimitScope::limited() );
		$seen = array();
		$this->stubQueryRoute( $seen );
		$count = $this->registrar()->count( array( 'post_type' => 'post' ) );
		$this->assertArrayNotHasKey( 'per_page', $seen['params'] );
		$this->assertArrayNotHasKey( 'count', $seen['params'] );
		$this->assertSame(
			array(
				'total'        => 3,
				'total_capped' => false,
			),
			$count
		);
		$query = $this->registrar()->query( array( 'post_type' => 'post' ) );
		$this->assertArrayNotHasKey( 'per_page', $seen['params'] );
		$this->assertSame( array( array( 'id' => 7 ) ), $query['items'] );
		$this->registrar()->query(
			array(
				'post_type' => 'post',
				'limit'     => 5,
			)
		);
		$this->assertSame( '5', (string) $seen['params']['per_page'] );
	}

	/**
	 * The get-fields ability equals the REST route, and a subscriber cannot read a draft.
	 */
	public function test_get_fields_matches_rest_and_hides_drafts(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$route = rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/post/' . $id . '/fields' ) )->get_data();
		$this->assertEquals(
			$route,
			$this->registrar()->getFields(
				array(
					'type' => 'post',
					'id'   => $id,
				)
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertTrue( rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/post/' . $draft . '/fields' ) )->is_error() );
		$this->assertWPError(
			$this->registrar()->getFields(
				array(
					'type' => 'post',
					'id'   => $draft,
				)
			)
		);
	}

	/**
	 * Over the cap, unknown fields, unknown post types and malformed input come back as errors; nothing runs as SQL.
	 */
	public function test_bad_input_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertWPError( $this->registrar()->query( array() ) );
		$this->assertWPError( $this->registrar()->query( array( 'post_type' => 'post; DROP' ) ) );
		$this->assertWPError(
			$this->registrar()->query(
				array(
					'post_type' => 'post',
					'limit'     => 5000,
				)
			)
		);
		$this->assertWPError(
			$this->registrar()->query(
				array(
					'post_type' => 'post',
					'spec'      => array( 'where' => array( 'no_such_field' => '1' ) ),
				)
			)
		);
		$this->assertWPError( $this->registrar()->query( array( 'post_type' => 'nope' ) ) );
		$this->assertWPError( $this->registrar()->getFields( array( 'type' => 'post' ) ) );
		$this->assertWPError(
			$this->registrar()->getFields(
				array(
					'type' => 'post',
					'id'   => '../x',
				)
			)
		);
		wp_set_current_user( 0 );
		$this->assertFalse( $this->registrar()->canUse() );
	}

	/**
	 * Registered abilities run through the Abilities API, enforce the schema limit and refuse visitors.
	 */
	public function test_registered_abilities_execute(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'No Abilities API.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$seen = array();
		$this->stubQueryRoute( $seen );
		foreach ( array( 'nfields/get-fields', 'nfields/query', 'nfields/count' ) as $name ) {
			$this->assertNotNull( wp_get_ability( $name ), $name );
		}
		$count = wp_get_ability( 'nfields/count' )->execute( array( 'post_type' => 'post' ) );
		$this->assertIsArray( $count );
		$this->assertSame( 3, $count['total'] );
		$this->assertWPError(
			wp_get_ability( 'nfields/query' )->execute(
				array(
					'post_type' => 'post',
					'limit'     => 5000,
				)
			)
		);
		wp_set_current_user( 0 );
		foreach ( array( 'nfields/query', 'nfields/count' ) as $name ) {
			$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name . '/run' );
			$request->set_query_params( array( 'input' => array( 'post_type' => 'post' ) ) );
			$response = rest_do_request( $request );
			$this->assertContains( $response->get_status(), array( 401, 403 ), $name );
		}
	}

	/**
	 * The write ability needs a logged-in user and the AI writes setting.
	 */
	public function test_write_permission_needs_setting_and_login(): void {
		wp_set_current_user( 0 );
		( new NFields\Core\PluginSettings() )->update( array( 'ai_writes' => '1' ) );
		$this->assertFalse( $this->registrar()->canWrite() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $this->registrar()->canWrite() );
		( new NFields\Core\PluginSettings() )->update( array( 'ai_writes' => '0' ) );
		$this->assertFalse( $this->registrar()->canWrite() );
		$in  = array(
			'type'   => 'post',
			'id'     => '7',
			'fields' => array( 'a' => 'b' ),
		);
		$off = $this->registrar()->updateFields( $in );
		$this->assertWPError( $off );
		$this->assertSame( 'nfields_abilities_writes_off', $off->get_error_code() );
		delete_option( NFields\Core\PluginSettings::OPTION );
	}

	/**
	 * With writes on, the ability sends a PATCH to the fields route and fires the write action; bad input is refused first.
	 */
	public function test_update_fields_patches_route_and_fires_action(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		( new NFields\Core\PluginSettings() )->update( array( 'ai_writes' => '1' ) );
		$seen = array();
		$stub = static function ( $result, $server, $request ) use ( &$seen ) {
			if ( 0 === strpos( $request->get_route(), '/nfields/v1/post/' ) ) {
				$seen = array(
					'method' => $request->get_method(),
					'route'  => $request->get_route(),
					'body'   => $request->get_json_params(),
				);
				return new WP_REST_Response( array( 'id' => 7 ) );
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $stub, 10, 3 );
		$fired = array();
		add_action(
			'nfields/abilities/write',
			static function ( $user, $type, $id, $fields ) use ( &$fired ) {
				$fired = array( $user, $type, $id, $fields );
			},
			10,
			4
		);
		$this->assertWPError(
			$this->registrar()->updateFields(
				array(
					'type'   => 'post',
					'id'     => '7',
					'fields' => array(),
				)
			)
		);
		$this->assertSame( array(), $seen );
		$this->assertWPError(
			$this->registrar()->updateFields(
				array(
					'type'   => 'post',
					'id'     => '7',
					'fields' => array( 'a', 'b' ),
				)
			)
		);
		$this->assertSame( array(), $fired );
		$out = $this->registrar()->updateFields(
			array(
				'type'   => 'post',
				'id'     => 7,
				'fields' => array( 'title2' => 'x' ),
			)
		);
		remove_filter( 'rest_pre_dispatch', $stub, 10 );
		$this->assertSame( array( 'id' => 7 ), $out );
		$this->assertSame( 'PATCH', $seen['method'] );
		$this->assertSame( '/nfields/v1/post/7/fields', $seen['route'] );
		$this->assertSame( array( 'fields' => array( 'title2' => 'x' ) ), $seen['body'] );
		$this->assertSame( array( get_current_user_id(), 'post', '7', array( 'title2' => 'x' ) ), $fired );
		delete_option( NFields\Core\PluginSettings::OPTION );
	}

	/**
	 * A route error is returned as is and the write action does not fire.
	 */
	public function test_route_error_does_not_fire_action(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		( new NFields\Core\PluginSettings() )->update( array( 'ai_writes' => '1' ) );
		$stub  = static fn( $result, $server, $request ) => 0 === strpos( $request->get_route(), '/nfields/v1/post/' )
			? new WP_Error( 'nfields_rest_validation_failed', 'no', array( 'status' => 422 ) )
			: $result;
		add_filter( 'rest_pre_dispatch', $stub, 10, 3 );
		$count = did_action( 'nfields/abilities/write' );
		$in    = array(
			'type'   => 'post',
			'id'     => '7',
			'fields' => array( 'a' => 'b' ),
		);
		$out   = $this->registrar()->updateFields( $in );
		remove_filter( 'rest_pre_dispatch', $stub, 10 );
		$this->assertWPError( $out );
		$this->assertSame( 'nfields_rest_validation_failed', $out->get_error_code() );
		$this->assertSame( $count, did_action( 'nfields/abilities/write' ) );
		delete_option( NFields\Core\PluginSettings::OPTION );
	}
}

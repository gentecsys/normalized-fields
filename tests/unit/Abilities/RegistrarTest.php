<?php
/**
 * Read-only abilities.
 *
 * @package NF
 */

use NF\Abilities\Registrar;
use NF\Acf\LocalRegistry;
use NF\Rest\AdminHealthController;
use NF\Rest\CollectionsController;
use NF\Rest\Exposure;

/**
 * The `nf` abilities report what the REST routes report and refuse visitors.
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
		foreach ( array( 'nf/describe-schema', 'nf/health' ) as $name ) {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name . '/run' ) );
			$this->assertSame( 200, $response->get_status(), $name );
		}
		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/nf/describe-schema/run' ) );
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
	 * Read abilities refuse visitors and bad input, and equal the REST routes.
	 */
	public function test_query_count_and_get_fields_match_rest(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$ids = self::factory()->post->create_many( 3, array( 'post_status' => 'publish' ) );

		$rest = rest_do_request( new WP_REST_Request( 'GET', '/nf/v1/query/post' ) )->get_data();
		$got  = $this->registrar()->query( array( 'post_type' => 'post' ) );
		$this->assertSame( $rest['items'], $got['items'] );
		$this->assertSame( $rest['total'], $got['total'] );

		$count = $this->registrar()->count( array( 'post_type' => 'post' ) );
		$this->assertSame( $rest['total'], $count['total'] );
		$this->assertFalse( $count['total_capped'] );

		$limited = $this->registrar()->query(
			array(
				'post_type' => 'post',
				'limit'     => 2,
			)
		);
		$this->assertCount( 2, $limited['items'] );

		$fields = $this->registrar()->getFields(
			array(
				'type' => 'post',
				'id'   => $ids[0],
			)
		);
		$route  = rest_do_request( new WP_REST_Request( 'GET', '/nf/v1/post/' . $ids[0] . '/fields' ) )->get_data();
		$this->assertSame( $route, $fields );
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
	 * Non-admins get what REST gives them: a draft is not readable by a subscriber or a visitor.
	 */
	public function test_draft_visibility_matches_rest(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$rest = rest_do_request( new WP_REST_Request( 'GET', '/nf/v1/post/' . $draft . '/fields' ) );
		$this->assertTrue( $rest->is_error() );
		$this->assertWPError(
			$this->registrar()->getFields(
				array(
					'type' => 'post',
					'id'   => $draft,
				)
			)
		);
		$query = $this->registrar()->query(
			array(
				'post_type' => 'post',
				'spec'      => array( 'status' => 'draft' ),
			)
		);
		$rest  = rest_do_request( new WP_REST_Request( 'GET', '/nf/v1/query/post' ) );
		$this->assertNotContains( $draft, array_column( (array) ( $query['items'] ?? array() ), 'id' ) );
		$this->assertNotContains( $draft, array_column( (array) $rest->get_data()['items'], 'id' ) );
	}

	/**
	 * Registered abilities run through the Abilities API, enforce the schema limit and refuse visitors.
	 */
	public function test_registered_abilities_execute(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'No Abilities API.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::factory()->post->create_many( 2, array( 'post_status' => 'publish' ) );
		foreach ( array( 'nf/get-fields', 'nf/query', 'nf/count' ) as $name ) {
			$this->assertNotNull( wp_get_ability( $name ), $name );
		}
		$count = wp_get_ability( 'nf/count' )->execute( array( 'post_type' => 'post' ) );
		$this->assertIsArray( $count );
		$this->assertGreaterThanOrEqual( 2, $count['total'] );
		$this->assertWPError(
			wp_get_ability( 'nf/query' )->execute(
				array(
					'post_type' => 'post',
					'limit'     => 5000,
				)
			)
		);
		wp_set_current_user( 0 );
		foreach ( array( 'nf/query', 'nf/count' ) as $name ) {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name . '/run' ) );
			$this->assertContains( $response->get_status(), array( 401, 403 ), $name );
		}
	}
}

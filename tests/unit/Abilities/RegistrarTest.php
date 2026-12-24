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
	 * The service hooks both registration actions.
	 */
	public function test_register_hooks_actions(): void {
		$registrar = $this->registrar();
		$registrar->register();
		$this->assertNotFalse( has_action( 'wp_abilities_api_init', array( $registrar, 'registerAbilities' ) ) );
		$this->assertNotFalse( has_action( 'wp_abilities_api_categories_init', array( $registrar, 'registerCategory' ) ) );
	}
}

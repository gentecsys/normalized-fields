<?php
/**
 * `nfields/v1/admin/health`.
 *
 * @package NF
 */

use NFields\Install\Upgrader;
use NFields\Migration\AcfSource;
use NFields\Pivot\Pivot;
use NFields\Pivot\SlotAssigner;
use NFields\Plugin;
use NFields\Rest\AdminHealthController;

require_once dirname( __DIR__ ) . '/Migration/class-nfields-test-port-source.php';

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing

/**
 * The Health tab's route.
 */
class AdminHealthRestTest extends WP_UnitTestCase {

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		delete_option( 'nfields_job_port_group-abc123' );
		delete_option( 'nfields_job_port_group-abc123_lock' );
		parent::tear_down();
	}

	/**
	 * Send the request as a user of the role.
	 *
	 * @param string         $role   Role, or '' for a visitor.
	 * @param AcfSource|null $source Field groups.
	 * @return WP_REST_Response
	 */
	private function get( string $role, ?AcfSource $source = null ): WP_REST_Response {
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		foreach ( $GLOBALS['wp_filter']['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AdminHealthController ) {
					remove_action( 'rest_api_init', $callback['function'], $priority );
				}
			}
		}
		( null === $source ? new AdminHealthController() : new AdminHealthController( $source ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/nfields/v1/admin/health' ) );
	}

	/**
	 * Only administrators read it.
	 */
	public function test_requires_administrator(): void {
		$this->assertSame( 401, $this->get( '' )->get_status() );
		$this->assertSame( 403, $this->get( 'editor' )->get_status() );
	}

	/**
	 * Schema, cache and slot sections.
	 */
	public function test_reports_schema_cache_and_slots(): void {
		$response = $this->get( 'administrator' );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'no-store', (string) $response->get_headers()['Cache-Control'] );
		$this->assertTrue( $data['schema']['up_to_date'] );
		$this->assertSame( Upgrader::SCHEMA_VERSION, $data['schema']['installed'] );
		$this->assertSame( Upgrader::SCHEMA_VERSION, $data['schema']['current'] );
		$this->assertIsBool( $data['cache']['counters'] );
		$this->assertSame( array( 'count' => 2, 'list' => 4 ), $data['limits'] );
	}

	/**
	 * Jobs are listed without their locks, newest first, with their error.
	 */
	public function test_lists_jobs_without_locks(): void {
		update_option(
			'nfields_job_port_group-abc123',
			array(
				'key'     => 'port_group',
				'args'    => array( 'group' => 'group_A' ),
				'state'   => array( 'error' => 'acf_unavailable' ),
				'status'  => 'done',
				'steps'   => 3,
				'started' => 100,
				'updated' => 200,
			),
			false
		);
		update_option( 'nfields_job_port_group-abc123_lock', (string) time(), false );
		$jobs = $this->get( 'administrator' )->get_data()['jobs'];
		$ids  = wp_list_pluck( $jobs, 'id' );
		$this->assertContains( 'port_group-abc123', $ids );
		$this->assertNotContains( 'port_group-abc123_lock', $ids );
		$job = $jobs[ array_search( 'port_group-abc123', $ids, true ) ];
		$this->assertSame( 'failed', $job['status'], 'It ended with an error of its own.' );
		$this->assertSame( 'group_A', $job['about'] );
		$this->assertSame( 'acf_unavailable', $job['error'] );
	}

	/**
	 * Query columns per post type: first missing, then assigned and being filled, and the fields none is left for. The
	 * report assigns nothing itself.
	 */
	public function test_reports_query_columns(): void {
		$room   = SlotAssigner::CAPACITY['n'];
		$fields = array();
		for ( $i = 1; $i <= $room + 1; $i++ ) {
			$fields[] = array( 'key' => 'field_health_' . $i, 'name' => 'health_' . $i, 'type' => 'number' );
		}
		$source       = new NFIELDS_Test_Port_Source();
		$source->data = array(
			array( 'key' => 'group_h', 'title' => 'H', 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'nfields_health' ) ) ), 'fields' => $fields ),
		);
		$names        = array_column( $fields, 'name' );
		$full         = array( array_pop( $names ) );
		$expect       = array( 'post_type' => 'nfields_health', 'label' => 'nfields_health', 'used' => 0, 'missing' => $names, 'full' => $full, 'filled' => 0 );
		$this->assertSame( array( $expect ), $this->get( 'administrator', $source )->get_data()['slots'] );
		$this->assertSame( array( $expect ), $this->get( 'administrator', $source )->get_data()['slots'], 'Asking assigned nothing.' );

		$pivot = new Pivot( Plugin::db(), Plugin::fields(), Plugin::store() );
		$set   = ( new SlotAssigner( $pivot, Plugin::fields() ) )->assign( 'nfields_health', $fields )['pivot_id'];
		$slots = $this->get( 'administrator', $source )->get_data()['slots'][0];
		$this->assertSame( array( $room, array(), $full, $room ), array( $slots['used'], $slots['missing'], $slots['full'], $slots['filled'] ) );
		$pivot->clearPending( $set );
		$this->assertSame( 0, $this->get( 'administrator', $source )->get_data()['slots'][0]['filled'] );
	}

	/**
	 * A behind schema is reported.
	 */
	public function test_reports_a_schema_that_is_behind(): void {
		$this->get( 'administrator' );
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION - 1 );
		$data = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/nfields/v1/admin/health' ) )->get_data();
		$this->assertFalse( $data['schema']['up_to_date'] );
		$this->assertSame( Upgrader::SCHEMA_VERSION - 1, $data['schema']['installed'] );
		$this->assertSame( array(), $data['slots'] );
	}
}

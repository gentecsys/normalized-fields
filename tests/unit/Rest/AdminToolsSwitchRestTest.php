<?php
/**
 * `nf/v1/admin/tools/switch*`: decisions for flagged fields.
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NF\Core\Jobs\JobRunner;
use NF\Install\Upgrader;
use NF\Migration\AcfSource;
use NF\Migration\ScanReport;
use NF\Migration\SwitchDecisions;
use NF\Rest\AdminToolsController;

/**
 * Flagged fields need a decision, recorded with user and time.
 */
class AdminToolsSwitchRestTest extends WP_UnitTestCase {

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		delete_option( SwitchDecisions::OPTION );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Source with one flagged field nested in a Series, one known field, one flexible field.
	 *
	 * @param bool $on Whether ACF counts as active.
	 * @return AcfSource
	 */
	private function source( bool $on = true ): AcfSource {
		return new class( $on ) extends AcfSource {
			/**
			 * Constructor.
			 *
			 * @param bool $on Available.
			 */
			public function __construct( private bool $on ) {}

			/**
			 * Available.
			 *
			 * @return bool
			 */
			public function available(): bool {
				return $this->on;
			}

			/**
			 * Groups.
			 *
			 * @return array<int,array<string,mixed>>
			 */
			public function groups(): array {
				return array(
					array( 'key' => 'group_a', 'title' => 'A', 'fields' => array(
						array( 'key' => 'field_text', 'name' => 'text', 'label' => 'Text', 'type' => 'text' ),
						array( 'key' => 'field_rep', 'name' => 'rep', 'label' => 'Rep', 'type' => 'repeater', 'sub_fields' => array(
							array( 'key' => 'field_cal', 'name' => 'cal', 'label' => 'Cal', 'type' => 'calendar_pro' ),
						) ),
						array( 'key' => 'field_flex', 'name' => 'flex', 'label' => 'Flex', 'type' => 'flexible_content' ),
					) ),
					array( 'key' => 'group_b', 'title' => 'B', 'fields' => array( array( 'key' => 'field_b', 'name' => 'b', 'label' => 'B', 'type' => 'text' ) ) ),
				);
			}
		};
	}

	/**
	 * Register the routes and sign in.
	 *
	 * @param bool $acf Whether ACF is active.
	 * @return WP_REST_Server
	 */
	private function server( bool $acf = true ): WP_REST_Server {
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		foreach ( $GLOBALS['wp_filter']['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AdminToolsController ) {
					remove_action( 'rest_api_init', $callback['function'], $priority );
				}
			}
		}
		$source = $this->source( $acf );
		( new AdminToolsController( new JobRunner( array() ), new ScanReport( $source, false ), new NF\Pivot\SlotSync(), new SwitchDecisions(), $source ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		return rest_get_server();
	}

	/**
	 * Send a request.
	 *
	 * @param WP_REST_Server      $server Server.
	 * @param string              $method Method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $body   Body.
	 * @return WP_REST_Response
	 */
	private function send( WP_REST_Server $server, string $method, string $route, array $body = array() ): WP_REST_Response {
		$req = new WP_REST_Request( $method, $route );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( (string) wp_json_encode( $body ) );
		return $server->dispatch( $req );
	}

	/**
	 * Only collections with flagged fields are listed; flexible content is not a decision.
	 */
	public function test_lists_flagged_fields(): void {
		$res = $this->send( $this->server(), 'GET', '/nf/v1/admin/tools/switch' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'private, no-store', $res->get_headers()['Cache-Control'] );
		$list = $res->get_data()['collections'];
		$this->assertCount( 1, $list );
		$this->assertSame( 'group_a', $list[0]['key'] );
		$this->assertSame( 1, $list[0]['pending'] );
		$this->assertSame( 'field_cal', $list[0]['fields'][0]['key'] );
		$this->assertSame( 'calendar_pro', $list[0]['fields'][0]['type'] );
	}

	/**
	 * A decision is stored with the user and time, and clears the pending count.
	 */
	public function test_decide_records_user_and_time(): void {
		$server = $this->server();
		$res    = $this->send( $server, 'POST', '/nf/v1/admin/tools/switch/decide', array( 'field_key' => 'field_cal', 'decision' => 'unsupported' ) );
		$this->assertSame( 200, $res->get_status() );
		$row = $res->get_data()['collections'][0];
		$this->assertSame( 0, $row['pending'] );
		$this->assertSame( 'unsupported', $row['fields'][0]['decision'] );
		$this->assertNotSame( '', $row['fields'][0]['decided_at'] );
		$this->assertSame( get_current_user_id(), ( new SwitchDecisions() )->all()['field_cal']['user'] );
	}

	/**
	 * Bad input is refused and nothing is stored.
	 */
	public function test_decide_refuses_bad_input(): void {
		$server = $this->server();
		$this->assertSame( 400, $this->send( $server, 'POST', '/nf/v1/admin/tools/switch/decide', array( 'field_key' => 'field_cal', 'decision' => 'later' ) )->get_status() );
		$this->assertSame( 400, $this->send( $server, 'POST', '/nf/v1/admin/tools/switch/decide', array( 'field_key' => 'field_text', 'decision' => 'mirror' ) )->get_status() );
		$this->assertSame( array(), ( new SwitchDecisions() )->all() );
	}

	/**
	 * Without ACF there is nothing to decide, and visitors and editors are refused.
	 */
	public function test_needs_acf_and_admin(): void {
		$this->assertSame( 409, $this->send( $this->server( false ), 'GET', '/nf/v1/admin/tools/switch' )->get_status() );
		$server = $this->server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->send( $server, 'GET', '/nf/v1/admin/tools/switch' )->get_status() );
	}

	/**
	 * Pending lists only undecided flagged fields.
	 */
	public function test_pending(): void {
		$group = $this->source()->groups()[0];
		$d     = new SwitchDecisions();
		$this->assertCount( 1, $d->pending( $group ) );
		$this->assertFalse( $d->decide( 'field_cal', 'nope', 1, 1 ) );
		$this->assertTrue( $d->decide( 'field_cal', 'mirror', 1, 1 ) );
		$this->assertSame( array(), $d->pending( $group ) );
	}
}

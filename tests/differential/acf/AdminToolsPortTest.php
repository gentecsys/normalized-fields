<?php
/**
 * The admin tools routes against a real ACF: scan, verify, port and verify again.
 *
 * @package NormalizedFields
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing

declare(strict_types=1);

use NF\Pivot\Pivot;
use NF\Plugin;
use NF\Storage\ObjectType;

/**
 * Values that only ACF holds are found by a verify, copied by a port and equal afterwards.
 */
class AdminToolsPortTest extends WP_UnitTestCase {

	/**
	 * Send a request and return its data.
	 *
	 * @param string              $method Method.
	 * @param string              $route  Route below admin/tools.
	 * @param array<string,mixed> $body   JSON body.
	 * @param int                 $status Expected status.
	 * @return array<string,mixed>
	 */
	private function send( string $method, string $route, array $body, int $status ): array {
		$request = new WP_REST_Request( $method, '/nf/v1/admin/tools/' . $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return $response->get_data();
	}

	/**
	 * Start an action, run its job to the end and return the status answer.
	 *
	 * @param string $action port or verify.
	 * @return array<string,mixed>
	 */
	private function run_action( string $action ): array {
		$id = $this->send( 'POST', 'port', array( 'action' => $action, 'post_type' => 'nf_tools' ), 202 )['id'];
		$this->assertSame( 'done', Plugin::jobs()->run( $id ) );
		$data = $this->send( 'GET', 'jobs/' . $id, array(), 200 );
		$this->assertSame( '', $data['error'] );
		return $data['state'];
	}

	/**
	 * The whole path.
	 */
	public function test_scan_verify_port_verify(): void {
		register_post_type( 'nf_tools', array( 'public' => true ) );
		acf_add_local_field_group(
			array(
				'key'      => 'group_nf_tools',
				'title'    => 'NF tools',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'nf_tools' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_nf_tools_n', 'name' => 'nf_tools_n', 'label' => 'Number', 'type' => 'number' ),
					array( 'key' => 'field_nf_tools_t', 'name' => 'nf_tools_t', 'label' => 'Text', 'type' => 'text' ),
				),
			)
		);
		$posts = self::factory()->post->create_many( 3, array( 'post_type' => 'nf_tools' ) );
		foreach ( $posts as $i => $id ) {
			// Plain meta, as ACF stored it before NF was there.
			add_post_meta( $id, 'nf_tools_n', (string) ( 10 + $i ) );
			add_post_meta( $id, '_nf_tools_n', 'field_nf_tools_n' );
			add_post_meta( $id, 'nf_tools_t', 'text ' . $i );
			add_post_meta( $id, '_nf_tools_t', 'field_nf_tools_t' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['wp_rest_server'] = null;

		$this->assertContains( 'group_nf_tools', array_column( $this->send( 'GET', 'scan', array(), 200 )['collections'], 'key' ) );
		$before = $this->run_action( 'verify' );
		$this->assertSame( array( 3, 6 ), array( $before['posts'], $before['mismatches'] ) );
		$ported = $this->run_action( 'port' );
		$this->assertSame( array( 3, 6 ), array( $ported['posts'], $ported['values'] ) );
		$after = $this->run_action( 'verify' );
		$this->assertSame( array( 3, 0 ), array( $after['posts'], $after['mismatches'] ) );

		$pivot = new Pivot( Plugin::db(), Plugin::fields(), Plugin::store() );
		$set   = $pivot->findSetId( ObjectType::Post, 'nf_tools' );
		$this->assertNotNull( $set, 'A port started from the admin assigns slots, as the command does.' );
		$this->assertContains( 'field_nf_tools_n', array_column( $pivot->slots( $set ), 'key' ) );
		$this->assertSame( array( 10, 'text 0' ), array( (int) get_field( 'nf_tools_n', $posts[0] ), Plugin::store()->get( ObjectType::Post, $posts[0], 'field_nf_tools_t' ) ) );
	}

	/**
	 * A field of a type NF does not know is flagged with ACF's own field list, and stays listed with its decision.
	 */
	public function test_switch_lists_and_decides(): void {
		acf_add_local_field_group(
			array(
				'key'      => 'group_nf_switch',
				'title'    => 'NF switch',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_nf_Switch_u', 'name' => 'nf_switch_u', 'label' => 'Unknown', 'type' => 'nf_unknown_type' ),
					array( 'key' => 'field_nf_switch_t', 'name' => 'nf_switch_t', 'label' => 'Text', 'type' => 'text' ),
				),
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['wp_rest_server'] = null;

		$find = static fn( array $data ): array => array_column( $data['collections'], null, 'key' )['group_nf_switch'];
		$now  = $find( $this->send( 'GET', 'switch', array(), 200 ) );
		$this->assertSame( array( 'field_nf_Switch_u' => array( 'type' ) ), array_column( $now['fields'], 'reasons', 'key' ) );
		$this->assertSame( array( 'undecided' ), $now['blockers'] );
		$now = $find( $this->send( 'POST', 'switch', array( 'field_key' => 'field_nf_Switch_u', 'decision' => 'unsupported' ), 200 ) );
		$this->assertSame( array( 'unsupported', array() ), array( $now['fields'][0]['decision'], $now['blockers'] ) );
	}
}

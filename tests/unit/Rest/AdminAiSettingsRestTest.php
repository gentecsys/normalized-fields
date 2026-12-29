<?php
/**
 * The AI settings route: access, saving, post type filtering and the call log (WP 4.14c).
 *
 * @package NF
 */

use NFields\Ai\AiSettings;
use NFields\Ai\CallLog;
use NFields\Rest\AdminAiSettingsController;

/**
 * Calls the route through the REST server.
 */
class AdminAiSettingsRestTest extends WP_UnitTestCase {

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		delete_option( AiSettings::OPTION );
		delete_option( CallLog::OPTION );
		delete_option( NFields\Core\PluginSettings::OPTION );
		parent::tear_down();
	}

	/**
	 * Register the route on a fresh server.
	 */
	private function boot(): void {
		$GLOBALS['wp_rest_server'] = null;
		( new AdminAiSettingsController( new AiSettings(), new CallLog() ) )->register();
		rest_get_server();
	}

	/**
	 * Send a request.
	 *
	 * @param string              $method Method.
	 * @param array<string,mixed> $body   JSON body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/nfields/v1/admin/ai/settings' );
		if ( array() !== $body ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Visitors and editors are refused, and nothing is written.
	 */
	public function test_only_administrators(): void {
		$this->boot();
		$this->assertSame( 401, $this->call( 'GET' )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'PUT', array( 'enabled' => '1' ) )->get_status() );
		$this->assertFalse( get_option( AiSettings::OPTION ) );
	}

	/**
	 * Defaults: off, nothing allowed.
	 */
	public function test_defaults_are_off(): void {
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$data = $this->call( 'GET' )->get_data();
		$this->assertSame( '0', $data['settings']['enabled'] );
		$this->assertSame( array(), $data['settings']['post_types'] );
		$this->assertSame( array(), $data['log'] );
		$names = wp_list_pluck( $data['post_types'], 'name' );
		$this->assertContains( 'post', $names );
		$this->assertNotContains( 'attachment', $names );
	}

	/**
	 * Saving keeps known post types and field names only.
	 */
	public function test_save_filters_post_types(): void {
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->call(
			'PUT',
			array(
				'enabled'    => '1',
				'post_types' => array( 'post', 'not_a_type', 'attachment' ),
				'exclude'    => array( 'salary', 'salary', '' ),
				'other'      => 'ignored',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$saved = ( new AiSettings() )->all();
		$this->assertSame( '1', $saved['enabled'] );
		$this->assertSame( array( 'post' ), $saved['post_types'] );
		$this->assertSame( array( 'salary' ), $saved['exclude'] );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
	}

	/**
	 * With no AI provider connected, the response says so: the AI Client existing is not enough.
	 */
	public function test_provider_needs_a_connected_provider(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/ai/settings' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( function_exists( 'wp_ai_client_prompt' ) );
		$this->assertFalse( $response->get_data()['provider'] );
	}

	/**
	 * The log lists the newest first and carries no prompt or value.
	 */
	public function test_log_newest_first(): void {
		$admin = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Ada Admin',
			)
		);
		$log   = new CallLog();
		$log->record( 'fill', $admin, 'post:1', 12, 'ok' );
		$log->record( 'collection', 0, 'collection', null, 'nfields_ai_off' );
		$this->boot();
		wp_set_current_user( $admin );
		$rows = $this->call( 'GET' )->get_data()['log'];
		$this->assertSame( 'collection', $rows[0]['feature'] );
		$this->assertSame( '', $rows[0]['user_name'] );
		$this->assertSame( 'Ada Admin', $rows[1]['user_name'] );
		$this->assertSame( 12, $rows[1]['tokens'] );
		$this->assertSame( array( 'time', 'feature', 'user', 'user_name', 'object', 'tokens', 'status' ), array_keys( $rows[0] ) );
	}

	/**
	 * The AI agents' write switch lives in the AI block: GET shows it, PUT saves it, and a save without it leaves it alone.
	 */
	public function test_agents_write_switch(): void {
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '0', $this->call( 'GET' )->get_data()['ai_writes'] );

		$saved = $this->call( 'PUT', array( 'ai_writes' => '1' ) );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( '1', $saved->get_data()['ai_writes'] );
		$this->assertTrue( NFields\Core\PluginSettings::aiWritesAllowed() );

		$this->call( 'PUT', array( 'enabled' => '1' ) );
		$this->assertTrue( NFields\Core\PluginSettings::aiWritesAllowed() );

		$this->call( 'PUT', array( 'ai_writes' => '0' ) );
		$this->assertFalse( NFields\Core\PluginSettings::aiWritesAllowed() );
	}
}

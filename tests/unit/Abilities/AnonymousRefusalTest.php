<?php
/**
 * Anonymous calls to the `nfields` abilities.
 *
 * @package NF
 */

/**
 * A visitor is refused by every ability over `/wp-abilities/v1`, and the refusal writes nothing.
 */
class AbilitiesAnonymousRefusalTest extends WP_UnitTestCase {

	private const ABILITIES = array(
		'nfields/describe-schema' => 'GET',
		'nfields/health'          => 'GET',
		'nfields/get-fields'      => 'GET',
		'nfields/query'           => 'GET',
		'nfields/count'           => 'GET',
		'nfields/update-fields'   => 'POST',
	);

	/**
	 * A schema-valid input per ability, so a refusal can only come from the permission check.
	 *
	 * @param string $name    Ability name.
	 * @param int    $post_id Post id.
	 * @return array<string,mixed>
	 */
	private function valid_input( string $name, int $post_id ): array {
		return match ( $name ) {
			'nfields/get-fields'    => array(
				'type' => 'post',
				'id'   => (string) $post_id,
			),
			'nfields/query', 'nfields/count' => array( 'post_type' => 'post' ),
			'nfields/update-fields' => array(
				'type'   => 'post',
				'id'     => (string) $post_id,
				'fields' => array( 'title' => 'x' ),
			),
			default            => array(),
		};
	}

	/**
	 * Reset the user and the setting.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		delete_option( NFields\Core\PluginSettings::OPTION );
		parent::tear_down();
	}

	/**
	 * Run one ability over REST.
	 *
	 * @param string              $name   Ability name.
	 * @param string              $method HTTP method.
	 * @param array<string,mixed> $input  Ability input.
	 * @return WP_REST_Response
	 */
	private function run_ability( string $name, string $method, array $input ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/' . $name . '/run' );
		if ( 'GET' === $method ) {
			$request->set_query_params( array( 'input' => $input ) );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'input' => $input ) ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * Row counts of the NF tables and every option and transient row, to compare before and after.
	 *
	 * @return array<string,mixed>
	 */
	private function snapshot(): array {
		global $wpdb;
		$counts = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'nfields_' ) . '%' ) ) as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test snapshot.
			$counts[ $table ] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . esc_sql( $table ) . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name comes from SHOW TABLES.
		}
		ksort( $counts );
		$options = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'nfields\_%' OR option_name LIKE '%transient%' ORDER BY option_name", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- Test snapshot.
		return array(
			'tables'  => $counts,
			'options' => $options,
		);
	}

	/**
	 * Every ability refuses a visitor, even with the write setting on, and nothing is written.
	 */
	public function test_visitor_is_refused_and_nothing_is_written(): void {
		$this->assertTrue( function_exists( 'wp_get_ability' ), 'The Abilities API is core from WordPress 6.9.' );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		( new NFields\Core\PluginSettings() )->update( array( 'ai_writes' => '1' ) );
		wp_set_current_user( 0 );
		$before = $this->snapshot();
		// Positive control: an administrator reaches the read routes, so a refusal is not a broken setup.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->run_ability( 'nfields/describe-schema', 'GET', array() )->get_status() );
		wp_set_current_user( 0 );
		$before = $this->snapshot();
		foreach ( self::ABILITIES as $name => $method ) {
			$input    = $this->valid_input( $name, $post_id );
			$response = $this->run_ability( $name, $method, $input );
			$this->assertContains( $response->get_status(), array( 401, 403 ), $name . ' must refuse a visitor' );
			$this->assertArrayNotHasKey( 'collections', (array) $response->get_data(), $name );
		}
		$this->assertSame( $before, $this->snapshot(), 'A refused call writes no NF row, option or transient.' );
	}

	/**
	 * Every ability is an MCP tool, and its permission callback refuses a visitor but admits an administrator.
	 */
	public function test_permission_callbacks_refuse_visitors(): void {
		$registrar = new NFields\Abilities\Registrar( new NFields\Rest\CollectionsController( new NFields\Acf\LocalRegistry(), new NFields\Rest\Exposure() ), new NFields\Rest\AdminHealthController() );
		( new NFields\Core\PluginSettings() )->update( array( 'ai_writes' => '1' ) );
		wp_set_current_user( 0 );
		foreach ( array( 'canRead', 'canUse', 'canWrite', 'canManage' ) as $check ) {
			$this->assertFalse( $registrar->$check(), $check . ' as a visitor' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( 'canRead', 'canUse', 'canWrite', 'canManage' ) as $check ) {
			$this->assertTrue( $registrar->$check(), $check . ' as an administrator' );
		}
		$this->assertTrue( function_exists( 'wp_get_ability' ), 'The Abilities API is core from WordPress 6.9.' );
		foreach ( array_keys( self::ABILITIES ) as $name ) {
			$meta = wp_get_ability( $name )->get_meta();
			$this->assertSame( 'tool', $meta['mcp']['type'] ?? null, $name );
		}
	}

	/**
	 * Writes stay off for a logged-in user until the setting is on, and the refusal writes nothing.
	 */
	public function test_update_fields_refused_while_writes_are_off(): void {
		$this->assertTrue( function_exists( 'wp_get_ability' ), 'The Abilities API is core from WordPress 6.9.' );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$before   = $this->snapshot();
		$response = $this->run_ability( 'nfields/update-fields', 'POST', $this->valid_input( 'nfields/update-fields', $post_id ) );
		$this->assertContains( $response->get_status(), array( 401, 403 ) );
		$this->assertSame( $before, $this->snapshot() );
	}
}

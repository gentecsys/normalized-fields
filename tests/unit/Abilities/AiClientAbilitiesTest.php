<?php
/**
 * The `nfields` abilities through core's AI Client: declarations and the function-call resolver. No provider, no model.
 *
 * @package NF
 */

use WordPress\AiClient\Tools\DTO\FunctionCall;

/**
 * An AI model reaches the abilities only through core's resolver, with the caller's permissions.
 */
class AiClientAbilitiesTest extends WP_UnitTestCase {

	private const READ = array( 'nfields/describe-schema', 'nfields/get-fields', 'nfields/query', 'nfields/count' );

	/**
	 * Reset the user and the setting.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		delete_option( NFields\Core\PluginSettings::OPTION );
		parent::tear_down();
	}

	/**
	 * Skip when core has no AI Client (older WordPress).
	 */
	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ! class_exists( 'WP_AI_Client_Ability_Function_Resolver' ) ) {
			$this->markTestSkipped( 'This WordPress has no AI Client.' );
		}
	}

	/**
	 * Run one function call through a resolver and return the response payload.
	 *
	 * @param WP_AI_Client_Ability_Function_Resolver $resolver Resolver.
	 * @param string                                 $ability  Ability name.
	 * @param array<string,mixed>                    $args     Call arguments.
	 * @return mixed
	 */
	private function call( WP_AI_Client_Ability_Function_Resolver $resolver, string $ability, array $args ): mixed {
		$name = WP_AI_Client_Ability_Function_Resolver::ability_name_to_function_name( $ability );
		return $resolver->execute_ability( new FunctionCall( 'call-1', $name, $args ) )->getResponse();
	}

	/**
	 * Row counts of every NF table and the NF options and transients.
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
	 * The four read abilities are accepted by the prompt builder, and their function names, descriptions and input
	 * schemas are the ones the resolver and the registered abilities agree on.
	 */
	public function test_read_abilities_are_declared_to_the_prompt_builder(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( self::READ as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertInstanceOf( WP_Ability::class, $ability, $name );
			$this->assertNotSame( '', $ability->get_description(), $name );
			$this->assertNotEmpty( $ability->get_input_schema(), $name );
			$function = WP_AI_Client_Ability_Function_Resolver::ability_name_to_function_name( $name );
			$this->assertSame( 'wpab__' . str_replace( '/', '__', $name ), $function );
			$this->assertSame( $name, WP_AI_Client_Ability_Function_Resolver::function_name_to_ability_name( $function ) );
		}
		$this->assertSame( 'wpab__nfields__count', WP_AI_Client_Ability_Function_Resolver::ability_name_to_function_name( 'nfields/count' ) );
		$builder = wp_ai_client_prompt( 'How many posts are there?' )->using_abilities( ...self::READ );
		$this->assertNotInstanceOf( WP_Error::class, $builder );
	}

	/**
	 * An administrator's function calls return what the abilities return.
	 */
	public function test_administrator_calls_return_the_ability_data(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$resolver = new WP_AI_Client_Ability_Function_Resolver( ...self::READ );

		// The query route needs an exposed collection; a fixed body keeps this test on the resolver path.
		$stub = static function ( $result, $server, $request ) {
			if ( 0 !== strpos( $request->get_route(), '/nfields/v1/query/' ) ) {
				return $result;
			}
			return new WP_REST_Response(
				array(
					'items'        => array( array( 'id' => 7 ) ),
					'total'        => 3,
					'total_capped' => false,
					'next'         => null,
				)
			);
		};
		add_filter( 'rest_pre_dispatch', $stub, 10, 3 );

		$inputs = array(
			'nfields/describe-schema' => array(),
			'nfields/get-fields'      => array(
				'type' => 'post',
				'id'   => (string) $post_id,
			),
			'nfields/query'           => array( 'post_type' => 'post' ),
			'nfields/count'           => array( 'post_type' => 'post' ),
		);
		foreach ( $inputs as $name => $args ) {
			$response = $this->call( $resolver, $name, $args );
			$this->assertIsArray( $response, $name );
			$this->assertArrayNotHasKey( 'error', $response, $name );
			$direct = wp_get_ability( $name )->execute( array() === $args ? null : $args );
			$this->assertEquals( $direct, $response, $name . ' returns the same data as the ability.' );
		}
		$count = $this->call( $resolver, 'nfields/count', array( 'post_type' => 'post' ) );
		remove_filter( 'rest_pre_dispatch', $stub, 10 );
		$this->assertSame( 3, $count['total'] );
	}

	/**
	 * A visitor's function calls are refused by the ability's permission check, and the refusal writes nothing.
	 */
	public function test_visitor_calls_are_refused_and_write_nothing(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		( new NFields\Core\PluginSettings() )->update( array( 'ai_writes' => '1' ) );
		wp_set_current_user( 0 );
		$resolver = new WP_AI_Client_Ability_Function_Resolver( ...self::READ, ...array( 'nfields/update-fields' ) );
		$before   = $this->snapshot();
		$inputs   = array(
			'nfields/describe-schema' => array(),
			'nfields/get-fields'      => array(
				'type' => 'post',
				'id'   => (string) $post_id,
			),
			'nfields/query'           => array( 'post_type' => 'post' ),
			'nfields/count'           => array( 'post_type' => 'post' ),
			'nfields/update-fields'   => array(
				'type'   => 'post',
				'id'     => (string) $post_id,
				'fields' => array( 'title' => 'x' ),
			),
		);
		foreach ( $inputs as $name => $args ) {
			$response = $this->call( $resolver, $name, $args );
			$this->assertIsArray( $response, $name );
			$this->assertSame( 'ability_invalid_permissions', $response['code'] ?? null, $name . ' must refuse a visitor' );
		}
		$this->assertSame( $before, $this->snapshot(), 'A refused call writes no NF row, option or transient.' );
	}

	/**
	 * `nfields/update-fields` is refused when it is not in the resolver's list, and, even when listed, while AI writes are off.
	 */
	public function test_update_fields_needs_the_list_and_the_setting(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$args   = array(
			'type'   => 'post',
			'id'     => (string) $post_id,
			'fields' => array( 'title' => 'x' ),
		);
		$before = $this->snapshot();

		$not_listed = $this->call( new WP_AI_Client_Ability_Function_Resolver( ...self::READ ), 'nfields/update-fields', $args );
		$this->assertSame( 'ability_not_allowed', $not_listed['code'] ?? null );

		$listed = $this->call( new WP_AI_Client_Ability_Function_Resolver( 'nfields/update-fields' ), 'nfields/update-fields', $args );
		$this->assertIsArray( $listed );
		$this->assertArrayHasKey( 'error', $listed, 'AI writes are off.' );
		$this->assertSame( 'ability_invalid_permissions', $listed['code'] ?? null, 'The refusal comes from the permission check, not from the input.' );
		$this->assertSame( $before, $this->snapshot() );
	}
}

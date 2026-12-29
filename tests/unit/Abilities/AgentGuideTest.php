<?php
/**
 * The agent guide.
 *
 * @package NF
 */

use NFields\Abilities\AgentGuide;
use NFields\Acf\LocalRegistry;
use NFields\Rest\AdminAgentGuideController;
use NFields\Rest\CollectionsController;
use NFields\Rest\Exposure;

/**
 * The guide lists the registered `nfields/*` abilities and nothing else, and the committed copy matches the generator.
 */
class AgentGuideTest extends WP_UnitTestCase {

	/**
	 * Reset the user.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Controller under test.
	 *
	 * @return AdminAgentGuideController
	 */
	private function controller(): AdminAgentGuideController {
		return new AdminAgentGuideController( new CollectionsController( new LocalRegistry(), new Exposure() ) );
	}

	/**
	 * Skip without the Abilities API.
	 */
	private function needAbilities(): void {
		if ( ! function_exists( 'wp_get_abilities' ) || array() === AgentGuide::registered() ) {
			$this->markTestSkipped( 'No Abilities API or no NF abilities.' );
		}
	}

	/**
	 * Every registered nfields/* ability has a section, and no other section exists.
	 */
	public function test_lists_every_registered_ability_and_only_those(): void {
		$this->needAbilities();
		$md    = AgentGuide::render( AgentGuide::registered() );
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), 'nfields/' ) ) {
				$names[] = $ability->get_name();
			}
		}
		preg_match_all( '/^### `([^`]+)`$/m', $md, $found );
		sort( $names );
		$sections = $found[1];
		sort( $sections );
		$this->assertSame( $names, $sections );
		$this->assertStringContainsString( 'nfields/describe-schema', $md );
	}

	/**
	 * The committed generic guide equals what the generator prints.
	 */
	public function test_committed_copy_matches_generator(): void {
		$this->needAbilities();
		$file = dirname( __DIR__, 3 ) . '/docs/ai-agents.md';
		$this->assertFileExists( $file );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( file_get_contents( $file ), AgentGuide::render( AgentGuide::registered() ) );
	}

	/**
	 * Write abilities are marked and examples use the required keys.
	 */
	public function test_render_marks_writes_and_builds_examples(): void {
		$md = AgentGuide::render(
			array(
				array(
					'name'          => 'nfields/x',
					'label'         => 'X',
					'description'   => 'Does x.',
					'readonly'      => false,
					'destructive'   => false,
					'input_schema'  => array(
						'type'       => 'object',
						'properties' => array(
							'type' => array( 'enum' => array( 'post', 'term' ) ),
							'id'   => array( 'type' => 'integer' ),
						),
						'required'   => array( 'type', 'id' ),
					),
					'output_schema' => array(),
				),
			)
		);
		$this->assertStringContainsString( '(write)', $md );
		$this->assertStringContainsString( 'Method: `POST`', $md );
		$this->assertStringContainsString( 'Needs: a signed-in user', $md );
		$this->assertSame(
			array(
				'type' => 'post',
				'id'   => 1,
			),
			AgentGuide::example(
				array(
					'properties' => array(
						'type' => array( 'enum' => array( 'post' ) ),
						'id'   => array( 'type' => 'integer' ),
					),
					'required'   => array( 'type', 'id' ),
				)
			)
		);
	}

	/**
	 * Every registered ability names a capability, and deletes use DELETE as core's run route expects.
	 */
	public function test_capabilities_and_methods(): void {
		$this->needAbilities();
		$md = AgentGuide::render( AgentGuide::registered() );
		$this->assertStringNotContainsString( 'Needs: a signed-in user', $md );
		$this->assertMatchesRegularExpression( '/### `nfields\/health`.*?Method: `GET`.*?Needs: manage_options/s', $md );
		if ( str_contains( $md, 'nfields/delete-post-type' ) ) {
			$this->assertMatchesRegularExpression( '/### `nfields\/delete-post-type`.*?Method: `DELETE`/s', $md );
		}
	}

	/**
	 * The route refuses anonymous requests (401) and non-admins (403).
	 */
	public function test_route_refuses_non_admins(): void {
		do_action( 'rest_api_init' );
		$this->controller()->registerRoutes();
		$request = new WP_REST_Request( 'GET', '/nfields/v1/admin/ai/guide' );
		$this->assertSame( 401, rest_do_request( $request )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( '## This site', $response->get_data()['markdown'] );
	}

	/**
	 * The site guide holds none of the AI settings, connector or option values.
	 */
	public function test_site_guide_holds_no_settings_values(): void {
		$this->needAbilities();
		update_option(
			'nfields_ai_settings',
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
				'exclude'    => array( 'secret_field_name_zz' ),
			)
		);
		update_option( 'connectors_ai_anthropic_api_key', 'sk-test-key-zz' );
		update_option( 'blogname', 'Private Blog Name ZZ' );
		$admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'agentguideuserzz',
			)
		);
		wp_set_current_user( $admin );
		$md = $this->controller()->markdown( true, true );
		foreach ( array( 'secret_field_name_zz', 'sk-test-key-zz', 'Private Blog Name ZZ', 'agentguideuserzz' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $md );
		}
		$this->assertStringContainsString( '`post`', $md );
	}
}

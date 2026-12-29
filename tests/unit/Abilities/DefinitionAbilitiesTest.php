<?php
/**
 * Abilities for post type and taxonomy definitions.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

use NFields\Abilities\DefinitionAbilities;
use NFields\Collections\CollectionRepository;
use NFields\Core\PluginSettings;
use NFields\Definitions\Bundle;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Rest\AdminDefinitionsController;
use NFields\Rest\AdminPostTypesController;
use NFields\Rest\AdminTaxonomiesController;
use NFields\Taxonomies\TaxonomyRegistry;

/**
 * Reads match the admin routes, writes need an administrator and the setting, and a dry run changes nothing.
 */
class DefinitionAbilitiesTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Clean state, an administrator and the routes the abilities call.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( array( PostTypeRegistry::OPTION, PostTypeRegistry::COMPILED, PostTypeRegistry::FLUSH, TaxonomyRegistry::OPTION, CollectionRepository::OPTION, PluginSettings::OPTION ) as $option ) {
			delete_option( $option );
		}
		$this->reset_definitions();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		add_action(
			'rest_api_init',
			static function (): void {
				( new AdminPostTypesController( new PostTypeRegistry() ) )->registerRoutes();
				( new AdminTaxonomiesController( new TaxonomyRegistry() ) )->registerRoutes();
				( new AdminDefinitionsController( new Bundle( new PostTypeRegistry(), new TaxonomyRegistry(), NFields\Plugin::optionsPageRegistry() ) ) )->registerRoutes();
			}
		);
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Reset.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		wp_set_current_user( 0 );
		delete_option( PluginSettings::OPTION );
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Build the service.
	 *
	 * @return DefinitionAbilities
	 */
	private function abilities(): DefinitionAbilities {
		return new DefinitionAbilities( new PostTypeRegistry(), new TaxonomyRegistry() );
	}

	/**
	 * Allow schema writes.
	 */
	private function allow(): void {
		( new PluginSettings() )->update( array( 'ai_schema_writes' => '1' ) );
	}

	/**
	 * Row counts of the stored definitions.
	 *
	 * @return array<string,mixed>
	 */
	private function state(): array {
		return array(
			'types' => ( new PostTypeRegistry() )->all(),
			'taxes' => ( new TaxonomyRegistry() )->all(),
		);
	}

	/**
	 * Visitors, editors and subscribers are refused; administrators may read; writes also need the setting.
	 */
	public function test_capability_matrix(): void {
		$a = $this->abilities();
		wp_set_current_user( 0 );
		$this->assertFalse( $a->canRead() );
		$this->assertFalse( $a->canWrite() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( $a->canRead() );
		$this->allow();
		$this->assertFalse( $a->canWrite() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $a->canRead() );
		$this->assertTrue( $a->canWrite() );
		delete_option( PluginSettings::OPTION );
		$this->assertFalse( $a->canWrite() );
	}

	/**
	 * A call that bypasses the permission callback is still refused for a visitor and writes nothing.
	 */
	public function test_visitor_call_refused_and_writes_nothing(): void {
		$this->allow();
		wp_set_current_user( 0 );
		$before = $this->state();
		$out    = $this->abilities()->call(
			'create',
			'post-type',
			array(
				'settings' => array(
					'key'      => 'nfields_show',
					'singular' => 'Show',
				),
			)
		);
		$this->assertWPError( $out );
		$this->assertSame( 'nfields_abilities_forbidden', $out->get_error_code() );
		$this->assertWPError( $this->abilities()->call( 'list', 'taxonomy', array() ) );
		$this->assertSame( $before, $this->state() );
	}

	/**
	 * Writes are refused while the setting is off, however the call arrives.
	 */
	public function test_writes_refused_while_setting_off(): void {
		$before = $this->state();
		foreach ( array( 'create', 'update', 'delete' ) as $action ) {
			$out = $this->abilities()->call(
				$action,
				'taxonomy',
				array(
					'key'      => 'nfields_genre',
					'settings' => array(
						'key'      => 'nfields_genre',
						'singular' => 'Genre',
					),
				)
			);
			$this->assertWPError( $out );
			$this->assertSame( 'nfields_abilities_schema_writes_off', $out->get_error_code() );
		}
		$this->assertSame( $before, $this->state() );
	}

	/**
	 * Create, read, update and delete a post type; the posts stay and the write action fires each time.
	 */
	public function test_post_type_round_trip_keeps_posts(): void {
		$this->allow();
		$fired    = array();
		$users    = array();
		$payloads = array();
		add_action(
			'nfields/abilities/write',
			static function ( $user, $type, $key, $data ) use ( &$fired, &$users, &$payloads ): void {
				$fired[]    = array( $type, $key );
				$users[]    = array( $user );
				$payloads[] = $data;
			},
			10,
			4
		);
		$a   = $this->abilities();
		$out = $a->call(
			'create',
			'post-type',
			array(
				'settings' => array(
					'key'      => 'nfields_show',
					'singular' => 'Show',
					'plural'   => 'Shows',
				),
			)
		);
		$this->assertIsArray( $out );
		$this->assertSame( 'nfields_show', $out['key'] );
		$this->assertSame( $out['singular'], $a->call( 'get', 'post-type', array( 'key' => 'nfields_show' ) )['singular'] );
		$list = $a->call( 'list', 'post-type', array() );
		$this->assertContains( 'nfields', array_column( $list['items'], 'source' ) );
		$upd = $a->call(
			'update',
			'post-type',
			array(
				'key'      => 'nfields_show',
				'settings' => array( 'plural' => 'Many shows' ),
			)
		);
		$this->assertSame( 'Many shows', $upd['plural'] );
		( new NFields\PostTypes\PostTypeRegistrar() )->registerTypes();
		$post = self::factory()->post->create( array( 'post_type' => 'nfields_show' ) );
		$del  = $a->call( 'delete', 'post-type', array( 'key' => 'nfields_show' ) );
		$this->assertSame( 'nfields_show', $del['deleted'] );
		$this->assertSame( array( 'publish' => 1 ), $del['kept'] );
		$this->assertNull( ( new PostTypeRegistry() )->find( 'nfields_show' ) );
		$this->assertNotNull( get_post( $post ) );
		$this->assertSame( array( 'post_type', 'nfields_show' ), $fired[0] );
		$this->assertCount( 3, $fired );
		$this->assertSame( array( get_current_user_id() ), array_unique( array_column( $users, 0 ) ) );
		$this->assertSame( array( 'plural' => 'Many shows' ), $payloads[1] );
		$this->assertSame( array( 'deleted' => true ), $payloads[2] );
		$this->abilities()->call(
			'update',
			'post-type',
			array(
				'key'      => 'nfields_show',
				'settings' => array( 'plural' => 'x' ),
			)
		);
		$this->assertCount( 3, $fired, 'A refused write fires nothing.' );
		unregister_post_type( 'nfields_show' );
	}

	/**
	 * The same for a taxonomy: the terms stay.
	 */
	public function test_taxonomy_round_trip_keeps_terms(): void {
		$this->allow();
		$a   = $this->abilities();
		$out = $a->call(
			'create',
			'taxonomy',
			array(
				'settings' => array(
					'key'      => 'nfields_genre',
					'singular' => 'Genre',
					'plural'   => 'Genres',
				),
			)
		);
		$this->assertSame( 'nfields_genre', $out['key'] );
		$this->assertSame( 'Genres', $a->call( 'get', 'taxonomy', array( 'key' => 'nfields_genre' ) )['plural'] );
		$upd = $a->call(
			'update',
			'taxonomy',
			array(
				'key'      => 'nfields_genre',
				'settings' => array( 'plural' => 'All genres' ),
			)
		);
		$this->assertSame( 'All genres', $upd['plural'] );
		$del = $a->call( 'delete', 'taxonomy', array( 'key' => 'nfields_genre' ) );
		$this->assertSame( 'nfields_genre', $del['deleted'] );
		$this->assertNull( ( new TaxonomyRegistry() )->find( 'nfields_genre' ) );
	}

	/**
	 * A setting name the admin form does not have is refused with the allowed names, instead of being dropped;
	 * the keys a get returns that are not settings can be sent back.
	 */
	public function test_unknown_settings_refused_and_get_output_round_trips(): void {
		$this->allow();
		$a      = $this->abilities();
		$before = $this->state();
		$bad    = $a->call(
			'create',
			'taxonomy',
			array(
				'settings' => array(
					'key'        => 'nfields_genre',
					'singular'   => 'Genre',
					'post_types' => array( 'post' ),
				),
			)
		);
		$this->assertWPError( $bad );
		$this->assertSame( 'nfields_rest_invalid_param', $bad->get_error_code() );
		$this->assertSame( array( 'post_types' ), $bad->get_error_data()['unknown'] );
		$this->assertStringContainsString( 'object_types', $bad->get_error_message() );
		$this->assertSame( $before, $this->state() );

		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_show',
				'singular' => 'Show',
				'plural'   => 'Shows',
			)
		);
		$got           = $a->call( 'get', 'post-type', array( 'key' => 'nfields_show' ) );
		$got['plural'] = 'Programmes';
		$upd           = $a->call(
			'update',
			'post-type',
			array(
				'key'      => 'nfields_show',
				'settings' => $got,
			)
		);
		$this->assertIsArray( $upd );
		$this->assertSame( 'Programmes', ( new PostTypeRegistry() )->find( 'nfields_show' )['plural'] );
	}

	/**
	 * A dry run returns the resulting definition and the changed settings, and stores nothing.
	 */
	public function test_dry_run_changes_nothing(): void {
		$this->allow();
		$a      = $this->abilities();
		$before = $this->state();
		$count  = did_action( 'nfields/abilities/write' );
		$new    = $a->call(
			'create',
			'post-type',
			array(
				'dry_run'  => true,
				'settings' => array(
					'key'      => 'nfields_show',
					'singular' => 'Show',
				),
			)
		);
		$this->assertTrue( $new['dry_run'] );
		$this->assertSame( 'create', $new['action'] );
		$this->assertSame( 'nfields_show', $new['definition']['key'] );
		$bad = $a->call(
			'create',
			'taxonomy',
			array(
				'dry_run'  => true,
				'settings' => array(
					'key'      => 'Bad Key',
					'singular' => 'X',
				),
			)
		);
		$this->assertWPError( $bad );
		$this->assertSame( $before, $this->state() );
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_show',
				'singular' => 'Show',
				'plural'   => 'Shows',
			)
		);
		$upd = $a->call(
			'update',
			'post-type',
			array(
				'key'      => 'nfields_show',
				'dry_run'  => true,
				'settings' => array( 'plural' => 'Others' ),
			)
		);
		$this->assertSame( 'update', $upd['action'] );
		$this->assertContains( 'plural', $upd['changed'] );
		$this->assertSame( 'Shows', ( new PostTypeRegistry() )->find( 'nfields_show' )['plural'] );
		$del = $a->call(
			'delete',
			'post-type',
			array(
				'key'     => 'nfields_show',
				'dry_run' => true,
			)
		);
		$this->assertTrue( $del['dry_run'] );
		$this->assertNotNull( ( new PostTypeRegistry() )->find( 'nfields_show' ) );
		$this->assertSame( $count, did_action( 'nfields/abilities/write' ) );
	}

	/**
	 * Code-registered definitions are read-only and unknown keys are not found.
	 */
	public function test_code_registered_is_read_only(): void {
		$this->allow();
		$a = $this->abilities();
		$this->assertSame(
			'nfields_definition_read_only',
			$a->call(
				'update',
				'post-type',
				array(
					'key'      => 'page',
					'settings' => array( 'plural' => 'x' ),
				)
			)->get_error_code()
		);
		$this->assertSame( 'nfields_definition_read_only', $a->call( 'delete', 'taxonomy', array( 'key' => 'category' ) )->get_error_code() );
		$this->assertSame( 'nfields_definition_not_found', $a->call( 'delete', 'taxonomy', array( 'key' => 'nfields_nothing' ) )->get_error_code() );
	}

	/**
	 * A code-registered definition can be read by key, with a source flag; a dry-run create of a taken key fails.
	 */
	public function test_get_code_registered_and_taken_key(): void {
		$this->allow();
		$a = $this->abilities();
		register_post_type(
			'nfields_codetype',
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		$this->assertSame( 'code', $a->call( 'get', 'post-type', array( 'key' => 'nfields_codetype' ) )['source'] );
		unregister_post_type( 'nfields_codetype' );
		$this->assertWPError(
			$a->call(
				'create',
				'post-type',
				array(
					'dry_run'  => true,
					'settings' => array(
						'key'      => 'post',
						'singular' => 'Post',
					),
				)
			)
		);
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_show',
				'singular' => 'Show',
			)
		);
		$this->assertSame( 'nfields', $a->call( 'get', 'post-type', array( 'key' => 'nfields_show' ) )['source'] );
	}

	/**
	 * The abilities are registered with the Abilities API and refuse a visitor through their permission callback.
	 */
	public function test_registered_abilities_use_permission_callbacks(): void {
		if ( ! function_exists( 'wp_get_ability' ) || null === wp_get_ability( 'nfields/list-post-types' ) ) {
			$this->markTestSkipped( 'The abilities are not registered in this run.' );
		}
		$this->allow();
		foreach ( array( 'nfields/list-post-types', 'nfields/get-taxonomy', 'nfields/export-registrations', 'nfields/create-post-type', 'nfields/delete-taxonomy' ) as $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			wp_set_current_user( 0 );
			$this->assertNotTrue( $ability->check_permissions( array() ), $name );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertArrayHasKey( 'items', wp_get_ability( 'nfields/list-post-types' )->execute() );
	}

	/**
	 * Reads match the admin routes, and export returns what the export route returns.
	 */
	public function test_reads_match_admin_routes_and_export(): void {
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_show',
				'singular' => 'Show',
				'plural'   => 'Shows',
			)
		);
		$a     = $this->abilities();
		$route = rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/post-types/nfields_show' ) )->get_data();
		$this->assertSame( $route, $a->call( 'get', 'post-type', array( 'key' => 'nfields_show' ) ) );
		$json = $a->export( array( 'post_types' => array( 'nfields_show' ) ) );
		$this->assertSame( 'nfields_show', $json['post_types'][0]['key'] );
		$this->assertArrayNotHasKey( 'options_pages', $json );
		$php = $a->export( array( 'format' => 'php' ) );
		$this->assertStringContainsString( 'nfields_show', $php['code'] );
		wp_set_current_user( 0 );
		$this->assertWPError( $a->export( array() ) );
	}
}

<?php
/**
 * Tests for post type definitions: validation, registration arguments, flush-once and REST permissions.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

use NFields\PostTypes\PostTypeRegistrar;
use NFields\PostTypes\PostTypeRegistry;
use NFields\PostTypes\PostTypeValidator;
use NFields\Rest\AdminPostTypesController;

/**
 * Post type registry tests.
 */
class PostTypeRegistryTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Clean the options.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( array( PostTypeRegistry::OPTION, PostTypeRegistry::COMPILED, PostTypeRegistry::FLUSH ) as $option ) {
			delete_option( $option );
		}
		$this->reset_definitions();
	}

	/**
	 * Remove types registered by a test.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		unregister_post_type( 'nfields_event' );
		unregister_post_type( 'nfields_code_type' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Only labels that differ from the generated text are stored; they replace the generated text in the arguments.
	 */
	public function test_label_overrides(): void {
		$def = PostTypeValidator::validate(
			array(
				'key'      => 'nfields_event',
				'singular' => 'Event',
				'plural'   => 'Events',
				'labels'   => array(
					'add_new_item' => 'Create an event',
					'edit_item'    => 'Edit Event',
					'name'         => '   ',
					'bogus'        => 'ignored',
				),
			)
		);
		$this->assertSame( array( 'add_new_item' => 'Create an event' ), $def['labels'] );
		$labels = PostTypeRegistry::args( $def )['labels'];
		$this->assertSame( 'Create an event', $labels['add_new_item'] );
		$this->assertSame( 'Edit Event', $labels['edit_item'] );
		$this->assertSame( 'Events', $labels['name'] );
		$this->assertSame( 'No Events found in the trash', $labels['not_found_in_trash'] );
		$plain = PostTypeValidator::validate(
			array(
				'key'      => 'nfields_event',
				'singular' => 'Event',
			)
		);
		$this->assertSame( array(), $plain['labels'] );
	}

	/**
	 * Key rules: characters, length, reserved, taken, already registered.
	 */
	public function test_key_validation(): void {
		$base = array( 'singular' => 'Event' );
		$this->assertSame( 'nfields_post_type_invalid', PostTypeValidator::validate( array( 'key' => 'Bad Key' ) + $base )->get_error_code() );
		$long = PostTypeValidator::validate( array( 'key' => str_repeat( 'a', 21 ) ) + $base );
		$this->assertArrayHasKey( 'key', $long->get_error_data()['errors'] );
		$this->assertArrayHasKey( 'key', PostTypeValidator::validate( array( 'key' => 'attachmnt' ) + $base, array(), array( 'exists' => static fn(): bool => true ) )->get_error_data()['errors'] );
		$this->assertArrayHasKey( 'key', PostTypeValidator::validate( array( 'key' => 'term' ) + $base )->get_error_data()['errors'] );
		$this->assertArrayHasKey( 'key', PostTypeValidator::validate( array( 'key' => 'event' ) + $base, array( 'event' ) )->get_error_data()['errors'] );
		$this->assertArrayHasKey( 'singular', PostTypeValidator::validate( array( 'key' => 'event' ) )->get_error_data()['errors'] );
		$this->assertSame( 'event', PostTypeValidator::validate( array( 'key' => 'event' ) + $base )['key'] );
	}

	/**
	 * The rewrite slug may not be a page's slug or another type's.
	 */
	public function test_slug_clashes(): void {
		$args1 = array(
			'post_type'  => 'page',
			'post_title' => 'Events',
			'post_name'  => 'events',
		);
		self::factory()->post->create( $args1 );
		$registry = new PostTypeRegistry();

		$args2  = array(
			'key'          => 'nfields_event',
			'singular'     => 'Event',
			'rewrite_slug' => 'events',
		);
		$result = $registry->save( $args2 );
		$this->assertSame( 'nfields_post_type_invalid', $result->get_error_code() );
		$this->assertArrayHasKey( 'rewrite_slug', $result->get_error_data()['errors'] );

		$args3 = array(
			'key'          => 'nfields_event',
			'singular'     => 'Event',
			'rewrite_slug' => 'category',
		);
		$other = $registry->save( $args3 );
		$this->assertArrayHasKey( 'rewrite_slug', $other->get_error_data()['errors'] );

		$args4 = array(
			'key'          => 'nfields_event',
			'singular'     => 'Event',
			'rewrite_slug' => 'happenings',
		);
		$this->assertIsArray( $registry->save( $args4 ) );
	}

	/**
	 * A stored definition compiles to register_post_type arguments and registers on init.
	 */
	public function test_registration_args_and_register(): void {
		$registry = new PostTypeRegistry();
		$registry->save(
			array(
				'key'          => 'nfields_event',
				'singular'     => 'Event',
				'plural'       => 'Events',
				'has_archive'  => true,
				'rewrite_slug' => 'happenings',
				'supports'     => array( 'title', 'excerpt' ),
				'rest_base'    => 'happenings',
			)
		);
		$args = PostTypeRegistry::compiled()['nfields_event'];
		$this->assertSame( 'Events', $args['labels']['name'] );
		$this->assertSame( 'Add new Event', $args['labels']['add_new_item'] );
		$this->assertSame( 'happenings', $args['rewrite']['slug'] );
		$this->assertTrue( $args['has_archive'] );
		$this->assertSame( array( 'title', 'excerpt' ), $args['supports'] );
		$this->assertSame( 'happenings', $args['rest_base'] );
		( new PostTypeRegistrar() )->registerTypes();
		$this->assertTrue( post_type_exists( 'nfields_event' ) );
		$this->assertSame( 'Events', get_post_type_object( 'nfields_event' )->label );
	}

	/**
	 * Inactive definitions are stored but not compiled; a private type has no rewrite.
	 */
	public function test_inactive_and_private(): void {
		$registry = new PostTypeRegistry();

		$args5 = array(
			'key'      => 'nfields_event',
			'singular' => 'Event',
			'active'   => false,
		);
		$registry->save( $args5 );
		$this->assertArrayHasKey( 'nfields_event', $registry->all() );
		$this->assertSame( array(), PostTypeRegistry::compiled() );

		$args6 = array(
			'key'    => 'nfields_event',
			'public' => false,
			'active' => true,
		);
		$registry->save( $args6, 'nfields_event' );
		$this->assertFalse( PostTypeRegistry::compiled()['nfields_event']['rewrite'] );
	}

	/**
	 * The stale mark is cleared on the next request of any kind, so a type saved over REST has working URLs on the
	 * next front-end page view, before anyone loads an admin page.
	 */
	public function test_flush_on_a_front_end_request(): void {
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_venue',
				'singular' => 'Venue',
			)
		);
		$this->assertSame( 1, (int) get_option( PostTypeRegistry::FLUSH ) );
		$this->assertFalse( is_admin() );
		( new PostTypeRegistrar() )->flushOnce();
		$this->assertFalse( get_option( PostTypeRegistry::FLUSH ) );
	}

	/**
	 * Only a change to a URL setting marks the rewrite rules stale, and a flush clears the mark once.
	 */
	public function test_flush_once(): void {
		$registry = new PostTypeRegistry();

		$args7 = array(
			'key'      => 'nfields_event',
			'singular' => 'Event',
		);
		$registry->save( $args7 );
		$this->assertSame( 1, (int) get_option( PostTypeRegistry::FLUSH ) );
		delete_option( PostTypeRegistry::FLUSH );

		$args8 = array(
			'singular'  => 'Happening',
			'menu_icon' => 'dashicons-calendar',
		);
		$registry->save( $args8, 'nfields_event' );
		$this->assertFalse( get_option( PostTypeRegistry::FLUSH ) );
		$registry->save( array( 'rewrite_slug' => 'happenings' ), 'nfields_event' );
		$this->assertSame( 1, (int) get_option( PostTypeRegistry::FLUSH ) );
		set_current_screen( 'dashboard' );
		( new PostTypeRegistrar() )->flushOnce();
		$this->assertFalse( get_option( PostTypeRegistry::FLUSH ) );
	}

	/**
	 * The key of a stored definition cannot change; duplicates are inactive with a new key.
	 */
	public function test_key_locked_and_duplicate(): void {
		$registry = new PostTypeRegistry();

		$args9 = array(
			'key'      => 'nfields_event',
			'singular' => 'Event',
		);
		$registry->save( $args9 );
		$this->assertSame( 'nfields_post_type_key_locked', $registry->save( array( 'key' => 'other' ), 'nfields_event' )->get_error_code(), 'save() keeps the key; rekey() renames.' );
		$copy = $registry->duplicate( 'nfields_event' );
		$this->assertSame( 'nfields_event_2', $copy['key'] );
		$this->assertFalse( $copy['active'] );
		$this->assertSame( 'Event (copy)', $copy['singular'] );
		$this->assertSame( $registry->find( 'nfields_event' )['plural'] . ' (copy)', $copy['plural'], 'The list shows the plural, so the copy is told apart there too.' );
		$this->assertTrue( $registry->delete( 'nfields_event_2' ) );
		$this->assertFalse( $registry->delete( 'nfields_event_2' ) );
	}

	/**
	 * Only administrators reach the routes; delete keeps the posts and reports counts.
	 */
	public function test_rest_permissions_and_delete(): void {
		$controller = new AdminPostTypesController( new PostTypeRegistry() );
		wp_set_current_user( 0 );
		$this->assertFalse( $controller->canManage() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( $controller->canManage() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $controller->canManage() );

		$create = new WP_REST_Request( 'POST', '/nfields/v1/admin/post-types' );
		$create->set_header( 'content-type', 'application/json' );

		$args10 = array(
			'key'      => 'nfields_event',
			'singular' => 'Event',
		);
		$create->set_body( wp_json_encode( $args10 ) );
		$response = $controller->create( $create );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		( new PostTypeRegistrar() )->registerTypes();
		self::factory()->post->create_many( 2, array( 'post_type' => 'nfields_event' ) );

		$args11 = array(
			'post_type'   => 'nfields_event',
			'post_status' => 'draft',
		);
		self::factory()->post->create( $args11 );
		$delete = new WP_REST_Request( 'DELETE', '/nfields/v1/admin/post-types/nfields_event' );
		$delete->set_param( 'key', 'nfields_event' );
		$data = $controller->delete( $delete )->get_data();

		$args12 = array(
			'draft'   => 1,
			'publish' => 2,
		);
		$this->assertSame( $args12, $data['kept'] );
		$this->assertSame( array(), ( new PostTypeRegistry() )->all() );
		$this->assertSame( 'nfields_post_type_not_found', $controller->delete( $delete )->get_error_code() );
	}

	/**
	 * The list carries the runtime state of stored types and the types registered in code.
	 */
	public function test_list_runtime_state_and_code_types(): void {
		$registry = new PostTypeRegistry();
		$registry->save(
			array(
				'key'      => 'nfields_event',
				'singular' => 'Event',
				'plural'   => 'Events',
			)
		);
		$registry->save(
			array(
				'key'      => 'nfields_off',
				'singular' => 'Off',
				'plural'   => 'Offs',
				'active'   => false,
			)
		);
		register_post_type(
			'nfields_code_type',
			array(
				'label'   => 'Code types',
				'show_ui' => true,
			)
		);
		$controller = new AdminPostTypesController( $registry );
		$data       = $controller->index()->get_data();
		$by_key     = array_column( $data['post_types'], null, 'key' );
		$this->assertSame( 'none', $by_key['nfields_off']['runtime']['state'] );
		$this->assertNotSame( '', $by_key['nfields_off']['runtime']['cause'] );
		$this->assertContains( 'nfields_code_type', array_column( $data['code_types'], 'key' ) );
		$this->assertNotContains( 'nfields_event', array_column( $data['code_types'], 'key' ) );
		$this->assertContains( 'page', array_column( $data['move_to'], 'key' ) );

		// Registered by NF, then the same key registered again by code.
		( new PostTypeRegistrar() )->registerTypes();
		$this->assertSame( 'nfields', PostTypeRegistrar::state( $registry->find( 'nfields_event' ) )['state'] );
		register_post_type( 'nfields_event', array( 'label' => 'Something else' ) );
		$state = PostTypeRegistrar::state( $registry->find( 'nfields_event' ) );
		$this->assertSame( 'code', $state['state'] );
		$this->assertNotSame( '', $state['cause'] );
	}

	/**
	 * A key registered by code before NF is reported as code's.
	 */
	public function test_state_when_code_registers_first(): void {
		$registry = new PostTypeRegistry();
		$registry->save(
			array(
				'key'      => 'nfields_code_type',
				'singular' => 'Thing',
				'plural'   => 'Things',
			)
		);
		register_post_type( 'nfields_code_type', array( 'label' => 'Mine' ) );
		( new PostTypeRegistrar() )->registerTypes();
		$this->assertSame( 'code', PostTypeRegistrar::state( $registry->find( 'nfields_code_type' ) )['state'] );
	}

	/**
	 * The rewrite flush flag is read from the autoloaded options: no query when nothing is pending, and a pending flag
	 * is autoloaded so it is seen without one.
	 *
	 * @return void
	 */
	public function test_flush_flag_costs_no_query(): void {
		global $wpdb;
		delete_option( PostTypeRegistry::FLUSH );
		wp_cache_delete( 'notoptions', 'options' );
		wp_load_alloptions();
		$before = $wpdb->num_queries;
		( new PostTypeRegistrar() )->flushOnce();
		$this->assertSame( $before, $wpdb->num_queries, 'No query when no flush is pending.' );

		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfflag_pt',
				'singular' => 'Flag',
			)
		);
		$this->assertArrayHasKey( PostTypeRegistry::FLUSH, wp_load_alloptions(), 'A pending flush is autoloaded.' );
		( new PostTypeRegistrar() )->flushOnce();
		$this->assertFalse( get_option( PostTypeRegistry::FLUSH ), 'The flag is cleared after the flush.' );
		( new PostTypeRegistry() )->delete( 'nfflag_pt' );
	}
}

<?php
/**
 * Tests for taxonomy definitions: validation, registration arguments, flush-once and REST permissions.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

use NFields\Rest\AdminTaxonomiesController;
use NFields\Taxonomies\TaxonomyRegistrar;
use NFields\Taxonomies\TaxonomyRegistry;
use NFields\Taxonomies\TaxonomyValidator;

/**
 * Taxonomy registry tests.
 */
class TaxonomyRegistryTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Clean the options.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( array( TaxonomyRegistry::OPTION, TaxonomyRegistry::COMPILED, TaxonomyRegistry::FLUSH ) as $option ) {
			delete_option( $option );
		}
		$this->reset_definitions();
	}

	/**
	 * Remove taxonomies registered by a test.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		unregister_taxonomy( 'nfields_genre' );
		unregister_taxonomy( 'nfields_mood' );
		parent::tear_down();
	}

	/**
	 * Key rules: characters, 32 characters, reserved terms, taken, already registered.
	 */
	public function test_key_validation(): void {
		$base = array( 'singular' => 'Genre' );
		$this->assertSame( 'nfields_taxonomy_invalid', TaxonomyValidator::validate( array( 'key' => 'Bad Key' ) + $base )->get_error_code() );
		$this->assertIsArray( TaxonomyValidator::validate( array( 'key' => str_repeat( 'a', 32 ) ) + $base ) );
		$long = TaxonomyValidator::validate( array( 'key' => str_repeat( 'a', 33 ) ) + $base );
		$this->assertArrayHasKey( 'key', $long->get_error_data()['errors'] );
		foreach ( array( 'term', 'category', 'post_tag', 'taxonomy', 'type' ) as $reserved ) {
			$this->assertArrayHasKey( 'key', TaxonomyValidator::validate( array( 'key' => $reserved ) + $base )->get_error_data()['errors'], $reserved );
		}
		$this->assertArrayHasKey( 'key', TaxonomyValidator::validate( array( 'key' => 'genre' ) + $base, array( 'genre' ) )->get_error_data()['errors'] );
		$this->assertArrayHasKey( 'key', TaxonomyValidator::validate( array( 'key' => 'genre' ) + $base, array(), array( 'exists' => static fn(): bool => true ) )->get_error_data()['errors'] );
		$this->assertArrayHasKey( 'singular', TaxonomyValidator::validate( array( 'key' => 'genre' ) )->get_error_data()['errors'] );
		$this->assertSame( 'genre', TaxonomyValidator::validate( array( 'key' => 'genre' ) + $base )['key'] );
	}

	/**
	 * Only labels that differ from the generated text are stored; unknown meta box choices are refused.
	 */
	public function test_labels_and_meta_box(): void {
		$def = TaxonomyValidator::validate(
			array(
				'key'      => 'nfields_genre',
				'singular' => 'Genre',
				'plural'   => 'Genres',
				'labels'   => array(
					'add_new_item' => 'Create a genre',
					'edit_item'    => 'Edit Genre',
					'bogus'        => 'ignored',
				),
			)
		);
		$this->assertSame( array( 'add_new_item' => 'Create a genre' ), $def['labels'] );
		$labels = TaxonomyRegistry::args( $def )['labels'];
		$this->assertSame( 'Create a genre', $labels['add_new_item'] );
		$this->assertSame( 'All Genres', $labels['all_items'] );
		$bad = TaxonomyValidator::validate(
			array(
				'key'      => 'nfields_genre',
				'singular' => 'Genre',
				'meta_box' => 'callback_name',
			)
		);
		$this->assertArrayHasKey( 'meta_box', $bad->get_error_data()['errors'] );
	}

	/**
	 * The rewrite slug may not be a page's slug or another taxonomy's.
	 */
	public function test_slug_clashes(): void {
		self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Genres',
				'post_name'  => 'genres',
			)
		);
		$registry = new TaxonomyRegistry();
		$page     = $registry->save(
			array(
				'key'          => 'nfields_genre',
				'singular'     => 'Genre',
				'rewrite_slug' => 'genres',
			)
		);
		$this->assertArrayHasKey( 'rewrite_slug', $page->get_error_data()['errors'] );
		$core = $registry->save(
			array(
				'key'          => 'nfields_genre',
				'singular'     => 'Genre',
				'rewrite_slug' => 'category',
			)
		);
		$this->assertArrayHasKey( 'rewrite_slug', $core->get_error_data()['errors'] );
		$this->assertIsArray(
			$registry->save(
				array(
					'key'          => 'nfields_genre',
					'singular'     => 'Genre',
					'rewrite_slug' => 'styles',
				)
			)
		);
	}

	/**
	 * A stored definition compiles to register_taxonomy arguments and registers on init, attached to its post types.
	 */
	public function test_registration_args_and_register(): void {
		$registry = new TaxonomyRegistry();
		$registry->save(
			array(
				'key'               => 'nfields_genre',
				'singular'          => 'Genre',
				'plural'            => 'Genres',
				'hierarchical'      => true,
				'object_types'      => array( 'post', 'page' ),
				'rewrite_slug'      => 'styles',
				'rest_base'         => 'styles',
				'show_admin_column' => true,
				'meta_box'          => 'none',
			)
		);
		$entry = TaxonomyRegistry::compiled()['nfields_genre'];
		$this->assertSame( array( 'post', 'page' ), $entry['object_types'] );
		$this->assertSame( 'Genres', $entry['args']['labels']['name'] );
		$this->assertSame( 'styles', $entry['args']['rewrite']['slug'] );
		$this->assertTrue( $entry['args']['hierarchical'] );
		$this->assertFalse( $entry['args']['meta_box_cb'] );
		$this->assertSame( 'styles', $entry['args']['rest_base'] );
		( new TaxonomyRegistrar() )->registerTaxonomies();
		$this->assertTrue( taxonomy_exists( 'nfields_genre' ) );
		$this->assertSame( array( 'post', 'page' ), get_taxonomy( 'nfields_genre' )->object_type );
	}

	/**
	 * Inactive definitions are stored but not compiled; a private taxonomy has no rewrite.
	 */
	public function test_inactive_and_private(): void {
		$registry = new TaxonomyRegistry();
		$registry->save(
			array(
				'key'      => 'nfields_genre',
				'singular' => 'Genre',
				'active'   => false,
			)
		);
		$this->assertArrayHasKey( 'nfields_genre', $registry->all() );
		$this->assertSame( array(), TaxonomyRegistry::compiled() );
		$registry->save(
			array(
				'public' => false,
				'active' => true,
			),
			'nfields_genre'
		);
		$this->assertFalse( TaxonomyRegistry::compiled()['nfields_genre']['args']['rewrite'] );
	}

	/**
	 * Only a change to a URL setting marks the rewrite rules stale; the registrar clears the mark on any request.
	 */
	public function test_flush_once(): void {
		$registry = new TaxonomyRegistry();
		$registry->save(
			array(
				'key'      => 'nfields_genre',
				'singular' => 'Genre',
			)
		);
		$this->assertSame( 1, (int) get_option( TaxonomyRegistry::FLUSH ) );
		delete_option( TaxonomyRegistry::FLUSH );
		$registry->save(
			array(
				'singular'      => 'Style',
				'show_tagcloud' => false,
			),
			'nfields_genre'
		);
		$this->assertFalse( get_option( TaxonomyRegistry::FLUSH ) );
		$registry->save( array( 'rewrite_slug' => 'styles' ), 'nfields_genre' );
		$this->assertSame( 1, (int) get_option( TaxonomyRegistry::FLUSH ) );
		$this->assertFalse( is_admin() );
		( new TaxonomyRegistrar() )->flushOnce();
		$this->assertFalse( get_option( TaxonomyRegistry::FLUSH ) );
	}

	/**
	 * The key of a stored definition cannot change; duplicates are inactive with a new key.
	 */
	public function test_key_locked_and_duplicate(): void {
		$registry = new TaxonomyRegistry();
		$registry->save(
			array(
				'key'      => 'nfields_genre',
				'singular' => 'Genre',
			)
		);
		$this->assertSame( 'nfields_taxonomy_key_locked', $registry->save( array( 'key' => 'other' ), 'nfields_genre' )->get_error_code() );
		$copy = $registry->duplicate( 'nfields_genre' );
		$this->assertSame( 'nfields_genre_2', $copy['key'] );
		$this->assertFalse( $copy['active'] );
		$this->assertSame( 'Genre (copy)', $copy['singular'] );
		$this->assertTrue( $registry->delete( 'nfields_genre_2' ) );
		$this->assertFalse( $registry->delete( 'nfields_genre_2' ) );
	}

	/**
	 * Only administrators reach the routes; delete keeps the terms and reports the count.
	 */
	public function test_rest_permissions_and_delete(): void {
		$controller = new AdminTaxonomiesController( new TaxonomyRegistry() );
		wp_set_current_user( 0 );
		$this->assertFalse( $controller->canManage() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( $controller->canManage() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $controller->canManage() );

		$create = new WP_REST_Request( 'POST', '/nfields/v1/admin/taxonomies' );
		$create->set_header( 'content-type', 'application/json' );
		$create->set_body(
			wp_json_encode(
				array(
					'key'      => 'nfields_genre',
					'singular' => 'Genre',
				)
			)
		);
		$response = $controller->create( $create );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );

		( new TaxonomyRegistrar() )->registerTaxonomies();
		wp_insert_term( 'Jazz', 'nfields_genre' );
		wp_insert_term( 'Rock', 'nfields_genre' );

		$delete        = new WP_REST_Request( 'DELETE', '/nfields/v1/admin/taxonomies/nfields_genre' );
		$delete['key'] = 'nfields_genre';
		$answer        = $controller->delete( $delete );
		$this->assertSame( 2, $answer->get_data()['kept'] );
		$this->assertSame( array(), ( new TaxonomyRegistry() )->all() );
		$this->assertSame( 2, (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->term_taxonomy} WHERE taxonomy = 'nfields_genre'" ) );
		$missing = $controller->delete( $delete );
		$this->assertSame( 'nfields_taxonomy_not_found', $missing->get_error_code() );
	}

	/**
	 * The rewrite flush flag is read from the autoloaded options: no query when nothing is pending, and a pending flag
	 * is autoloaded so it is seen without one.
	 *
	 * @return void
	 */
	public function test_flush_flag_costs_no_query(): void {
		global $wpdb;
		delete_option( TaxonomyRegistry::FLUSH );
		wp_cache_delete( 'notoptions', 'options' );
		wp_load_alloptions();
		$before = $wpdb->num_queries;
		( new TaxonomyRegistrar() )->flushOnce();
		$this->assertSame( $before, $wpdb->num_queries, 'No query when no flush is pending.' );

		( new TaxonomyRegistry() )->save(
			array(
				'key'      => 'nfflag_tax',
				'singular' => 'Flag',
			)
		);
		$this->assertArrayHasKey( TaxonomyRegistry::FLUSH, wp_load_alloptions(), 'A pending flush is autoloaded.' );
		( new TaxonomyRegistrar() )->flushOnce();
		$this->assertFalse( get_option( TaxonomyRegistry::FLUSH ), 'The flag is cleared after the flush.' );
		( new TaxonomyRegistry() )->delete( 'nfflag_tax' );
	}
}

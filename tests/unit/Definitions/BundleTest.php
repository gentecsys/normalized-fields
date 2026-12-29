<?php
/**
 * Tests for exporting and importing definitions as NF JSON.
 *
 * @package NF
 */

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NFields\Admin\OptionsPageRegistry;
use NFields\Definitions\Bundle;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Taxonomies\TaxonomyRegistry;

/**
 * Bundle tests.
 */
class BundleTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Registries.
	 *
	 * @var PostTypeRegistry
	 */
	private PostTypeRegistry $types;

	/**
	 * Registries.
	 *
	 * @var TaxonomyRegistry
	 */
	private TaxonomyRegistry $taxonomies;

	/**
	 * Registries.
	 *
	 * @var OptionsPageRegistry
	 */
	private OptionsPageRegistry $pages;

	/**
	 * Empty definitions.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		$this->types      = new PostTypeRegistry();
		$this->taxonomies = new TaxonomyRegistry();
		$this->pages      = new OptionsPageRegistry();
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * The service under test.
	 *
	 * @return Bundle
	 */
	private function bundle(): Bundle {
		return new Bundle( $this->types, $this->taxonomies, $this->pages );
	}

	/**
	 * Store one of each kind.
	 *
	 * @return void
	 */
	private function seed(): void {
		$this->assertIsArray(
			$this->types->save(
				array(
					'key'      => 'nfields_book',
					'singular' => 'Book',
					'plural'   => 'Books',
				)
			)
		);
		$this->assertIsArray(
			$this->taxonomies->save(
				array(
					'key'      => 'nfields_genre',
					'singular' => 'Genre',
					'plural'   => 'Genres',
				)
			)
		);
		$this->assertIsArray(
			$this->pages->save(
				array(
					'title' => 'Site settings',
					'slug'  => 'nfields-site-settings',
				)
			)
		);
	}

	/**
	 * Export, wipe, import: the stored definitions come back identical.
	 */
	public function test_round_trip_is_identical(): void {
		$this->seed();
		$before = array( $this->types->all(), $this->taxonomies->all(), $this->pages->stored() );
		$bundle = json_decode( (string) wp_json_encode( $this->bundle()->export() ), true );
		$this->assertSame( 1, $bundle['nfields_schema_version'] );
		$this->assertSame( array(), $bundle['collections'] );

		$this->reset_definitions();
		$this->assertSame( array(), $this->types->all() );
		$result = $this->bundle()->apply( $bundle, array() );
		$this->assertSame( array(), $result['errors'] );
		$this->assertCount( 3, $result['saved'] );
		$this->assertEquals( $before, array( $this->types->all(), $this->taxonomies->all(), $this->pages->stored() ) );
	}

	/**
	 * Selection limits what is exported.
	 */
	public function test_selection(): void {
		$this->seed();
		$out = $this->bundle()->export( array( 'taxonomies' => array() ) );
		$this->assertArrayHasKey( 'taxonomies', $out );
		$this->assertArrayNotHasKey( 'post_types', $out );
		$this->assertArrayNotHasKey( 'options_pages', $out );
		$out = $this->bundle()->export( array( 'post_types' => array( 'nope' ) ) );
		$this->assertArrayNotHasKey( 'post_types', $out );
	}

	/**
	 * Preview reports new, identical and changed items, with the settings that differ.
	 */
	public function test_preview_statuses(): void {
		$this->seed();
		$bundle                              = $this->bundle()->export();
		$bundle['post_types'][0]['singular'] = 'Tome';
		$bundle['taxonomies'][0]['key']      = 'nfields_mood';
		$preview                             = $this->bundle()->preview( $bundle );
		$this->assertTrue( $preview['valid'] );
		$by = array();
		foreach ( $preview['items'] as $item ) {
			$by[ $item['kind'] . ':' . $item['key'] ] = $item;
		}
		$this->assertSame( 'changed', $by['post_types:nfields_book']['status'] );
		$this->assertContains( 'singular', $by['post_types:nfields_book']['changes'] );
		$this->assertSame( 'new', $by['taxonomies:nfields_mood']['status'] );
		$this->assertSame( 'identical', $by['options_pages:nfields-site-settings']['status'] );
		$this->assertSame( 'skip', $by['post_types:nfields_book']['action'] );
	}

	/**
	 * A changed item is skipped, replaced or imported under a new key, as chosen.
	 */
	public function test_conflict_choices(): void {
		$this->seed();
		$bundle                              = $this->bundle()->export( array( 'post_types' => array() ) );
		$bundle['post_types'][0]['singular'] = 'Tome';

		$result = $this->bundle()->apply( $bundle, array() );
		$this->assertSame( array( 'post_types:nfields_book' ), $result['skipped'] );
		$this->assertSame( 'Book', $this->types->find( 'nfields_book' )['singular'] );

		$result = $this->bundle()->apply( $bundle, array( 'post_types:nfields_book' => 'replace' ) );
		$this->assertSame( array( 'post_types:nfields_book' ), $result['saved'] );
		$this->assertSame( 'Tome', $this->types->find( 'nfields_book' )['singular'] );

		$result = $this->bundle()->apply(
			$bundle,
			array(
				'post_types:nfields_book' => array(
					'action' => 'new_key',
					'key'    => 'nfields_tome',
				),
			)
		);
		$this->assertSame( array( 'post_types:nfields_tome' ), $result['saved'] );
		$this->assertNotNull( $this->types->find( 'nfields_tome' ) );
		$this->assertNotNull( $this->types->find( 'nfields_book' ) );
	}

	/**
	 * One invalid item stops the whole import before anything is written.
	 */
	public function test_invalid_item_writes_nothing(): void {
		$bundle = array(
			'nfields_schema_version' => 1,
			'post_types'             => array(
				array(
					'key'      => 'nfields_ok',
					'singular' => 'Ok',
				),
				array(
					'key'      => 'Bad Key',
					'singular' => 'Bad',
				),
			),
		);
		$result = $this->bundle()->apply( $bundle, array() );
		$this->assertArrayHasKey( 'post_types:badkey', $result['errors'] );
		$this->assertSame( array(), $result['saved'] );
		$this->assertSame( array(), $this->types->all() );
	}

	/**
	 * A new key must be given and must be free; two items cannot claim one key.
	 */
	public function test_new_key_and_duplicates(): void {
		$this->seed();
		$bundle = $this->bundle()->export( array( 'post_types' => array() ) );
		$result = $this->bundle()->apply( $bundle, array( 'post_types:nfields_book' => 'new_key' ) );
		$this->assertArrayHasKey( 'post_types:nfields_book', $result['errors'] );
		$result = $this->bundle()->apply(
			$bundle,
			array(
				'post_types:nfields_book' => array(
					'action' => 'new_key',
					'key'    => 'nfields_book',
				),
			)
		);
		$this->assertArrayHasKey( 'post_types:nfields_book', $result['errors'] );

		$twice  = array(
			'nfields_schema_version' => 1,
			'post_types'             => array(
				array(
					'key'      => 'nfields_dup',
					'singular' => 'A',
				),
				array(
					'key'      => 'nfields_dup',
					'singular' => 'B',
				),
			),
		);
		$result = $this->bundle()->apply( $twice, array() );
		$this->assertNotSame( array(), $result['errors'] );
		$this->assertNull( $this->types->find( 'nfields_dup' ) );
	}

	/**
	 * Files from another format or version are refused.
	 */
	public function test_version_check(): void {
		$this->assertSame( 'nfields_bundle_version', $this->bundle()->preview( array( 'post_types' => array() ) )->get_error_code() );
		$this->assertSame(
			'nfields_bundle_invalid',
			$this->bundle()->preview(
				array(
					'nfields_schema_version' => 1,
					'taxonomies'             => 'x',
				)
			)->get_error_code()
		);
	}

	/**
	 * A key that code already registered is invalid in the preview and writes nothing.
	 */
	public function test_registered_key_clash_is_caught_up_front(): void {
		register_post_type( 'nfields_code_type', array( 'public' => true ) );
		$bundle  = array(
			'nfields_schema_version' => 1,
			'post_types'             => array(
				array(
					'key'      => 'nfields_fresh',
					'singular' => 'Fresh',
				),
				array(
					'key'      => 'nfields_code_type',
					'singular' => 'Code',
				),
			),
		);
		$preview = $this->bundle()->preview( $bundle );
		$this->assertFalse( $preview['valid'] );
		$this->assertSame( 'new', $preview['items'][0]['status'] );
		$this->assertNotSame( array(), $preview['items'][1]['errors'] );
		$result = $this->bundle()->apply( $bundle, array() );
		$this->assertArrayHasKey( 'post_types:nfields_code_type', $result['errors'] );
		$this->assertNull( $this->types->find( 'nfields_fresh' ) );
		unregister_post_type( 'nfields_code_type' );
	}

	/**
	 * A registered NF post type with its own query variable comes back identical, and a copy under a new key says
	 * which settings clash.
	 */
	public function test_registered_type_with_query_var_round_trips(): void {
		$this->assertIsArray(
			$this->types->save(
				array(
					'key'          => 'nfields_car',
					'singular'     => 'Car',
					'plural'       => 'Cars',
					'public'       => true,
					'rewrite_slug' => 'cars',
					'query_var'    => 'cars',
				)
			)
		);
		register_post_type(
			'nfields_car',
			array(
				'public'    => true,
				'rewrite'   => array( 'slug' => 'cars' ),
				'query_var' => 'cars',
			)
		);
		$bundle  = $this->bundle()->export( array( 'post_types' => array( 'nfields_car' ) ) );
		$preview = $this->bundle()->preview( $bundle );
		$this->assertSame( 'identical', $preview['items'][0]['status'], implode( ' ', $preview['items'][0]['errors'] ) );
		$result = $this->bundle()->apply(
			$bundle,
			array(
				'post_types:nfields_car' => array(
					'action' => 'new_key',
					'key'    => 'nfields_car_copy',
				),
			)
		);
		$this->assertSame( array( 'This query variable is already in use.' ), array_values( array_filter( $result['errors']['post_types:nfields_car'], static fn( string $m ): bool => str_contains( $m, 'query variable' ) ) ) );
		$this->assertNull( $this->types->find( 'nfields_car_copy' ) );
		unregister_post_type( 'nfields_car' );
	}

	/**
	 * An invalid change to a stored item does not block the rest when it is skipped.
	 */
	public function test_skipped_invalid_item_does_not_block(): void {
		$this->seed();
		$bundle                              = $this->bundle()->export( array( 'post_types' => array() ) );
		$bundle['post_types'][0]['singular'] = '';
		$bundle['taxonomies']                = array(
			array(
				'key'      => 'nfields_mood',
				'singular' => 'Mood',
			),
		);
		$this->assertTrue( $this->bundle()->preview( $bundle )['valid'] );
		$result = $this->bundle()->apply( $bundle, array() );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( array( 'taxonomies:nfields_mood' ), $result['saved'] );
		$result = $this->bundle()->apply( $bundle, array( 'post_types:nfields_book' => 'replace' ) );
		$this->assertArrayHasKey( 'post_types:nfields_book', $result['errors'] );
	}

	/**
	 * REST: administrators only; preview then import.
	 */
	public function test_rest_routes(): void {
		$this->seed();
		$request = new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/export' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'no-store', (string) ( $response->get_headers()['Cache-Control'] ?? '' ) );
		$bundle = $response->get_data();
		$this->assertArrayHasKey( 'post_types', $bundle );

		$request = new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/import/preview' );
		$request->set_body_params( array( 'bundle' => $bundle ) );
		$this->assertSame( 'identical', rest_do_request( $request )->get_data()['items'][0]['status'] );

		$bundle['post_types'][] = array(
			'key'      => 'Bad Key',
			'singular' => 'Bad',
		);
		$request                = new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/import' );
		$request->set_body_params( array( 'bundle' => $bundle ) );
		$this->assertSame( 422, rest_do_request( $request )->get_status() );
	}
}

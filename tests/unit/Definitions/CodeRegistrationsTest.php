<?php
/**
 * Tests for items registered in code.
 *
 * @package NF
 */

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NFields\Admin\OptionsPageRegistry;
use NFields\Definitions\Bundle;
use NFields\Definitions\CodeRegistrations;
use NFields\PostTypes\PostTypeRegistrar;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Taxonomies\TaxonomyRegistrar;
use NFields\Taxonomies\TaxonomyRegistry;

/**
 * CodeRegistrations tests.
 */
class CodeRegistrationsTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Post types.
	 *
	 * @var PostTypeRegistry
	 */
	private PostTypeRegistry $types;

	/**
	 * Service under test.
	 *
	 * @var CodeRegistrations
	 */
	private CodeRegistrations $code;

	/**
	 * Empty definitions and one type and taxonomy.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		delete_option( CodeRegistrations::OPTION );
		delete_option( CodeRegistrations::SNAPSHOTS );
		CodeRegistrations::forget();
		$this->types = new PostTypeRegistry();
		$taxes       = new TaxonomyRegistry();
		$pages       = new OptionsPageRegistry();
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
			$taxes->save(
				array(
					'key'          => 'nfields_genre',
					'singular'     => 'Genre',
					'plural'       => 'Genres',
					'object_types' => array( 'nfields_book' ),
				)
			)
		);
		$this->code = new CodeRegistrations( new Bundle( $this->types, $taxes, $pages ), $pages );
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		delete_option( CodeRegistrations::OPTION );
		delete_option( CodeRegistrations::SNAPSHOTS );
		CodeRegistrations::forget();
		unregister_taxonomy( 'nfields_genre' );
		unregister_post_type( 'nfields_book' );
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * Marked items are no longer registered by NF.
	 */
	public function test_marked_items_are_not_registered_by_nf(): void {
		$moved = $this->code->mark( array( 'post_types' => array( 'nfields_book' ) ), 'my-theme' );
		$this->assertSame(
			array(
				array(
					'kind' => 'post_types',
					'key'  => 'nfields_book',
				),
			),
			$moved
		);
		$this->assertTrue( CodeRegistrations::marked( 'post_types', 'nfields_book' ) );
		$this->assertFalse( CodeRegistrations::marked( 'taxonomies', 'nfields_genre' ) );

		( new PostTypeRegistrar() )->registerTypes();
		( new TaxonomyRegistrar() )->registerTaxonomies();
		$this->assertFalse( post_type_exists( 'nfields_book' ) );
		$this->assertTrue( taxonomy_exists( 'nfields_genre' ) );
	}

	/**
	 * Code that registers the type first is confirmed and never doubled.
	 */
	public function test_code_registration_is_confirmed(): void {
		$this->code->mark( array(), 'my-theme' );
		$count = 0;
		add_action(
			'registered_post_type',
			static function ( string $type ) use ( &$count ): void {
				if ( 'nfields_book' === $type ) {
					++$count;
				}
			}
		);
		register_post_type( 'nfields_book', array( 'label' => 'Code books' ) );
		( new PostTypeRegistrar() )->registerTypes();
		( new PostTypeRegistrar() )->registerFallbacks();
		$this->assertSame( 'confirmed', $this->code->status( 'post_types', 'nfields_book' ) );
		$this->assertSame( 1, $count );
		$this->assertSame( 'Code books', get_post_type_object( 'nfields_book' )->label );
		$this->assertSame( 'code', PostTypeRegistrar::state( $this->types->find( 'nfields_book' ) )['state'] );
		$this->assertStringContainsString( 'Moved to code', PostTypeRegistrar::state( $this->types->find( 'nfields_book' ) )['cause'] );
	}

	/**
	 * When no code registers a marked type NF registers it and reports it missing.
	 */
	public function test_missing_code_falls_back_to_nf(): void {
		$this->code->mark( array(), 'my-theme' );
		( new PostTypeRegistrar() )->registerTypes();
		( new TaxonomyRegistrar() )->registerTaxonomies();
		$this->assertFalse( post_type_exists( 'nfields_book' ) );
		( new PostTypeRegistrar() )->registerFallbacks();
		( new TaxonomyRegistrar() )->registerFallbacks();
		$this->assertTrue( post_type_exists( 'nfields_book' ) );
		$this->assertTrue( taxonomy_exists( 'nfields_genre' ) );
		$this->assertSame( 'missing', $this->code->status( 'taxonomies', 'nfields_genre' ) );
		$this->assertSame( 'missing', $this->code->status( 'post_types', 'nfields_book' ) );
		$state = PostTypeRegistrar::state( $this->types->find( 'nfields_book' ) );
		$this->assertSame( 'nfields', $state['state'] );
		$this->assertStringContainsString( 'no theme or plugin code registered it', $state['cause'] );
	}

	/**
	 * The report names settings changed since the export, and taking back clears the mark.
	 */
	public function test_report_shows_changes_and_take_back(): void {
		$this->code->mark( array( 'post_types' => array( 'nfields_book' ) ), 'my-theme' );
		$this->assertSame( array(), $this->code->report()[0]['changed'] );
		$edited = array(
			'singular' => 'Novel',
			'plural'   => 'Novels',
		) + $this->types->find( 'nfields_book' );
		$this->assertIsArray( $this->types->save( $edited, 'nfields_book' ) );
		$report = $this->code->report();
		$this->assertContains( 'plural', $report[0]['changed'] );
		$this->assertSame( 'my-theme', $report[0]['domain'] );

		$back = $this->code->takeBack( array( 'post_types' => array( 'nfields_book' ) ) );
		$this->assertCount( 1, $back );
		$this->assertFalse( CodeRegistrations::marked( 'post_types', 'nfields_book' ) );
		$this->assertSame( array(), $this->code->report() );
	}

	/**
	 * Editors cannot use the routes.
	 */
	public function test_routes_need_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		do_action( 'rest_api_init' );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/definitions/code' ) )->get_status() );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/move-to-code' ) )->get_status() );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/take-back' ) )->get_status() );
	}

	/**
	 * With nothing marked the registrars run no query.
	 */
	public function test_no_query_when_nothing_is_marked(): void {
		wp_load_alloptions();
		CodeRegistrations::forget();
		$before = get_num_queries();
		CodeRegistrations::marked( 'post_types', 'nfields_book' );
		CodeRegistrations::marked( 'taxonomies', 'nfields_genre' );
		$this->assertSame( $before, get_num_queries() );
	}

	/**
	 * The REST routes mark, report and take back.
	 */
	public function test_rest_routes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/move-to-code' );
		$request->set_body_params(
			array(
				'selection'   => array( 'post_types' => array( 'nfields_book' ) ),
				'text_domain' => 'my-theme',
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'register_post_type', (string) $response->get_data()['code'] );
		$this->assertTrue( CodeRegistrations::marked( 'post_types', 'nfields_book' ) );

		$status = rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/definitions/code' ) );
		$this->assertSame( 'nfields_book', $status->get_data()['items'][0]['key'] );

		$back = new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/take-back' );
		$back->set_body_params( array( 'selection' => array( 'post_types' => array( 'nfields_book' ) ) ) );
		$this->assertCount( 1, rest_do_request( $back )->get_data()['taken_back'] );
		$this->assertFalse( CodeRegistrations::marked( 'post_types', 'nfields_book' ) );
	}

	/**
	 * Records load as arrays; an object in the option is never created.
	 */
	public function test_records_hold_no_objects(): void {
		$records = new ReflectionMethod( CodeRegistrations::class, 'records' );
		$array   = array( 'post_types' => array( 'nfields_book' => array( 'hash' => 'x' ) ) );
		update_option( CodeRegistrations::OPTION, $array, true );
		CodeRegistrations::forget();
		$this->assertSame( $array, $records->invoke( null ) );

		update_option( CodeRegistrations::OPTION, array( 'post_types' => array( 'nfields_book' => new ArrayObject() ) ), true );
		CodeRegistrations::forget();
		$this->assertInstanceOf( '__PHP_Incomplete_Class', $records->invoke( null )['post_types']['nfields_book'] );
		CodeRegistrations::forget();
	}
}

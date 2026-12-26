<?php
/**
 * Tests for items registered in code.
 *
 * @package NF
 */

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NF\Admin\OptionsPageRegistry;
use NF\Definitions\Bundle;
use NF\Definitions\CodeRegistrations;
use NF\PostTypes\PostTypeRegistrar;
use NF\PostTypes\PostTypeRegistry;
use NF\Taxonomies\TaxonomyRegistrar;
use NF\Taxonomies\TaxonomyRegistry;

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
		$this->types = new PostTypeRegistry();
		$taxes       = new TaxonomyRegistry();
		$pages       = new OptionsPageRegistry();
		$this->assertIsArray(
			$this->types->save(
				array(
					'key'      => 'nf_book',
					'singular' => 'Book',
					'plural'   => 'Books',
				)
			)
		);
		$this->assertIsArray(
			$taxes->save(
				array(
					'key'          => 'nf_genre',
					'singular'     => 'Genre',
					'plural'       => 'Genres',
					'object_types' => array( 'nf_book' ),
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
		unregister_taxonomy( 'nf_genre' );
		unregister_post_type( 'nf_book' );
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * Marked items are no longer registered by NF.
	 */
	public function test_marked_items_are_not_registered_by_nf(): void {
		$moved = $this->code->mark( array( 'post_types' => array( 'nf_book' ) ), 'my-theme' );
		$this->assertSame( array( array( 'kind' => 'post_types', 'key' => 'nf_book' ) ), $moved ); // phpcs:ignore Universal.Arrays.MultipleArraysInOneLine -- Test.
		$this->assertTrue( CodeRegistrations::marked( 'post_types', 'nf_book' ) );
		$this->assertFalse( CodeRegistrations::marked( 'taxonomies', 'nf_genre' ) );

		( new PostTypeRegistrar() )->registerTypes();
		( new TaxonomyRegistrar() )->registerTaxonomies();
		$this->assertFalse( post_type_exists( 'nf_book' ) );
		$this->assertTrue( taxonomy_exists( 'nf_genre' ) );
	}

	/**
	 * Code that registers the type first is confirmed and never doubled.
	 */
	public function test_code_registration_is_confirmed(): void {
		$this->code->mark( array(), 'my-theme' );
		register_post_type( 'nf_book', array( 'label' => 'Books' ) );
		( new PostTypeRegistrar() )->registerTypes();
		( new PostTypeRegistrar() )->registerFallbacks();
		$this->assertSame( 'confirmed', $this->code->status( 'post_types', 'nf_book' ) );
		$this->assertSame( 'Books', get_post_type_object( 'nf_book' )->label );
	}

	/**
	 * When no code registers a marked type NF registers it and reports it missing.
	 */
	public function test_missing_code_falls_back_to_nf(): void {
		$this->code->mark( array( 'post_types' => array( 'nf_book' ) ), 'my-theme' );
		( new PostTypeRegistrar() )->registerTypes();
		( new PostTypeRegistrar() )->registerFallbacks();
		$this->assertTrue( post_type_exists( 'nf_book' ) );
		$this->assertSame( 'missing', $this->code->status( 'post_types', 'nf_book' ) );
	}

	/**
	 * The report names settings changed since the export, and taking back clears the mark.
	 */
	public function test_report_shows_changes_and_take_back(): void {
		$this->code->mark( array( 'post_types' => array( 'nf_book' ) ), 'my-theme' );
		$this->assertSame( array(), $this->code->report()[0]['changed'] );
		$this->assertIsArray( $this->types->save( array( 'singular' => 'Novel', 'plural' => 'Novels' ) + $this->types->find( 'nf_book' ), 'nf_book' ) ); // phpcs:ignore Universal.Arrays.MultipleArraysInOneLine -- Test.
		$report = $this->code->report();
		$this->assertContains( 'plural', $report[0]['changed'] );
		$this->assertSame( 'my-theme', $report[0]['domain'] );

		$back = $this->code->takeBack( array( 'post_types' => array( 'nf_book' ) ) );
		$this->assertCount( 1, $back );
		$this->assertFalse( CodeRegistrations::marked( 'post_types', 'nf_book' ) );
		$this->assertSame( array(), $this->code->report() );
	}

	/**
	 * The REST routes mark, report and take back.
	 */
	public function test_rest_routes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( 'POST', '/nf/v1/admin/definitions/move-to-code' );
		$request->set_body_params(
			array(
				'selection'   => array( 'post_types' => array( 'nf_book' ) ),
				'text_domain' => 'my-theme',
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'register_post_type', (string) $response->get_data()['code'] );
		$this->assertTrue( CodeRegistrations::marked( 'post_types', 'nf_book' ) );

		$status = rest_do_request( new WP_REST_Request( 'GET', '/nf/v1/admin/definitions/code' ) );
		$this->assertSame( 'nf_book', $status->get_data()['items'][0]['key'] );

		$back = new WP_REST_Request( 'POST', '/nf/v1/admin/definitions/take-back' );
		$back->set_body_params( array( 'selection' => array( 'post_types' => array( 'nf_book' ) ) ) );
		$this->assertCount( 1, rest_do_request( $back )->get_data()['taken_back'] );
		$this->assertFalse( CodeRegistrations::marked( 'post_types', 'nf_book' ) );
	}
}

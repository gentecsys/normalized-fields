<?php
/**
 * Tests for the PHP export of definitions.
 *
 * @package NF
 */

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NF\Admin\OptionsPageRegistry;
use NF\Definitions\Bundle;
use NF\Definitions\PhpExporter;
use NF\PostTypes\PostTypeRegistry;
use NF\Taxonomies\TaxonomyRegistry;

/**
 * PhpExporter tests.
 */
class PhpExporterTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Empty definitions.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * A stored bundle with one of each kind.
	 *
	 * @return array<string,mixed>
	 */
	private function bundle(): array {
		$types = new PostTypeRegistry();
		$taxes = new TaxonomyRegistry();
		$pages = new OptionsPageRegistry();
		$this->assertIsArray(
			$types->save(
				array(
					'key'      => 'nf_book',
					'singular' => "Reader's Book",
					'plural'   => 'Books',
					'supports' => array( 'title', 'editor' ),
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
		$this->assertIsArray(
			$pages->save(
				array(
					'title' => 'Site settings',
					'slug'  => 'nf-site-settings',
				)
			)
		);
		return ( new Bundle( $types, $taxes, $pages ) )->export();
	}

	/**
	 * The file is valid PHP, translates labels with the given text domain and guards every call.
	 */
	public function test_emits_valid_guarded_php(): void {
		$code = ( new PhpExporter() )->emit( $this->bundle(), 'my-theme', 'my_registrations' );
		$this->assertNotFalse( token_get_all( $code, TOKEN_PARSE ) );
		$this->assertStringContainsString( "if ( ! function_exists( 'my_registrations' ) )", $code );
		$this->assertStringContainsString( "add_action( 'init', 'my_registrations' )", $code );
		$this->assertStringContainsString( "if ( ! post_type_exists( 'nf_book' ) )", $code );
		$this->assertStringContainsString( "if ( ! taxonomy_exists( 'nf_genre' ) )", $code );
		$this->assertStringContainsString( "__( 'Books', 'my-theme' )", $code );
		$this->assertStringContainsString( "__( 'Add new Genre', 'my-theme' )", $code );
		$this->assertStringContainsString( "Reader\\'s Book", $code );
		$this->assertStringContainsString( 'acf_add_options_page( array(', $code );
		$this->assertStringContainsString( "__( 'Site settings', 'my-theme' )", $code );
		$this->assertStringNotContainsString( 'normalized-fields', $code );
	}

	/**
	 * Loaded, the code registers a post type and taxonomy whose arguments match what NF registers.
	 */
	public function test_loaded_code_registers_matching_objects(): void {
		$code = ( new PhpExporter() )->emit( $this->bundle(), 'my-theme', 'nf_test_registrations' );
		$file = wp_tempnam( 'nf-registrations.php' );
		file_put_contents( $file, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->assertFalse( post_type_exists( 'nf_book' ) );
		require $file;
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture.
		nf_test_registrations();

		$object = get_post_type_object( 'nf_book' );
		$this->assertNotNull( $object );
		$expected = PostTypeRegistry::compiled()['nf_book'];
		$this->assertSame( $expected['label'], $object->label );
		$this->assertSame( $expected['public'], $object->public );
		$this->assertSame( $expected['show_in_rest'], $object->show_in_rest );
		$this->assertSame( $expected['labels']['add_new_item'], $object->labels->add_new_item );
		$this->assertSame( array( 'title', 'editor' ), array_keys( array_filter( get_all_post_type_supports( 'nf_book' ) ) ) );
		$this->assertTrue( taxonomy_exists( 'nf_genre' ) );
		$this->assertSame( array( 'nf_book' ), get_taxonomy( 'nf_genre' )->object_type );

		unregister_taxonomy( 'nf_genre' );
		unregister_post_type( 'nf_book' );
	}

	/**
	 * Names are cleaned so they can sit in a function name and a string literal.
	 */
	public function test_names_are_cleaned(): void {
		$this->assertSame( 'mythemex', PhpExporter::clean( "My Theme';x", 'z' ) );
		$this->assertSame( 'x', PhpExporter::clean( "';()", 'x' ) );
		$code = ( new PhpExporter() )->emit( $this->bundle(), "a'b", "f-n';" );
		$this->assertNotFalse( token_get_all( $code, TOKEN_PARSE ) );
		$this->assertStringContainsString( 'function f_n()', $code );
	}
}

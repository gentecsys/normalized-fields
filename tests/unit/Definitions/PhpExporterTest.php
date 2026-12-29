<?php
/**
 * Tests for the PHP export of definitions.
 *
 * @package NF
 */

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NFields\Admin\OptionsPageRegistry;
use NFields\Definitions\Bundle;
use NFields\Definitions\PhpExporter;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Taxonomies\TaxonomyRegistry;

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
		unregister_taxonomy( 'nfields_genre' );
		unregister_post_type( 'nfields_book' );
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
					'key'      => 'nfields_book',
					'singular' => "Reader's Book",
					'plural'   => 'Books',
					'supports' => array( 'title', 'editor' ),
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
		$this->assertIsArray(
			$pages->save(
				array(
					'title' => 'Site settings',
					'slug'  => 'nfields-site-settings',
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
		$this->assertStringContainsString( "if ( ! function_exists( 'nfields_my_registrations' ) )", $code );
		$this->assertStringContainsString( "add_action( 'init', 'nfields_my_registrations' )", $code );
		$this->assertStringContainsString( "if ( ! post_type_exists( 'nfields_book' ) )", $code );
		$this->assertStringContainsString( "if ( ! taxonomy_exists( 'nfields_genre' ) )", $code );
		$this->assertStringContainsString( "__( 'Books', 'my-theme' )", $code );
		$this->assertStringContainsString( "__( 'Add new Genre', 'my-theme' )", $code );
		$this->assertStringContainsString( "Reader\\'s Book", $code );
		$this->assertStringContainsString( 'acf_add_options_page(', $code );
		$this->assertStringContainsString( "__( 'Site settings', 'my-theme' )", $code );
		$this->assertStringNotContainsString( 'normalized-fields', $code );
	}

	/**
	 * Loaded, the code registers a post type and taxonomy whose arguments match what NF registers.
	 */
	public function test_loaded_code_registers_matching_objects(): void {
		$code = ( new PhpExporter() )->emit( $this->bundle(), 'my-theme', 'nfields_test_registrations' );
		$file = wp_tempnam( 'nfields-registrations.php' );
		file_put_contents( $file, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->assertFalse( post_type_exists( 'nfields_book' ) );
		require $file;
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture.
		nfields_test_registrations();

		$object = get_post_type_object( 'nfields_book' );
		$this->assertNotNull( $object );
		$expected = PostTypeRegistry::compiled()['nfields_book'];
		$this->assertSame( $expected['label'], $object->label );
		$this->assertSame( $expected['public'], $object->public );
		$this->assertSame( $expected['show_in_rest'], $object->show_in_rest );
		$this->assertSame( $expected['labels']['add_new_item'], $object->labels->add_new_item );
		$supports = array_keys( array_filter( get_all_post_type_supports( 'nfields_book' ) ) );
		$this->assertContains( 'title', $supports );
		$this->assertContains( 'editor', $supports );
		$this->assertNotContains( 'thumbnail', $supports );
		$this->assertTrue( taxonomy_exists( 'nfields_genre' ) );
		$this->assertSame( array( 'nfields_book' ), get_taxonomy( 'nfields_genre' )->object_type );

		$this->assertNotFalse( has_action( 'init', 'nfields_test_registrations' ) );
	}

	/**
	 * Names are cleaned so they can sit in a function name and a string literal.
	 */
	public function test_names_are_cleaned(): void {
		$this->assertSame( 'mythemex', PhpExporter::clean( "My Theme';x", 'z' ) );
		$this->assertSame( 'x', PhpExporter::clean( "';()", 'x' ) );
		$code = ( new PhpExporter() )->emit( $this->bundle(), "a'b", "f-n';" );
		$this->assertNotFalse( token_get_all( $code, TOKEN_PARSE ) );
		$this->assertStringContainsString( 'function nfields_f_n()', $code );
	}

	/**
	 * Inactive pages are left out; a page with a parent becomes a sub page and a top-level one has no parent.
	 */
	public function test_options_pages(): void {
		$bundle = array(
			'options_pages' => array(
				array(
					'slug'  => 'nfields-top',
					'title' => 'Top page',
				),
				array(
					'slug'   => 'nfields-child',
					'title'  => 'Child page',
					'parent' => 'nfields-top',
				),
				array(
					'slug'   => 'nfields-off',
					'title'  => 'Off page',
					'active' => false,
				),
			),
		);
		$code   = ( new PhpExporter() )->emit( $bundle, 'my-theme' );
		$this->assertStringContainsString( 'acf_add_options_page(', $code );
		$this->assertStringContainsString( 'acf_add_options_sub_page(', $code );
		$this->assertStringNotContainsString( 'nfields-off', $code );
		$this->assertSame( 1, substr_count( $code, "'parent_slug'" ) );
		$this->assertStringContainsString( "__( 'Child page', 'my-theme' )", $code );
		// Empty texts are left out so ACF keeps its default button text and message.
		$this->assertStringNotContainsString( "'update_button'", $code );
		$this->assertStringNotContainsString( "'updated_message'", $code );
		$custom = ( new PhpExporter() )->emit(
			array(
				'options_pages' => array(
					array(
						'slug'          => 'nfields-top',
						'title'         => 'Top page',
						'update_button' => 'Save settings',
					),
				),
			),
			'my-theme'
		);
		$this->assertStringContainsString( "__( 'Save settings', 'my-theme' )", $custom );
	}

	/**
	 * The emitted file passes phpcs (WordPress standard, theme text domain) when phpcs is installed.
	 */
	public function test_output_passes_phpcs(): void {
		$phpcs = dirname( __DIR__, 3 ) . '/vendor/bin/phpcs';
		if ( ! is_file( $phpcs ) ) {
			$this->markTestSkipped( 'phpcs is not installed.' );
		}
		$file = wp_tempnam( 'nfields-registrations.php' );
		file_put_contents( $file, ( new PhpExporter() )->emit( $this->bundle(), 'my-theme' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$out = array();
		$rc  = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $file ) . ' 2>&1', $out, $rc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Test only.
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
		$out = array();
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $phpcs ) . ' --standard=WordPress --exclude=WordPress.WP.I18n,WordPress.NamingConventions.PrefixAllGlobals,WordPress.Files.FileName -q ' . escapeshellarg( $file ) . ' 2>&1', $out, $rc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Test only.
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture.
		if ( false !== stripos( implode( ' ', $out ), 'does not exist' ) ) {
			$this->markTestSkipped( 'The WordPress standard is not installed for phpcs.' );
		}
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
	}

	/**
	 * The route needs manage_options, defaults the text domain to the theme, cleans the function name and honours the selection.
	 */
	public function test_rest_route(): void {
		$this->bundle();
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/export/php' );
		$request->set_body_params(
			array(
				'selection' => array( 'post_types' => array( 'nfields_book' ) ),
				'function'  => "x';y",
			)
		);
		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( $request )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'inc/nfields-registrations.php', $data['target'] );
		$this->assertSame( PhpExporter::clean( get_stylesheet(), 'default' ), $data['text_domain'] );
		$this->assertStringContainsString( 'function nfields_xy()', $data['code'] );
		$this->assertStringContainsString( 'nfields_book', $data['code'] );
		$this->assertStringNotContainsString( 'nfields_genre', $data['code'] );
	}

	/**
	 * Inactive post types and taxonomies are not written, and sub pages come after top-level pages.
	 */
	public function test_inactive_items_are_left_out(): void {
		$bundle = array(
			'post_types'    => array(
				array(
					'key'      => 'nfields_off_type',
					'singular' => 'Off',
					'plural'   => 'Offs',
					'active'   => false,
				),
			),
			'taxonomies'    => array(
				array(
					'key'      => 'nfields_off_tax',
					'singular' => 'Off',
					'plural'   => 'Offs',
					'active'   => false,
				),
			),
			'options_pages' => array(
				array(
					'slug'   => 'nfields-child',
					'title'  => 'Child',
					'parent' => 'nfields-top',
				),
				array(
					'slug'  => 'nfields-top',
					'title' => 'Top',
				),
			),
		);
		$code   = ( new PhpExporter() )->emit( $bundle, 'my-theme' );
		$this->assertStringNotContainsString( 'nfields_off_type', $code );
		$this->assertStringNotContainsString( 'nfields_off_tax', $code );
		$this->assertLessThan( strpos( $code, 'acf_add_options_sub_page' ), strpos( $code, 'acf_add_options_page' ) );
	}
}

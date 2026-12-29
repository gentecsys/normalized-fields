<?php
/**
 * Tests for wp nfields post-type and wp nfields taxonomy export and import.
 *
 * @package NF
 */

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';
require_once dirname( __DIR__ ) . '/Core/JobCommandTestCli.php';

use NFields\Admin\OptionsPageRegistry;
use NFields\Definitions\Bundle;
use NFields\Definitions\DefinitionsCommand;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Taxonomies\TaxonomyRegistry;

/**
 * Command tests.
 */
class DefinitionsCommandTest extends WP_UnitTestCase {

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
	 * Files to delete.
	 *
	 * @var string[]
	 */
	private array $files = array();

	/**
	 * Empty definitions and two stored items.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		$this->types      = new PostTypeRegistry();
		$this->taxonomies = new TaxonomyRegistry();
		$this->types->save(
			array(
				'key'      => 'nfields_book',
				'singular' => 'Book',
				'plural'   => 'Books',
			)
		);
		$this->taxonomies->save(
			array(
				'key'      => 'nfields_genre',
				'singular' => 'Genre',
				'plural'   => 'Genres',
			)
		);
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * Run one command method and return what it wrote.
	 *
	 * @param string               $kind   post_types or taxonomies.
	 * @param string               $method export or import.
	 * @param string[]             $args   Arguments.
	 * @param array<string,string> $assoc  Flags.
	 * @return string[]
	 */
	private function run_cmd( string $kind, string $method, array $args = array(), array $assoc = array() ): array {
		WP_CLI::$lines = array();
		$cmd           = new DefinitionsCommand( $kind, new Bundle( $this->types, $this->taxonomies, new OptionsPageRegistry() ) );
		try {
			$cmd->$method( $args, $assoc );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
		return WP_CLI::$lines;
	}

	/**
	 * A temporary file name.
	 *
	 * @return string
	 */
	private function tmp(): string {
		$file          = wp_tempnam( 'nfdef' );
		$this->files[] = $file;
		return $file;
	}

	/**
	 * JSON export of one kind prints only that kind; a missing key warns.
	 */
	public function test_export_json_one_kind(): void {
		$lines = $this->run_cmd( 'post_types', 'export', array( 'nfields_book', 'nope' ) );
		$this->assertSame( 'Warning: No stored post type with the key nope.', $lines[0] );
		$bundle = json_decode( $lines[1], true );
		$this->assertSame( 'nfields_book', $bundle['post_types'][0]['key'] );
		$this->assertArrayNotHasKey( 'taxonomies', $bundle );
	}

	/**
	 * Nothing to export is an error.
	 */
	public function test_export_nothing_is_an_error(): void {
		$lines = $this->run_cmd( 'taxonomies', 'export', array( 'nope' ) );
		$this->assertSame( 'Error: There is no taxonomy to export.', end( $lines ) );
	}

	/**
	 * PHP export is valid PHP with the chosen text domain.
	 */
	public function test_export_php(): void {
		$lines = $this->run_cmd(
			'taxonomies',
			'export',
			array(),
			array(
				'format'      => 'php',
				'text-domain' => 'my-theme',
			)
		);
		$code  = $lines[0];
		$this->assertNotEmpty( token_get_all( $code, TOKEN_PARSE ) );
		$this->assertStringContainsString( "'my-theme'", $code );
		$this->assertStringContainsString( 'register_taxonomy', $code );
		$this->assertStringNotContainsString( 'register_post_type', $code );
	}

	/**
	 * A bad format is refused.
	 */
	public function test_export_bad_format(): void {
		$lines = $this->run_cmd( 'post_types', 'export', array(), array( 'format' => 'xml' ) );
		$this->assertStringStartsWith( 'Error: Use --format', $lines[0] );
	}

	/**
	 * Export to a file, wipe, import: identical; a second import skips; replace saves; dry run writes nothing.
	 */
	public function test_round_trip_through_a_file(): void {
		$before = $this->types->all();
		$file   = $this->tmp();
		$lines  = $this->run_cmd( 'post_types', 'export', array(), array( 'file' => $file ) );
		$this->assertSame( 'Success: Wrote 1 item(s) to ' . $file . '.', $lines[0] );

		$this->reset_definitions();
		$lines = $this->run_cmd( 'post_types', 'import', array( $file ), array( 'dry-run' => true ) );
		$this->assertSame( 'nfields_book  new', $lines[0] );
		$this->assertSame( array(), $this->types->all(), 'A dry run writes nothing.' );

		$lines = $this->run_cmd( 'post_types', 'import', array( $file ) );
		$this->assertSame( 'Success: Saved 1, skipped 0.', end( $lines ) );
		$this->assertEquals( $before, $this->types->all() );

		$lines = $this->run_cmd( 'post_types', 'import', array( $file ) );
		$this->assertSame( 'nfields_book  identical', $lines[0] );
		$this->assertSame( 'Success: Saved 0, skipped 1.', end( $lines ) );

		$lines = $this->run_cmd( 'post_types', 'import', array( $file ), array( 'on-conflict' => 'replace' ) );
		$this->assertSame( 'Success: Saved 1, skipped 0.', end( $lines ) );
	}

	/**
	 * Items of the other kind in a file are left alone.
	 */
	public function test_import_leaves_other_kinds(): void {
		$file = $this->tmp();
		$this->run_cmd( 'post_types', 'export', array(), array( 'file' => $file ) );
		$all = ( new Bundle( $this->types, $this->taxonomies, new OptionsPageRegistry() ) )->export();
		file_put_contents( $file, wp_json_encode( $all ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->reset_definitions();

		$lines = $this->run_cmd( 'taxonomies', 'import', array( $file ) );
		$this->assertSame( 'Warning: Left 1 item(s) of other kinds in the file alone.', $lines[0] );
		$this->assertCount( 1, $this->taxonomies->all() );
		$this->assertSame( array(), $this->types->all() );
	}

	/**
	 * An invalid item writes nothing and the command fails.
	 */
	public function test_invalid_item_writes_nothing(): void {
		$file = $this->tmp();
		file_put_contents( $file, wp_json_encode( array( 'nfields_schema_version' => 1, 'post_types' => array( array( 'key' => 'post' ) ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.Arrays.ArrayDeclarationSpacing
		$lines = $this->run_cmd( 'post_types', 'import', array( $file ) );
		$this->assertStringContainsString( 'Error:', end( $lines ) );
		$this->assertCount( 1, $this->types->all() );
	}

	/**
	 * Not JSON, wrong version and a missing file are refused.
	 */
	public function test_bad_files(): void {
		$file = $this->tmp();
		file_put_contents( $file, 'nope' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 'Error: The file is not valid JSON.', $this->run_cmd( 'post_types', 'import', array( $file ) )[0] );
		file_put_contents( $file, '{"nfields_schema_version":99}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertStringStartsWith( 'Error: This file is not an NF export', $this->run_cmd( 'post_types', 'import', array( $file ) )[0] );
		$this->assertSame( 'Error: Give a readable JSON file.', $this->run_cmd( 'post_types', 'import', array( '/nonexistent.json' ) )[0] );
	}
}

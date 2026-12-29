<?php
/**
 * Definitions inside a content package (WP 5.10a).
 *
 * @package NF
 */

use NFields\Migration\DefinitionsPackage;

/**
 * File writing and the replace-what-changed choice, with the bundle replaced by closures.
 */
class DefinitionsPackageTest extends WP_UnitTestCase {

	/**
	 * Working directory.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Make a directory.
	 */
	public function set_up() {
		parent::set_up();
		$this->dir = trailingslashit( get_temp_dir() ) . 'nfields-defpkg-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->dir );
	}

	/**
	 * Remove it.
	 */
	public function tear_down() {
		foreach ( (array) glob( $this->dir . '/*' ) as $f ) {
			wp_delete_file( (string) $f );
		}
		rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		parent::tear_down();
	}

	/**
	 * Build a package over canned bundle behaviour.
	 *
	 * @param array<string,mixed>            $export  Bundle to export.
	 * @param array<int,array<string,mixed>> $items   Preview items.
	 * @param array<int,mixed>               $applied Receives the choices passed to apply.
	 */
	private function pkg( array $export, array $items, array &$applied = array() ): DefinitionsPackage {
		return new DefinitionsPackage(
			static fn(): array => $export,
			static fn(): array => array(
				'items' => $items,
				'valid' => true,
			),
			static function ( array $b, array $choices ) use ( &$applied ): array {
				$applied = $choices;
				return array(
					'saved'   => array_keys( $choices ),
					'skipped' => array(),
					'errors'  => array(),
				);
			}
		);
	}

	/**
	 * A preview item.
	 *
	 * @param string   $kind   Kind.
	 * @param string   $key    Key.
	 * @param string   $status Status.
	 * @param string[] $errors Errors.
	 * @return array<string,mixed>
	 */
	private static function item( string $kind, string $key, string $status, array $errors = array() ): array {
		return array(
			'kind'   => $kind,
			'key'    => $key,
			'status' => $status,
			'errors' => $errors,
		);
	}

	/**
	 * Nothing stored: no file.
	 */
	public function test_no_definitions_writes_nothing(): void {
		$p = $this->pkg( array( 'nfields_schema_version' => 1 ), array() );
		$this->assertNull( $p->write( $this->dir ) );
		$this->assertFileDoesNotExist( $this->dir . '/definitions.json' );
	}

	/**
	 * Round trip through the file: new created, changed replaced, identical left.
	 */
	public function test_import_chooses_replace_for_changed_only(): void {
		$bundle = array(
			'nfields_schema_version' => 1,
			'post_types'             => array( array( 'key' => 'book' ) ),
		);
		$this->assertSame( 'definitions.json', $this->pkg( $bundle, array() )->write( $this->dir ) );
		$items   = array(
			self::item( 'post_types', 'book', 'changed' ),
			self::item( 'post_types', 'film', 'new' ),
			self::item( 'taxonomies', 'genre', 'identical' ),
		);
		$applied = array();
		$report  = $this->pkg( $bundle, $items, $applied )->import( $this->dir );
		$this->assertSame( array( 'post_types:book' => 'replace' ), $applied );
		$this->assertSame( 1, $report['created'] );
		$this->assertSame( 1, $report['replaced'] );
		$this->assertSame( 1, $report['identical'] );
	}

	/**
	 * Dry run writes nothing; an invalid item aborts before any write.
	 */
	public function test_dry_run_and_invalid_item(): void {
		file_put_contents( $this->dir . '/definitions.json', '{"nfields_schema_version":1}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$items   = array( self::item( 'post_types', 'a', 'changed' ) );
		$applied = array( 'untouched' );
		$report  = $this->pkg( array(), $items, $applied )->import( $this->dir, true );
		$this->assertSame( array( 'untouched' ), $applied );
		$this->assertSame( 1, $report['replaced'] );

		$bad = array( self::item( 'post_types', 'b', 'invalid', array( 'x' ) ) );
		$this->expectException( \RuntimeException::class );
		$this->pkg( array(), $bad )->import( $this->dir );
	}

	/**
	 * A package without the file is a no-op.
	 */
	public function test_missing_file_is_not_an_error(): void {
		$this->assertFalse( $this->pkg( array(), array() )->import( $this->dir )['found'] );
	}
}

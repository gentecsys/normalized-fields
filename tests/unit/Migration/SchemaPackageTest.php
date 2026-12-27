<?php
/**
 * Collections inside a content package (WP 5.10b1).
 *
 * @package NF
 */

use NF\Migration\SchemaPackage;

/**
 * File reading and the all-or-nothing checks, with the schema applier replaced by a closure.
 */
class SchemaPackageTest extends WP_UnitTestCase {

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
		$this->dir = trailingslashit( get_temp_dir() ) . 'nf-schpkg-' . wp_generate_password( 8, false );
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
	 * Write a one-collection NF JSON file.
	 */
	private function writeSchema(): void {
		$json = wp_json_encode(
			array(
				'nf_schema_version' => 1,
				'collections'       => array(
					array(
						'key'      => 'group_pkg1',
						'title'    => 'Package one',
						'location' => array(
							array(
								array(
									'param'    => 'post_type',
									'operator' => '==',
									'value'    => 'post',
								),
							),
						),
						'fields'   => array(
							array(
								'key'   => 'field_pkg1_a',
								'label' => 'A',
								'name'  => 'a',
								'type'  => 'text',
							),
						),
					),
				),
			)
		);
		file_put_contents( $this->dir . '/schema.json', $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Build a package whose applier returns one canned action and records its calls.
	 *
	 * @param string           $action Action for the collection.
	 * @param array<int,mixed> $calls  Receives the dry-run flag of each call.
	 */
	private function pkg( string $action, array &$calls = array() ): SchemaPackage {
		return new SchemaPackage(
			static function ( array $collections, bool $dry ) use ( $action, &$calls ): array {
				$calls[] = $dry;
				return array(
					'results' => array(
						array(
							'key'     => 'group_pkg1',
							'title'   => 'Package one',
							'action'  => $action,
							'reasons' => 'refused' === $action ? array( 'collision' ) : array(),
						),
					),
					'written' => $dry ? 0 : 1,
				);
			}
		);
	}

	/**
	 * No file: nothing found, nothing applied.
	 */
	public function test_missing_file(): void {
		$calls  = array();
		$report = $this->pkg( 'created', $calls )->import( $this->dir );
		$this->assertFalse( $report['found'] );
		$this->assertSame( array(), $calls );
	}

	/**
	 * A real import plans first, then writes.
	 */
	public function test_import_plans_then_writes(): void {
		$this->writeSchema();
		$calls  = array();
		$report = $this->pkg( 'created', $calls )->import( $this->dir );
		$this->assertTrue( $report['found'] );
		$this->assertSame( 1, $report['created'] );
		$this->assertSame( 1, $report['written'] );
		$this->assertSame( array( true, false ), $calls );
	}

	/**
	 * A dry run only plans.
	 */
	public function test_dry_run_writes_nothing(): void {
		$this->writeSchema();
		$calls  = array();
		$report = $this->pkg( 'updated', $calls )->import( $this->dir, true );
		$this->assertSame( 1, $report['updated'] );
		$this->assertSame( 0, $report['written'] );
		$this->assertSame( array( true ), $calls );
	}

	/**
	 * A refused collection stops the import before the write call.
	 */
	public function test_refused_collection_aborts(): void {
		$this->writeSchema();
		$calls = array();
		try {
			$this->pkg( 'refused', $calls )->import( $this->dir );
			$this->fail( 'Expected an exception.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'group_pkg1', $e->getMessage() );
		}
		$this->assertSame( array( true ), $calls );
	}

	/**
	 * An invalid file stops before the applier is called.
	 */
	public function test_invalid_file_aborts(): void {
		file_put_contents( $this->dir . '/schema.json', '{not json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$calls = array();
		$this->expectException( RuntimeException::class );
		try {
			$this->pkg( 'created', $calls )->import( $this->dir );
		} finally {
			$this->assertSame( array(), $calls );
		}
	}
}

<?php
/**
 * ID-valued field types with ACF deactivated: replays the real-ACF results and compares them with NF's own API.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Bench\AcfStore;
use NFields\Bench\Dataset;
use PHPUnit\Framework\TestCase;

final class NfRawIdDifferentialTest extends TestCase {

	public function test_zero_diffs_against_recorded_acf(): void {
		global $wpdb;
		$file = TraceFile::path( 'rawid' );
		if ( ! is_file( $file ) ) {
			if ( getenv( 'NFIELDS_DIFF_REQUIRE' ) ) {
				$this->fail( 'Recorded ACF trace missing: ' . $file );
			}
			$this->markTestSkipped( 'No recorded ACF trace; run the real-ACF suite first.' );
		}
		$trace = unserialize( (string) file_get_contents( $file ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.DiscouragedPHPFunctions
		$this->assertIsArray( $trace );

		$dataset = new Dataset( 1 );
		$store   = new AcfStore( $wpdb );
		$store->clear( $dataset );
		$store->write( $dataset );
		acf_add_local_field_group( RawIdTypesScenario::group() );
		acf_add_local_field_group( RawIdTypesScenario::shared_name_group() );
		$ids = array();
		foreach ( $dataset->records() as $record ) {
			$ids[] = $record['id'];
		}
		$fixtures = RawIdTypesScenario::create_fixtures( $ids[0] );
		$this->assertSame( $trace['fixtures'], $fixtures, 'Fixture IDs must match the recording.' );

		$left   = new ReplayTarget( $trace['results'] );
		$right  = new GlobalFunctionTarget( 'nfields-standalone', static fn() => wp_cache_flush(), true );
		$report = ( new Runner() )->run( array( new RawIdTypesScenario( $fixtures ) ), $left, $right );

		RawIdTypesScenario::delete_fixtures( $fixtures );
		$store->clear( $dataset );
		$this->assertGreaterThan( 0, $report->steps );
		$this->assertSame( array(), array_map( static fn( Diff $d ): string => $d->describe(), $report->diffs ), 'NF standalone must match ACF.' );
	}
}

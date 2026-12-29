<?php
/**
 * ACF vs NF with ACF deactivated: replays the results recorded from real ACF and compares them with NF's own API.
 * Zero diffs required.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Bench\AcfStore;
use NFields\Bench\Dataset;
use PHPUnit\Framework\TestCase;

final class NfStandaloneDifferentialTest extends TestCase {

	public function test_acf_is_not_loaded(): void {
		$this->assertTrue( \NFields\Plugin::standalone() );
		$this->assertTrue( function_exists( 'get_field' ) );
	}

	public function test_zero_diffs_against_recorded_acf(): void {
		global $wpdb;
		$file = TraceFile::path();
		if ( ! is_file( $file ) ) {
			if ( getenv( 'NFIELDS_DIFF_REQUIRE' ) ) {
				$this->fail( 'Recorded ACF trace missing: ' . $file );
			}
			$this->markTestSkipped( 'No recorded ACF trace; run the real-ACF suite first.' );
		}
		$trace = unserialize( (string) file_get_contents( $file ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.DiscouragedPHPFunctions
		$this->assertIsArray( $trace );

		$dataset = new Dataset( 3 );
		$store   = new AcfStore( $wpdb );
		$store->clear( $dataset );
		$store->write( $dataset );
		$artists = array();
		foreach ( array( 'Artist A', 'Artist B', 'Artist C' ) as $n => $title ) {
			// Fixed IDs, so the recording and the replay see the same relationship targets.
			$artists[] = (int) wp_insert_post(
				array(
					'import_id'   => 999990 + $n,
					'post_title'  => $title,
					'post_status' => 'publish',
				)
			);
		}
		wp_cache_flush();
		$ids = array();
		foreach ( $dataset->records() as $record ) {
			$ids[] = $record['id'];
		}
		$this->assertSame( $trace['ids'], $ids, 'Bench post IDs must match the recording.' );
		$this->assertSame( $trace['artists'], $artists, 'Artist IDs must match the recording.' );

		$left   = new ReplayTarget( $trace['results'] );
		$right  = new GlobalFunctionTarget( 'nfields-standalone', static fn() => wp_cache_flush(), true );
		$report = ( new Runner() )->run( array( new WriteRoundTripScenario( $ids, $artists ) ), $left, $right );

		$store->clear( $dataset );
		foreach ( $artists as $id ) {
			wp_delete_post( $id, true );
		}
		$this->assertGreaterThan( 0, $report->steps );
		$this->assertSame( array(), array_map( static fn( Diff $d ): string => $d->describe(), $report->diffs ), 'NF standalone must match ACF.' );
	}
}

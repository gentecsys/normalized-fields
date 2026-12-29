<?php
/**
 * Records real ACF results of the write round-trip scenario to a trace file, which the standalone run (ACF not loaded)
 * replays and compares against NF.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Bench\AcfStore;
use NFields\Bench\Dataset;
use PHPUnit\Framework\TestCase;

final class AcfTraceRecordTest extends TestCase {

	public function test_record_trace(): void {
		global $wpdb;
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

		$target = new RecordingTarget( new GlobalFunctionTarget( 'acf', static fn() => wp_cache_flush(), true ) );
		$report = ( new Runner() )->run( array( new WriteRoundTripScenario( $ids, $artists ) ), $target, new ReplayTarget( $target->results() ) );
		$this->assertGreaterThan( 0, $report->steps );
		$this->assertTrue( $target->results()[ 'wrd:venue:' . $ids[0] ]['updated'], 'ACF must accept the write.' );

		$trace = array(
			'ids'     => $ids,
			'artists' => $artists,
			'results' => $target->results(),
		);
		$this->assertNotFalse( file_put_contents( TraceFile::path(), serialize( $trace ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.DiscouragedPHPFunctions

		$store->clear( $dataset );
		foreach ( $artists as $id ) {
			wp_delete_post( $id, true );
		}
	}
}

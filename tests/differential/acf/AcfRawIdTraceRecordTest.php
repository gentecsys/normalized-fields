<?php
/**
 * Records real ACF results of the ID-type write scenario for the standalone replay.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Bench\AcfStore;
use NFields\Bench\Dataset;
use PHPUnit\Framework\TestCase;

final class AcfRawIdTraceRecordTest extends TestCase {

	public function test_record_trace(): void {
		global $wpdb;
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

		$target = new RecordingTarget( new GlobalFunctionTarget( 'acf', static fn() => wp_cache_flush(), true ) );
		$report = ( new Runner() )->run( array( new RawIdTypesScenario( $fixtures ) ), $target, new ReplayTarget( $target->results() ) );
		$this->assertGreaterThan( 0, $report->steps );

		$trace = array(
			'fixtures' => $fixtures,
			'results'  => $target->results(),
		);
		$this->assertNotFalse( file_put_contents( TraceFile::path( 'rawid' ), serialize( $trace ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.DiscouragedPHPFunctions

		RawIdTypesScenario::delete_fixtures( $fixtures );
		$store->clear( $dataset );
	}
}

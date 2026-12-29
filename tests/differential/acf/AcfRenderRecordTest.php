<?php
/**
 * Records what Timber renders under real ACF, for the standalone run to replay against NF.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Bench\AcfStore;
use NFields\Bench\Dataset;
use PHPUnit\Framework\TestCase;

final class AcfRenderRecordTest extends TestCase {

	public function test_record_render_trace(): void {
		global $wpdb;
		if ( ! class_exists( \Timber\Timber::class ) ) {
			if ( getenv( 'NFIELDS_TIMBER_REQUIRE' ) ) {
				$this->fail( 'NFIELDS_TIMBER_REQUIRE is set but Timber is not loaded (NFIELDS_TIMBER_AUTOLOAD).' );
			}
			$this->markTestSkipped( 'Timber is not installed.' );
		}
		$dataset = new Dataset( 3 );
		$store   = new AcfStore( $wpdb );
		$store->clear( $dataset );
		$store->write( $dataset );
		$artists = array();
		foreach ( array( 'Artist A', 'Artist B', 'Artist C' ) as $n => $title ) {
			$artists[] = (int) wp_insert_post(
				array(
					'import_id'   => 999990 + $n,
					'post_title'  => $title,
					'post_status' => 'publish',
				)
			);
		}
		$ids = array();
		foreach ( $dataset->records() as $record ) {
			$ids[] = $record['id'];
		}
		// Point the relationship at the artists created above, so the transformed render has real targets.
		foreach ( $ids as $id ) {
			update_field( \NFields\Bench\AcfMeta::key( 'artists' ), $artists, $id );
		}
		wp_cache_flush();

		$target = new RecordingTarget( new GlobalFunctionTarget( 'acf-timber', static fn() => wp_cache_flush(), true ) );
		$report = ( new Runner() )->run( array( new TimberRenderScenario( $ids, theme_dirs() ) ), $target, new ReplayTarget( $target->results() ) );
		$this->assertGreaterThan( 0, $report->steps );
		$this->assertStringContainsString( '<tr>', (string) $target->results()[ 'render:series:' . $ids[0] ], 'ACF must render the Series rows.' );

		$this->assertStringContainsString( 'Artist A', (string) $target->results()[ 'render:artists-transformed:' . $ids[0] ], 'ACF must render the related posts.' );
		foreach ( $target->results() as $label => $result ) {
			$this->assertIsString( $result, "Render step {$label} must not throw under ACF." );
		}
		if ( getenv( 'NFIELDS_THEME_REQUIRE' ) ) {
			$themes = array_filter( array_keys( $target->results() ), static fn( $l ): bool => str_starts_with( (string) $l, 'theme:' ) );
			$this->assertNotEmpty( $themes, 'NFIELDS_THEME_REQUIRE is set but no theme view was rendered (NFIELDS_THEME_DIRS).' );
			foreach ( explode( PATH_SEPARATOR, (string) getenv( 'NFIELDS_THEME_DIRS' ) ) as $dir ) {
				if ( '' === trim( $dir ) ) {
					continue;
				}
				$this->assertNotEmpty( array_filter( $themes, static fn( $l ): bool => str_starts_with( (string) $l, 'theme:' . basename( trim( $dir ) ) . ':' ) ), "No view of theme {$dir} was rendered." );
			}
			foreach ( $themes as $label ) {
				$this->assertStringStartsNotWith( 'error:', (string) $target->results()[ $label ], "Theme view {$label} must render under ACF." );
			}
		}

		$trace = array(
			'ids'     => $ids,
			'artists' => $artists,
			'results' => $target->results(),
		);
		$this->assertNotFalse( file_put_contents( TraceFile::path( 'render' ), serialize( $trace ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.DiscouragedPHPFunctions

		$store->clear( $dataset );
		foreach ( $artists as $id ) {
			wp_delete_post( $id, true );
		}
	}
}

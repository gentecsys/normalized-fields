<?php
/**
 * ACF vs NF through Timber: replays the HTML rendered under real ACF and compares it with what NF renders, ACF not loaded.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Bench\AcfStore;
use NFields\Bench\Dataset;
use PHPUnit\Framework\TestCase;

final class NfTimberRenderDifferentialTest extends TestCase {

	public function test_rendered_html_matches_recorded_acf(): void {
		global $wpdb;
		if ( ! class_exists( \Timber\Timber::class ) ) {
			if ( getenv( 'NFIELDS_TIMBER_REQUIRE' ) ) {
				$this->fail( 'NFIELDS_TIMBER_REQUIRE is set but Timber is not loaded (NFIELDS_TIMBER_AUTOLOAD).' );
			}
			$this->markTestSkipped( 'Timber is not installed.' );
		}
		$file = TraceFile::path( 'render' );
		if ( ! is_file( $file ) ) {
			if ( getenv( 'NFIELDS_DIFF_REQUIRE' ) ) {
				$this->fail( 'Recorded ACF render trace missing: ' . $file );
			}
			$this->markTestSkipped( 'No recorded ACF render trace; run the real-ACF suite first.' );
		}
		$trace = unserialize( (string) file_get_contents( $file ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.DiscouragedPHPFunctions
		$this->assertIsArray( $trace );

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
			// ACF's bridge mirrors the bench postmeta into NF; standalone NF reads only its own tables, so write the values there.
			foreach ( $record['fields'] as $name => $value ) {
				update_field( \NFields\Bench\AcfMeta::key( $name ), $value, $record['id'] );
			}
			update_field( \NFields\Bench\AcfMeta::key( 'sessions' ), $record['sessions'], $record['id'] );
		}
		// Point the relationship at the artists created above, so the transformed render has real targets.
		foreach ( $ids as $id ) {
			update_field( \NFields\Bench\AcfMeta::key( 'artists' ), $artists, $id );
		}
		wp_cache_flush();
		$this->assertSame( $trace['ids'], $ids, 'Bench post IDs must match the recording.' );
		$this->assertSame( $trace['artists'], $artists, 'Artist IDs must match the recording.' );

		$left   = new ReplayTarget( $trace['results'] );
		$right  = new GlobalFunctionTarget( 'nfields-timber', static fn() => wp_cache_flush(), true );
		$report = ( new Runner() )->run( array( new TimberRenderScenario( $ids, theme_dirs() ) ), $left, $right );

		$store->clear( $dataset );
		foreach ( $artists as $id ) {
			wp_delete_post( $id, true );
		}
		$this->assertGreaterThan( 0, $report->steps );
		if ( getenv( 'NFIELDS_THEME_REQUIRE' ) ) {
			$themes = array_filter( array_keys( $trace['results'] ), static fn( $l ): bool => str_starts_with( (string) $l, 'theme:' ) );
			$this->assertNotEmpty( $themes, 'NFIELDS_THEME_REQUIRE is set but the recording has no theme views.' );
			foreach ( explode( PATH_SEPARATOR, (string) getenv( 'NFIELDS_THEME_DIRS' ) ) as $dir ) {
				if ( '' === trim( $dir ) ) {
					continue;
				}
				$this->assertNotEmpty( array_filter( $themes, static fn( $l ): bool => str_starts_with( (string) $l, 'theme:' . basename( trim( $dir ) ) . ':' ) ), "No view of theme {$dir} was rendered." );
			}
		}
		$this->assertSame( array(), array_map( static fn( Diff $d ): string => $d->describe(), $report->diffs ), 'NF must render what ACF renders.' );
	}
}

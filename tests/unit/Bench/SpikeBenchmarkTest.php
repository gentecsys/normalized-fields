<?php
/**
 * Spike benchmark (WP 1.5): NF returns what WP_Query returns on the bench dataset.
 *
 * Size comes from NFIELDS_BENCH_POSTS (default 300) and timed runs per query from NFIELDS_BENCH_RUNS (default 5). With
 * NFIELDS_BENCH_OUT set, the markdown table is written there and the baseline document next to it (`.json`), before any
 * assertion. With NFIELDS_BENCH_BASELINE set, the run must pass the regression gate against that file.
 *
 * @package NF
 */

foreach ( array( 'Dataset', 'AcfMeta', 'AcfSchema', 'StoreWriter', 'AcfStore', 'NfLayout', 'NfStore', 'SpikeBenchmark', 'RegressionGate' ) as $nfields_bench_class ) {
	require_once dirname( __DIR__, 3 ) . '/bench/src/' . $nfields_bench_class . '.php';
}

use NFields\Bench\AcfStore;
use NFields\Bench\Dataset;
use NFields\Bench\NfStore;
use NFields\Bench\RegressionGate;
use NFields\Bench\SpikeBenchmark;

/**
 * Both stores hold the same dataset; every benchmarked query gives identical results.
 */
class SpikeBenchmarkTest extends WP_UnitTestCase {

	/**
	 * Dataset under test.
	 *
	 * @var Dataset
	 */
	private Dataset $dataset;

	/**
	 * Write the dataset to both stores.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		NFields\Install\Schema::install();
		register_post_type( Dataset::POST_TYPE );
		$posts         = absint( getenv( 'NFIELDS_BENCH_POSTS' ) ? getenv( 'NFIELDS_BENCH_POSTS' ) : 300 );
		$this->dataset = new Dataset( $posts, 1, 1000000 );
		$acf           = new AcfStore( $wpdb );
		$nf            = new NfStore( $wpdb, nfields_db(), false );
		$nf->clear( $this->dataset );
		$acf->clear( $this->dataset );
		$acf->write( $this->dataset );
		$nf->write( $this->dataset );
		wp_cache_flush();
	}

	/**
	 * Remove the dataset.
	 */
	public function tear_down() {
		global $wpdb;
		$db  = nfields_db();
		$set = $db->select( 'SELECT pivot_id FROM ' . $db->table( 'nfields_pivot_sets' ) . ' WHERE subtype = ?', array( Dataset::POST_TYPE ) );
		foreach ( $set as $row ) {
			foreach ( array( 'nfields_pivot', 'nfields_pivot_slots', 'nfields_pivot_sets' ) as $table ) {
				$db->execute( 'DELETE FROM ' . $db->table( $table ) . ' WHERE pivot_id = ?', array( (int) $row['pivot_id'] ) );
			}
		}
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_nfbench%' ) );
		( new NfStore( $wpdb, nfields_db(), false ) )->clear( $this->dataset );
		( new AcfStore( $wpdb ) )->clear( $this->dataset );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- NfStore commits its writes; make the clean-up permanent too, the suite only rolls back.
		$left = $db->select( 'SELECT field_id, field_key FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_name = ?', array( 'artists' ) );
		$this->assertSame( array(), $left, 'Bench fields were not cleaned up.' );
		parent::tear_down();
	}

	/**
	 * The comparison rejects different ID sets and different counts.
	 */
	public function test_equivalent_rejects_mismatch(): void {
		$p = array();
		foreach ( array( '20260101', '20260102', '20260103', '20260109' ) as $day ) {
			$id = self::factory()->post->create();
			update_post_meta( $id, 'event_date', $day );
			$p[] = $id;
		}
		$a = array(
			'ids'           => array( $p[0], $p[1], $p[2] ),
			'found_posts'   => 3,
			'max_num_pages' => 1,
		);
		$this->assertTrue( SpikeBenchmark::equivalent( $a, $a ) );
		$this->assertFalse( SpikeBenchmark::equivalent( $a, array_merge( $a, array( 'found_posts' => 4 ) ) ) );
		$this->assertFalse( SpikeBenchmark::equivalent( $a, array_merge( $a, array( 'ids' => array( $p[0] ) ) ) ) );
		$this->assertFalse( SpikeBenchmark::equivalent( $a, array_merge( $a, array( 'ids' => array( $p[0], $p[1], $p[3] ) ) ) ) );
	}

	/**
	 * Identical IDs, found_posts and max_num_pages for every query; with a baseline, no speed-up regression.
	 */
	public function test_results_identical(): void {
		global $wpdb;
		$runs  = absint( getenv( 'NFIELDS_BENCH_RUNS' ) ? getenv( 'NFIELDS_BENCH_RUNS' ) : SpikeBenchmark::RUNS );
		$bench = new SpikeBenchmark( $wpdb, nfields_db(), $runs );
		$pivot = $bench->prepare( $this->dataset );
		$rows  = $bench->run( $pivot );
		$this->write( $rows );
		$this->assertCount( 4, $rows );
		foreach ( $rows as $row ) {
			$this->assertTrue( $row['same'], $row['query'] . ' ' . $row['detail'] );
			$this->assertLessThanOrEqual( SpikeBenchmark::MAX_NFIELDS_STATEMENTS, $row['nfields_sql'], $row['query'] . ': NF ran too many SQL statements.' );
		}
		$base = (string) getenv( 'NFIELDS_BENCH_BASELINE' );
		if ( '' === $base ) {
			return; // No gate requested (ordinary test runs).
		}
		$this->assertFileIsReadable( $base, 'NFIELDS_BENCH_BASELINE is set but the file cannot be read.' );
		try {
			$baseline = RegressionGate::load( (string) file_get_contents( $base ), $this->dataset->posts ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		} catch ( \InvalidArgumentException $e ) {
			$this->fail( 'Baseline ' . $base . ': ' . $e->getMessage() );
		}
		$failures = RegressionGate::failures( $rows, $baseline );
		if ( array() !== $failures ) {
			// Shared CI runners are noisy: measure once more and keep each query's better speed-up before failing.
			fwrite( STDERR, "\nRegression gate tripped, re-measuring once:\n" . implode( "\n", $failures ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$rows = RegressionGate::best( $rows, $bench->run( $pivot ) );
			$this->write( $rows );
			$failures = RegressionGate::failures( $rows, $baseline );
		}
		$this->assertSame( array(), $failures, 'Benchmark regression over 20% (after one re-measure).' );
	}

	/**
	 * Write the markdown table to NFIELDS_BENCH_OUT and the baseline document to NFIELDS_BENCH_OUT.json, when set.
	 *
	 * @param array<int,array{query:string,acf_ms:float,nfields_ms:float,speedup:float,same:bool,found:int,nfields_sql:int,detail:string}> $rows Results.
	 * @return void
	 */
	private function write( array $rows ): void {
		$out = (string) getenv( 'NFIELDS_BENCH_OUT' );
		if ( '' === $out ) {
			return;
		}
		file_put_contents( $out . '.json', wp_json_encode( RegressionGate::document( $rows, $this->dataset->posts ), JSON_PRETTY_PRINT ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( $out, "Posts: {$this->dataset->posts}\n\n" . SpikeBenchmark::markdown( $rows ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}

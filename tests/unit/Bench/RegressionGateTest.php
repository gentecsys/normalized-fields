<?php
/**
 * Benchmark regression gate (WP 3.8a).
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__, 3 ) . '/bench/src/RegressionGate.php';

use NFields\Bench\RegressionGate;
use NFields\Bench\SpikeBenchmark;

/**
 * The gate trips on a speed-up drop over 20%, a result mismatch or a missing query.
 */
class RegressionGateTest extends WP_UnitTestCase {

	/**
	 * One benchmark row.
	 *
	 * @param string $query   Label.
	 * @param float  $speedup Speed-up.
	 * @param bool   $same    Same result.
	 * @return array{query:string,speedup:float,same:bool}
	 */
	private function row( string $query, float $speedup, bool $same = true ): array {
		return array(
			'query'   => $query,
			'speedup' => $speedup,
			'same'    => $same,
		);
	}

	/**
	 * A run at or within 20% of the baseline passes.
	 */
	public function test_within_tolerance_passes(): void {
		$base = array( 'a' => 10.0 );
		$this->assertSame( array(), RegressionGate::failures( array( $this->row( 'a', 8.0 ) ), $base ) );
		$this->assertSame( array(), RegressionGate::failures( array( $this->row( 'a', 25.0 ) ), $base ) );
	}

	/**
	 * A drop over 20% fails.
	 */
	public function test_regression_fails(): void {
		$f = RegressionGate::failures( array( $this->row( 'a', 7.9 ) ), array( 'a' => 10.0 ) );
		$this->assertCount( 1, $f );
		$this->assertStringContainsString( 'a:', $f[0] );
	}

	/**
	 * Different results, a query without a baseline and a baseline query that did not run all fail.
	 */
	public function test_mismatch_and_missing_fail(): void {
		$this->assertCount( 1, RegressionGate::failures( array( $this->row( 'a', 50.0, false ) ), array( 'a' => 10.0 ) ) );
		$this->assertCount( 1, RegressionGate::failures( array( $this->row( 'b', 5.0 ) ), array() ) );
		$this->assertCount( 1, RegressionGate::failures( array(), array( 'a' => 10.0 ) ) );
	}

	/**
	 * A baseline built from a run passes against that run.
	 */
	public function test_baseline_roundtrip(): void {
		$rows = array( $this->row( 'a', 12.345 ), $this->row( 'b', 3.0 ) );
		$this->assertSame( array( 'a' => 12.35, 'b' => 3.0 ), RegressionGate::baseline( $rows ) ); // phpcs:ignore Universal.Arrays.MixedArrayKeyTypes,WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertSame( array(), RegressionGate::failures( $rows, RegressionGate::baseline( $rows ) ) );
	}

	/**
	 * A zero speed-up fails and is never written to a baseline.
	 */
	public function test_zero_speedup(): void {
		$this->assertCount( 1, RegressionGate::failures( array( $this->row( 'a', 0.0 ) ), array( 'a' => 10.0 ) ) );
		$this->assertSame( array(), RegressionGate::baseline( array( $this->row( 'a', 0.0 ) ) ) );
	}

	/**
	 * A baseline document round-trips through load() for the same dataset size.
	 */
	public function test_document_load_roundtrip(): void {
		$rows = array( $this->row( 'a', 12.345 ), $this->row( 'b', 3.0 ) );
		$json = (string) wp_json_encode( RegressionGate::document( $rows, 10000 ) );
		$this->assertSame( array( 'a' => 12.35, 'b' => 3.0 ), RegressionGate::load( $json, 10000 ) ); // phpcs:ignore Universal.Arrays.MixedArrayKeyTypes,WordPress.Arrays.ArrayDeclarationSpacing
	}

	/**
	 * Each committed CI baseline is a valid document for its dataset size and covers exactly the benchmarked queries.
	 *
	 * @dataProvider committed_baselines
	 *
	 * @param string $file  Baseline file under bench/.
	 * @param int    $posts Dataset size the baseline was measured on.
	 */
	public function test_committed_baseline_is_valid( string $file, int $posts ): void {
		$json     = (string) file_get_contents( dirname( __DIR__, 3 ) . '/bench/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$baseline = RegressionGate::load( $json, $posts );
		$expected = array_keys( SpikeBenchmark::queries() );
		$actual   = array_keys( $baseline );
		sort( $expected );
		sort( $actual );
		$this->assertSame( $expected, $actual, $file . ' must list exactly the benchmarked queries.' );
	}

	/**
	 * Committed baseline files and their dataset sizes.
	 *
	 * @return array<string,array{0:string,1:int}>
	 */
	public static function committed_baselines(): array {
		return array(
			'10k'  => array( 'baseline-10k.json', 10000 ),
			'100k' => array( 'baseline-100k.json', 100000 ),
		);
	}

	/**
	 * A baseline measured on another dataset size is refused.
	 */
	public function test_load_refuses_other_dataset_size(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'measured on 10000 posts, this run has 300' );
		RegressionGate::load( '{"posts":10000,"speedups":{"a":10}}', 300 );
	}

	/**
	 * Invalid baseline documents are refused with a readable reason instead of a TypeError.
	 *
	 * @dataProvider invalid_documents
	 *
	 * @param string $json    Baseline file contents.
	 * @param string $message Expected part of the reason.
	 */
	public function test_load_refuses_invalid_documents( string $json, string $message ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( $message );
		RegressionGate::load( $json, 10000 );
	}

	/**
	 * Invalid baseline documents.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function invalid_documents(): array {
		return array(
			'not JSON'           => array( 'nope', 'not a baseline document' ),
			'flat label map'     => array( '{"a":10}', 'not a baseline document' ),
			'posts not a number' => array( '{"posts":"many","speedups":{"a":10}}', 'measured on many posts' ),
			'string speed-up'    => array( '{"posts":10000,"speedups":{"a":"fast"}}', 'a: the speed-up must be a number above 0' ),
			'nested speed-up'    => array( '{"posts":10000,"speedups":{"a":{"x":1}}}', 'a: the speed-up must be a number above 0' ),
			'null speed-up'      => array( '{"posts":10000,"speedups":{"a":null}}', 'a: the speed-up must be a number above 0' ),
			'zero speed-up'      => array( '{"posts":10000,"speedups":{"a":0}}', 'a: the speed-up must be a number above 0' ),
			'no speed-ups'       => array( '{"posts":10000,"speedups":{}}', 'no speed-ups' ),
		);
	}

	/**
	 * A tolerance outside [0, 1) is refused, so the gate can't be switched off by accident.
	 *
	 * @dataProvider invalid_tolerances
	 *
	 * @param float $tolerance Tolerance.
	 */
	public function test_invalid_tolerance_refused( float $tolerance ): void {
		$this->expectException( \InvalidArgumentException::class );
		RegressionGate::failures( array( $this->row( 'a', 1.0 ) ), array( 'a' => 10.0 ), $tolerance );
	}

	/**
	 * Tolerances outside [0, 1).
	 *
	 * @return array<string,array{0:float}>
	 */
	public static function invalid_tolerances(): array {
		return array(
			'negative' => array( -0.1 ),
			'one'      => array( 1.0 ),
			'above'    => array( 1.5 ),
		);
	}

	/**
	 * A re-measure keeps each query's better speed-up, and a result counts as the same only if both runs agree.
	 */
	public function test_best_of_two_runs(): void {
		$first  = array( $this->row( 'a', 7.0 ), $this->row( 'b', 9.0 ), $this->row( 'c', 5.0 ) );
		$second = array( $this->row( 'a', 9.5 ), $this->row( 'b', 6.0 ), $this->row( 'c', 6.0, false ) );
		$best   = RegressionGate::best( $first, $second );
		$this->assertSame( array( 9.5, 9.0, 6.0 ), array_column( $best, 'speedup' ) );
		$this->assertSame( array( true, true, false ), array_column( $best, 'same' ) );
		$this->assertSame( array( 'c: NF and ACF results differ.' ), RegressionGate::failures( $best, array( 'a' => 10.0, 'b' => 10.0, 'c' => 5.0 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
	}
}

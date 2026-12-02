<?php
/**
 * Benchmark regression gate (WP 3.8a).
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__, 3 ) . '/bench/src/RegressionGate.php';

use NF\Bench\RegressionGate;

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
}

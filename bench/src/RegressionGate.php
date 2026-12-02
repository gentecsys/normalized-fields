<?php
/**
 * Benchmark regression gate: compares a run with a stored baseline.
 *
 * The gate compares the NF-over-ACF speed-up of each query, not absolute milliseconds, so a slower or faster CI
 * runner moves both sides and does not trip the gate. A query regresses when its speed-up falls more than the
 * tolerance below the baseline speed-up, or when its result differs between the stores.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Bench;

/**
 * Pure comparison of benchmark rows against a baseline.
 */
final class RegressionGate {

	/**
	 * Allowed drop in speed-up, as a fraction of the baseline.
	 */
	public const TOLERANCE = 0.20;

	/**
	 * Baseline from run rows: query label => speed-up.
	 *
	 * @param array<int,array{query:string,speedup:float}> $rows Rows from SpikeBenchmark::run().
	 * @return array<string,float>
	 */
	public static function baseline( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( (float) $row['speedup'] > 0.0 ) {
				$out[ $row['query'] ] = round( (float) $row['speedup'], 2 );
			}
		}
		return $out;
	}

	/**
	 * Failures of a run against a baseline; an empty list means the gate passes.
	 *
	 * @param array<int,array{query:string,speedup:float,same:bool}> $rows      Rows from SpikeBenchmark::run().
	 * @param array<string,float>                                    $baseline  Query label => baseline speed-up.
	 * @param float                                                  $tolerance Allowed fractional drop.
	 * @return string[]
	 */
	public static function failures( array $rows, array $baseline, float $tolerance = self::TOLERANCE ): array {
		$failures = array();
		$seen     = array();
		foreach ( $rows as $row ) {
			$label          = $row['query'];
			$seen[ $label ] = true;
			if ( ! $row['same'] ) {
				$failures[] = $label . ': NF and ACF results differ.';
				continue;
			}
			if ( ! isset( $baseline[ $label ] ) ) {
				$failures[] = $label . ': no baseline entry.';
				continue;
			}
			if ( (float) $row['speedup'] <= 0.0 ) {
				$failures[] = $label . ': no valid speed-up measured.';
				continue;
			}
			$floor = $baseline[ $label ] * ( 1 - $tolerance );
			if ( (float) $row['speedup'] < $floor ) {
				$failures[] = sprintf( '%s: speed-up %.2fx is below %.2fx (baseline %.2fx, tolerance %d%%).', $label, $row['speedup'], $floor, $baseline[ $label ], (int) round( $tolerance * 100 ) );
			}
		}
		foreach ( array_keys( $baseline ) as $label ) {
			if ( ! isset( $seen[ $label ] ) ) {
				$failures[] = $label . ': in the baseline but not run.';
			}
		}
		return $failures;
	}
}

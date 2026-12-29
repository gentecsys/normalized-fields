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

namespace NFields\Bench;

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
	 * The baseline document written for a run: the dataset size it was measured on and the speed-ups.
	 *
	 * @param array<int,array{query:string,speedup:float}> $rows  Rows from SpikeBenchmark::run().
	 * @param int                                          $posts Posts in the dataset.
	 * @return array{posts:int,speedups:array<string,float>}
	 */
	public static function document( array $rows, int $posts ): array {
		return array(
			'posts'    => $posts,
			'speedups' => self::baseline( $rows ),
		);
	}

	/**
	 * Read a baseline document and check it applies to this run.
	 *
	 * @param string $json  Baseline file contents, as document() writes it.
	 * @param int    $posts Posts in the dataset of this run.
	 * @return array<string,float> Query label => baseline speed-up.
	 * @throws \InvalidArgumentException When the document is not valid, or was measured on another dataset size.
	 */
	public static function load( string $json, int $posts ): array {
		$doc = json_decode( $json, true );
		if ( ! is_array( $doc ) || ! isset( $doc['posts'], $doc['speedups'] ) || ! is_array( $doc['speedups'] ) ) {
			throw new \InvalidArgumentException( 'not a baseline document: expected {"posts": <int>, "speedups": {<query>: <speed-up>}}.' );
		}
		if ( ! is_int( $doc['posts'] ) || $doc['posts'] !== $posts ) {
			throw new \InvalidArgumentException( esc_html( sprintf( 'measured on %s posts, this run has %d.', is_scalar( $doc['posts'] ) ? (string) $doc['posts'] : 'an invalid number of', $posts ) ) );
		}
		$out = array();
		foreach ( $doc['speedups'] as $label => $speedup ) {
			if ( ( ! is_int( $speedup ) && ! is_float( $speedup ) ) || $speedup <= 0 ) {
				throw new \InvalidArgumentException( esc_html( (string) $label ) . ': the speed-up must be a number above 0.' );
			}
			$out[ (string) $label ] = (float) $speedup;
		}
		if ( array() === $out ) {
			throw new \InvalidArgumentException( 'no speed-ups.' );
		}
		return $out;
	}

	/**
	 * Per query, the row of two runs with the higher speed-up; the result counts as the same only if it was the
	 * same in both runs. Used to re-measure once before failing, so one noisy timing does not fail the gate.
	 *
	 * @param array<int,array{query:string,speedup:float,same:bool}> $first  Rows of the first run.
	 * @param array<int,array{query:string,speedup:float,same:bool}> $second Rows of the second run.
	 * @return array<int,array{query:string,speedup:float,same:bool}>
	 */
	public static function best( array $first, array $second ): array {
		$by = array();
		foreach ( $second as $row ) {
			$by[ $row['query'] ] = $row;
		}
		$out = array();
		foreach ( $first as $row ) {
			$other = $by[ $row['query'] ] ?? null;
			if ( null === $other ) {
				$out[] = $row;
				continue;
			}
			$pick         = (float) $other['speedup'] > (float) $row['speedup'] ? $other : $row;
			$pick['same'] = $row['same'] && $other['same'];
			$out[]        = $pick;
		}
		return $out;
	}

	/**
	 * Failures of a run against a baseline; an empty list means the gate passes.
	 *
	 * @param array<int,array{query:string,speedup:float,same:bool}> $rows      Rows from SpikeBenchmark::run().
	 * @param array<string,float>                                    $baseline  Query label => baseline speed-up.
	 * @param float                                                  $tolerance Allowed fractional drop, at least 0 and below 1.
	 * @return string[]
	 * @throws \InvalidArgumentException When the tolerance is outside [0, 1).
	 */
	public static function failures( array $rows, array $baseline, float $tolerance = self::TOLERANCE ): array {
		if ( $tolerance < 0.0 || $tolerance >= 1.0 ) {
			throw new \InvalidArgumentException( 'Tolerance ' . esc_html( (string) $tolerance ) . ' is outside [0, 1).' );
		}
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

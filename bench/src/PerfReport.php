<?php
/**
 * Compares the PerfBenchmark runs of ACF and NF.
 *
 * @package NFields\Bench
 */

declare(strict_types=1);

namespace NFields\Bench;

/**
 * Turns two result files into a Markdown table, and lists where NF differs from ACF or is too slow.
 */
final class PerfReport {

	/**
	 * Constructor.
	 *
	 * @param array{posts:int,side:string,results:array<string,array<string,mixed>>} $acf ACF run.
	 * @param array{posts:int,side:string,results:array<string,array<string,mixed>>} $nf  NF run.
	 * @throws \InvalidArgumentException When the runs are not of the same dataset and workloads.
	 */
	public function __construct( private readonly array $acf, private readonly array $nf ) {
		if ( $acf['posts'] !== $nf['posts'] || array_keys( $acf['results'] ) !== array_keys( $nf['results'] ) ) {
			throw new \InvalidArgumentException( 'The two runs are not of the same dataset and workloads.' );
		}
	}

	/**
	 * How many times faster NF is on a workload (query plus field time).
	 *
	 * @param string $label Workload.
	 * @return float
	 */
	public function ratio( string $label ): float {
		$nf = self::total( $this->nf['results'][ $label ] );
		return $nf > 0 ? self::total( $this->acf['results'][ $label ] ) / $nf : 0.0;
	}

	/**
	 * Workloads whose posts, totals or values differ.
	 *
	 * @return string[]
	 */
	public function differences(): array {
		$out = array();
		foreach ( $this->acf['results'] as $label => $a ) {
			foreach ( array( 'found', 'ids', 'values' ) as $part ) {
				if ( $a[ $part ] !== $this->nf['results'][ $label ][ $part ] ) {
					$out[] = sprintf( '%s: %s differ (ACF %s, NF %s)', $label, $part, $a[ $part ], $this->nf['results'][ $label ][ $part ] );
				}
			}
		}
		return $out;
	}

	/**
	 * Workloads on which NF is slower than it has to be.
	 *
	 * @param array<string,float> $least Least ratio by workload.
	 * @return string[]
	 */
	public function slow( array $least ): array {
		$out = array();
		foreach ( $least as $label => $want ) {
			if ( ! isset( $this->nf['results'][ $label ] ) ) {
				$out[] = sprintf( '%s: not run', $label );
			} elseif ( $this->ratio( $label ) < $want ) {
				$out[] = sprintf( '%s: %.2fx, expected at least %.2fx', $label, $this->ratio( $label ), $want );
			}
		}
		return $out;
	}

	/**
	 * Workloads below their floor, with the ratio reached.
	 *
	 * @param array<string,float> $least Least ratio by workload.
	 * @return array<string,float>
	 */
	public function slowLabels( array $least ): array {
		$out = array();
		foreach ( $least as $label => $want ) {
			if ( isset( $this->nf['results'][ $label ] ) && $this->ratio( $label ) < $want ) {
				$out[ $label ] = $this->ratio( $label );
			}
		}
		return $out;
	}

	/**
	 * Replace the timings of the workloads that were measured again by their median over the rounds.
	 *
	 * @param array{posts:int,side:string,results:array<string,array<string,mixed>>} $run    Run to update.
	 * @param array<int,array{results:array<string,array<string,mixed>>}>            $rounds Runs of some workloads again.
	 * @return array{posts:int,side:string,results:array<string,array<string,mixed>>}
	 */
	public static function mergeRounds( array $run, array $rounds ): array {
		foreach ( array_keys( $run['results'] ) as $label ) {
			foreach ( array( 'query_ms', 'field_ms' ) as $part ) {
				$values = array();
				foreach ( $rounds as $round ) {
					if ( isset( $round['results'][ $label ][ $part ] ) ) {
						$values[] = (float) $round['results'][ $label ][ $part ];
					}
				}
				if ( array() !== $values ) {
					sort( $values );
					$run['results'][ $label ][ $part ] = $values[ intdiv( count( $values ), 2 ) ];
				}
			}
		}
		return $run;
	}

	/**
	 * Markdown table.
	 *
	 * @return string
	 */
	public function markdown(): string {
		$md = sprintf( "%s posts\n\n| Workload | ACF ms (query + fields) | NF ms (query + fields) | NF faster | SQL, ACF / NF |\n| --- | ---: | ---: | ---: | ---: |\n", number_format( $this->acf['posts'] ) );
		foreach ( $this->acf['results'] as $label => $a ) {
			$n   = $this->nf['results'][ $label ];
			$md .= sprintf( "| %s | %.1f (%.1f + %.1f) | %.1f (%.1f + %.1f) | %.1fx | %d / %d |\n", $label, self::total( $a ), $a['query_ms'], $a['field_ms'], self::total( $n ), $n['query_ms'], $n['field_ms'], $this->ratio( $label ), $a['sql'], $n['sql'] );
		}
		return $md;
	}

	/**
	 * Query plus field time.
	 *
	 * @param array<string,mixed> $result Result.
	 * @return float
	 */
	private static function total( array $result ): float {
		return (float) $result['query_ms'] + (float) $result['field_ms'];
	}
}

<?php
/**
 * ACF against NF: the comparison of two runs (WP 3.22).
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__, 3 ) . '/bench/src/PerfReport.php';

use NFields\Bench\PerfReport;

/**
 * Speed-ups, differing results, and floors.
 */
class PerfReportTest extends WP_UnitTestCase {

	/**
	 * A run with one workload per entry.
	 *
	 * @param array<string,array{0:float,1:float,2?:string}> $times Label => query ms, field ms and result hash.
	 * @param int                                            $posts Dataset size.
	 * @return array{posts:int,side:string,results:array<string,array<string,mixed>>}
	 */
	private function measured( array $times, int $posts = 100 ): array {
		return array(
			'posts'   => $posts,
			'side'    => 'x',
			'results' => array_map(
				static fn( array $t ): array => array(
					'query_ms' => $t[0],
					'field_ms' => $t[1],
					'sql'      => 3,
					'runs'     => 1,
					'found'    => 5,
					'ids'      => $t[2] ?? 'same',
					'values'   => 'same',
				),
				$times
			),
		);
	}

	/**
	 * The speed-up counts query and field time, and the table shows both.
	 */
	public function test_ratio_and_table(): void {
		$report = new PerfReport( $this->measured( array( 'a' => array( 8.0, 2.0 ) ) ), $this->measured( array( 'a' => array( 1.0, 1.0 ) ) ) );
		$this->assertSame( 5.0, $report->ratio( 'a' ) );
		$this->assertStringContainsString( '| a | 10.0 (8.0 + 2.0) | 2.0 (1.0 + 1.0) | 5.0x | 3 / 3 |', $report->markdown() );
		$this->assertSame( array(), $report->differences() );
	}

	/**
	 * Other posts, totals or values are reported.
	 */
	public function test_differences(): void {
		$report = new PerfReport( $this->measured( array( 'a' => array( 1.0, 1.0 ) ) ), $this->measured( array( 'a' => array( 1.0, 1.0, 'other' ) ) ) );
		$this->assertCount( 1, $report->differences() );
		$this->assertStringContainsString( 'a: ids differ', $report->differences()[0] );
	}

	/**
	 * A workload below its floor fails, and so does one that did not run.
	 */
	public function test_slow(): void {
		$report = new PerfReport( $this->measured( array( 'a' => array( 10.0, 0.0 ) ) ), $this->measured( array( 'a' => array( 5.0, 0.0 ) ) ) );
		$this->assertSame( array(), $report->slow( array( 'a' => 2.0 ) ) );
		$this->assertCount( 1, $report->slow( array( 'a' => 2.1 ) ) );
		$this->assertSame( array( 'b: not run' ), $report->slow( array( 'b' => 1.0 ) ) );
	}

	/**
	 * Runs of different datasets or workloads are not comparable.
	 */
	public function test_other_dataset_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );
		new PerfReport( $this->measured( array( 'a' => array( 1.0, 1.0 ) ) ), $this->measured( array( 'a' => array( 1.0, 1.0 ) ), 200 ) );
	}

	/**
	 * Workloads below their floor are listed with the ratio reached.
	 */
	public function test_slow_labels(): void {
		$acf    = $this->measured(
			array(
				'a' => array( 8.0, 2.0 ),
				'b' => array( 1.0, 1.0 ),
			)
		);
		$nf     = $this->measured(
			array(
				'a' => array( 1.0, 1.0 ),
				'b' => array( 2.0, 2.0 ),
			)
		);
		$report = new PerfReport( $acf, $nf );
		$least  = array(
			'a' => 1.0,
			'b' => 0.8,
			'c' => 1.0,
		);
		$this->assertSame( array( 'b' => 0.5 ), $report->slowLabels( $least ) );
	}

	/**
	 * Measuring again replaces the timings by the median of the rounds and leaves the other workloads and the results alone.
	 */
	public function test_merge_rounds(): void {
		$run    = $this->measured(
			array(
				'a' => array( 9.0, 9.0 ),
				'b' => array( 4.0, 4.0 ),
			)
		);
		$rounds = array(
			$this->measured( array( 'a' => array( 10.0, 1.0 ) ) ),
			$this->measured( array( 'a' => array( 30.0, 3.0 ) ) ),
			$this->measured( array( 'a' => array( 20.0, 2.0 ) ) ),
		);
		$out    = PerfReport::mergeRounds( $run, $rounds );
		$this->assertSame( 20.0, $out['results']['a']['query_ms'] );
		$this->assertSame( 2.0, $out['results']['a']['field_ms'] );
		$this->assertSame( 4.0, $out['results']['b']['query_ms'] );
		$this->assertSame( 'same', $out['results']['a']['ids'] );
	}
}

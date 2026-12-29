<?php
/**
 * ACF against NF on the code a site really runs: WP_Query, get_field(), get_fields(), repeater loops, update_field().
 *
 * @package NFields\Bench
 */

declare(strict_types=1);

namespace NFields\Bench;

/**
 * Runs the same workloads on whichever plugin is active and records, for each, the time spent in queries and in field
 * values, the SQL statements, and hashes of the results. Two runs (one per plugin, on the same dataset) are compared by
 * PerfReport. Every timed run starts with nothing remembered from the one before, as a page request does.
 */
final class PerfBenchmark {

	/**
	 * Most timed runs per workload.
	 */
	public const RUNS = 11;

	/**
	 * Least timed runs of the save workload: it takes a few tens of milliseconds, so a median of a few runs moves with the machine.
	 */
	public const SAVE_RUNS = 15;

	/**
	 * Seconds after which a workload is not repeated any more (slow queries on big tables).
	 */
	private const BUDGET = 60.0;

	/**
	 * Fields read on a listing card.
	 */
	private const CARD = array( 'venue', 'price', 'event_date', 'capacity', 'featured', 'categories', 'artists', 'text_1' );

	/**
	 * Constructor.
	 *
	 * @param \wpdb   $wpdb    WordPress database.
	 * @param Dataset $dataset Dataset in the database.
	 * @param int     $runs    Most timed runs per workload.
	 */
	public function __construct( private readonly \wpdb $wpdb, private readonly Dataset $dataset, private readonly int $runs = self::RUNS ) {}

	/**
	 * The workloads: label => query arguments (or post IDs), and what is read on each post.
	 *
	 * @return array<string,array{query?:array<string,mixed>,ids?:int[],read:string}>
	 */
	public function workloads(): array {
		$list    = array(
			'post_type'      => Dataset::POST_TYPE,
			'posts_per_page' => 20,
		);
		$by_date = array(
			'meta_key' => 'event_date', // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'  => array(
				'meta_value' => 'ASC', // phpcs:ignore WordPress.DB.SlowDBQuery
				'ID'         => 'ASC',
			),
		);
		$archive = array(
			array(
				'key'   => 'featured',
				'value' => '1',
			),
			array(
				'key'     => 'event_date',
				'value'   => '20260101',
				'compare' => '>=',
				'type'    => 'DATE',
			),
		);
		$between = static fn( string $key, string $low, string $high, string $type ): array => array(
			'key'     => $key,
			'value'   => array( $low, $high ),
			'compare' => 'BETWEEN',
			'type'    => $type,
		);
		$like    = static fn( string $key, string $value ): array => array(
			'key'     => $key,
			'value'   => '"' . $value . '"',
			'compare' => 'LIKE',
		);
		$middle  = $this->dataset->start_id + intdiv( $this->dataset->posts, 2 );
		// phpcs:disable WordPress.DB.SlowDBQuery
		return array(
			'Newest 20 posts, no field filter'        => array(
				'query' => $list,
				'read'  => 'card',
			),
			'Filter on 2 fields, sort by date'        => array(
				'query' => $list + $by_date + array( 'meta_query' => $archive ),
				'read'  => 'card',
			),
			'The same, page 20'                       => array(
				'query' => $list + $by_date + array(
					'meta_query' => $archive,
					'paged'      => 20,
				),
				'read'  => 'card',
			),
			'Filter on 3 ranges, sort by date'        => array(
				'query' => $list + $by_date + array(
					'meta_query' => array(
						$between( 'price', '50', '150', 'NUMERIC' ),
						$between( 'capacity', '500', '5000', 'NUMERIC' ),
						$between( 'event_date', '20260101', '20261231', 'DATE' ),
					),
				),
				'read'  => 'card',
			),
			'Filter on a multi-value choice'          => array(
				'query' => $list + array(
					'meta_query' => array( $like( 'categories', 'music' ) ),
				),
				'read'  => 'card',
			),
			'Reverse relationship'                    => array(
				'query' => $list + array(
					'meta_query' => array( $like( 'artists', '123' ) ),
				),
				'read'  => 'card',
			),
			'Either of 2 fields (OR)'                 => array(
				'query' => $list + array(
					'meta_query' => array(
						'relation' => 'OR',
						array(
							'key'   => 'venue',
							'value' => 'Venue 7',
						),
						$between( 'price', '498', '500', 'NUMERIC' ),
					),
				),
				'read'  => 'card',
			),
			'One post, every field and its repeater'  => array(
				'ids'  => array( $middle ),
				'read' => 'all',
			),
			'100 posts, every field and its repeater' => array(
				'ids'  => range( $middle, $middle + min( 100, $this->dataset->posts - intdiv( $this->dataset->posts, 2 ) ) - 1 ),
				'read' => 'all',
			),
			'Save every field of one post'            => array(
				'ids'  => array( $middle ),
				'read' => 'save',
			),
			'Save every field of one post, as its form does' => array(
				'ids'  => array( $middle ),
				'read' => 'form',
			),
		);
		// phpcs:enable
	}

	/**
	 * Run every workload.
	 *
	 * @param \Closure|null $progress Called with each label before it runs.
	 * @param string[]|null $only     Run only these workloads (all when null).
	 * @return array<string,array{query_ms:float,field_ms:float,sql:int,runs:int,found:int,ids:string,values:string}>
	 */
	public function run( ?\Closure $progress = null, ?array $only = null ): array {
		$out = array();
		foreach ( $this->workloads() as $label => $work ) {
			if ( null !== $only && ! in_array( $label, $only, true ) ) {
				continue;
			}
			if ( null !== $progress ) {
				$progress( $label );
			}
			$started = microtime( true );
			$query   = array();
			$field   = array();
			$last    = array();
			$runs    = 'save' === $work['read'] ? max( $this->runs, self::SAVE_RUNS ) : $this->runs;
			$this->once( $work, 0 ); // Warms the database's own cache, the same for both plugins.
			for ( $i = 1; $i <= $runs; $i++ ) {
				$last    = $this->once( $work, $i );
				$query[] = $last['query_ms'];
				$field[] = $last['field_ms'];
				if ( microtime( true ) - $started > self::BUDGET ) {
					break;
				}
			}
			$last['query_ms'] = self::median( $query );
			$last['field_ms'] = self::median( $field );
			$last['runs']     = count( $query );
			$out[ $label ]    = $last;
		}
		return $out;
	}

	/**
	 * One run of a workload.
	 *
	 * @param array{query?:array<string,mixed>,ids?:int[],read:string} $work Workload.
	 * @param int                                                      $turn Run number (a save writes other values each turn).
	 * @return array{query_ms:float,field_ms:float,sql:int,runs:int,found:int,ids:string,values:string}
	 */
	private function once( array $work, int $turn ): array {
		$this->forget();
		$before = $this->wpdb->num_queries;
		$found  = 0;
		$t      = microtime( true );
		if ( isset( $work['query'] ) ) {
			$query = new \WP_Query( $work['query'] );
			$found = (int) $query->found_posts;
			$ids   = array_map( 'intval', wp_list_pluck( $query->posts, 'ID' ) );
		} else {
			$ids = $work['ids'] ?? array();
			_prime_post_caches( $ids );
		}
		$query_ms = ( microtime( true ) - $t ) * 1000;
		$t        = microtime( true );
		$values   = match ( $work['read'] ) {
			'card' => array_map( array( $this, 'card' ), $ids ),
			'save' => array_map( fn( int $id ): array => $this->save( $id, $turn ), $ids ),
			'form' => array_map( fn( int $id ): array => $this->save( $id, $turn, true ), $ids ),
			default => array_map( array( $this, 'everything' ), $ids ),
		};
		return array(
			'query_ms' => $query_ms,
			'field_ms' => ( microtime( true ) - $t ) * 1000,
			'sql'      => $this->wpdb->num_queries - $before,
			'runs'     => 1,
			'found'    => $found,
			'ids'      => md5( (string) wp_json_encode( $ids ) ),
			'values'   => md5( (string) wp_json_encode( $values ) ),
		);
	}

	/**
	 * A listing card: eight fields and the first repeater row.
	 *
	 * @param int $id Post ID.
	 * @return array<string,mixed>
	 */
	private function card( int $id ): array {
		$out = array();
		foreach ( self::CARD as $name ) {
			$out[ $name ] = get_field( $name, $id );
		}
		if ( have_rows( 'sessions', $id ) ) {
			the_row();
			$out['first'] = get_sub_field( 'date' );
			reset_rows();
		}
		return $out;
	}

	/**
	 * A detail page: every field, and the repeater read row by row.
	 *
	 * @param int $id Post ID.
	 * @return array<string,mixed>
	 */
	private function everything( int $id ): array {
		$out = (array) get_fields( $id );
		while ( have_rows( 'sessions', $id ) ) {
			the_row();
			foreach ( Dataset::SESSION_SUBS as $sub ) {
				$out[ 'row_' . $sub ][] = get_sub_field( $sub );
			}
		}
		return $out;
	}

	/**
	 * Save every field of a post, one by one as an importer does, or in one call as the edit screen does. Values change on
	 * every turn, so none is skipped as unchanged.
	 *
	 * @param int  $id   Post ID.
	 * @param int  $turn Run number.
	 * @param bool $form Whether to save them in one call.
	 * @return array<string,mixed> What the post holds afterwards.
	 */
	private function save( int $id, int $turn, bool $form = false ): array {
		$record = $this->dataset->record( $id - $this->dataset->start_id );
		$values = array();
		foreach ( $record['fields'] as $name => $value ) {
			if ( 'event_date' === $name ) {
				$value = '2026' . sprintf( '%02d', 1 + $turn % 12 ) . '15';
			} elseif ( is_array( $value ) ) {
				$value = 0 === $turn % 2 ? $value : array_reverse( $value );
			} elseif ( 'featured' === $name ) {
				$value = $turn % 2;
			} else {
				$value = is_int( $value ) ? $value + $turn : $value . ' ' . $turn;
			}
			$values[ AcfMeta::key( $name ) ] = $value;
		}
		$record['sessions'][0]['room']       .= ' ' . $turn;
		$values[ AcfMeta::key( 'sessions' ) ] = $record['sessions'];
		if ( $form ) {
			acf_update_values( $values, $id );
		} else {
			foreach ( $values as $key => $value ) {
				update_field( $key, $value, $id );
			}
		}
		do_action( 'nfields/query/before' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- NF updates its query tables at the end of a request or before its next query; count it here.
		return array();
	}

	/**
	 * Forget everything a request would not know yet.
	 *
	 * @return void
	 */
	private function forget(): void {
		wp_cache_flush();
		if ( class_exists( '\\NFields\\Plugin' ) ) {
			do_action( 'nfields/loading/flush' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			\NFields\Plugin::fields()->flush();
			\NFields\Pivot\Pivot::definitionsChanged();
		}
		if ( defined( 'ACF_VERSION' ) && function_exists( 'acf_get_store' ) ) {
			acf_get_store( 'values' )->reset();
		}
	}

	/**
	 * Median.
	 *
	 * @param float[] $values Values.
	 * @return float
	 */
	private static function median( array $values ): float {
		sort( $values );
		return array() === $values ? 0.0 : $values[ intdiv( count( $values ), 2 ) ];
	}
}

<?php
/**
 * WP-CLI: wp nfields-bench ...
 *
 * @package NFields\Bench
 */

declare(strict_types=1);

namespace NFields\Bench;

/**
 * Generate, verify and fingerprint the benchmark dataset.
 */
final class DatasetCommand {

	/**
	 * Write the synthetic event catalogue to a store.
	 *
	 * ## OPTIONS
	 *
	 * [--posts=<n>]
	 * : Number of events (10000 or 100000 for the standard datasets).
	 * ---
	 * default: 10000
	 * ---
	 *
	 * [--seed=<n>]
	 * : Seed.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--start-id=<id>]
	 * : Post ID of the first event.
	 * ---
	 * default: 1000000
	 * ---
	 *
	 * [--store=<store>]
	 * : Target store (`acf` = wp_postmeta in ACF format, `nfields` = NF typed tables).
	 * ---
	 * default: acf
	 * options:
	 *   - acf
	 *   - nfields
	 * ---
	 *
	 * [--posts-exist]
	 * : With `--store=nfields`: the wp_posts rows were already written by the acf store; write only NF values.
	 *
	 * [--force]
	 * : Replace data already in the ID range.
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function generate( array $args, array $assoc ): void {
		unset( $args );
		$dataset = self::dataset( $assoc );
		$store   = self::store( $assoc );
		$found   = $store->existing( $dataset );
		// --posts-exist writes NF values for posts the acf store already created; those posts are expected.
		if ( 0 < $found && empty( $assoc['posts-exist'] ) ) {
			if ( empty( $assoc['force'] ) ) {
				\WP_CLI::error( "{$found} posts already exist in the ID range; pass --force to replace them." );
			}
			$store->clear( $dataset );
		}
		$start = microtime( true );
		$store->write( $dataset );
		wp_cache_flush(); // Rows were written with raw SQL; drop any cached posts and meta.
		\WP_CLI::success( sprintf( 'Wrote %d events in %.1fs.', $dataset->posts, microtime( true ) - $start ) );
	}

	/**
	 * Read the store back and compare it with the dataset.
	 *
	 * ## OPTIONS
	 *
	 * [--posts=<n>]
	 * [--seed=<n>]
	 * [--start-id=<id>]
	 * [--store=<store>]
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function verify( array $args, array $assoc ): void {
		unset( $args );
		$dataset = self::dataset( $assoc );
		$bad     = self::store( $assoc )->verify( $dataset );
		if ( 0 < $bad ) {
			\WP_CLI::error( "{$bad} of {$dataset->posts} posts differ from the dataset." );
		}
		\WP_CLI::success( "All {$dataset->posts} posts match." );
	}

	/**
	 * Spike benchmark: WP_Query on wp_postmeta vs the NF pivot, on a dataset present in both stores.
	 *
	 * ## OPTIONS
	 *
	 * [--posts=<n>]
	 * [--seed=<n>]
	 * [--start-id=<id>]
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function spike( array $args, array $assoc ): void {
		unset( $args );
		global $wpdb;
		$dataset = self::dataset( $assoc );
		$bench   = new SpikeBenchmark( $wpdb, \NFields\Plugin::db() );
		$rows    = $bench->run( $bench->prepare( $dataset ) );
		\WP_CLI::line( SpikeBenchmark::markdown( $rows ) );
		foreach ( $rows as $row ) {
			if ( ! $row['same'] ) {
				\WP_CLI::error( 'NF and WP_Query differ on: ' . $row['query'] );
			}
		}
		\WP_CLI::success( 'All results identical.' );
	}

	/**
	 * Create the posts the dataset's relationship field points at.
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function artists( array $args, array $assoc ): void {
		unset( $args, $assoc );
		global $wpdb;
		$rows = array();
		for ( $id = 1; $id <= Dataset::ARTIST_POOL_SIZE; $id++ ) {
			$rows[] = sprintf( "(%d,1,'2024-01-01','2024-01-01','','Artist %d','','publish','artist-%d','','','2024-01-01','2024-01-01','','post')", $id, $id, $id );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Integers and constants only.
		$wpdb->query( "INSERT IGNORE INTO {$wpdb->posts} (ID,post_author,post_date,post_date_gmt,post_content,post_title,post_excerpt,post_status,post_name,to_ping,pinged,post_modified,post_modified_gmt,post_content_filtered,post_type) VALUES " . implode( ',', $rows ) );
		\WP_CLI::success( sprintf( '%d artists.', Dataset::ARTIST_POOL_SIZE ) );
	}

	/**
	 * Build NF's query table for the dataset (after `generate --store=nfields`).
	 *
	 * @subcommand build-pivot
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function build_pivot( array $args, array $assoc ): void {
		unset( $args, $assoc );
		$pivot = new \NFields\Pivot\Pivot( \NFields\Plugin::db(), \NFields\Plugin::fields(), \NFields\Plugin::store() );
		$set   = $pivot->findSetId( \NFields\Storage\ObjectType::Post, Dataset::POST_TYPE );
		if ( null === $set ) {
			\WP_CLI::error( 'NF has no pivot set for the dataset: is the collection registered, and ACF off?' );
		}
		$start = microtime( true );
		$rows  = $pivot->rebuildFromCore( $set );
		\WP_CLI::success( sprintf( '%d rows in %.1fs, %d slots.', $rows, microtime( true ) - $start, count( $pivot->slots( $set ) ) ) );
	}

	/**
	 * Time the workloads of a site (queries, field reads, a save) with whichever plugin is active.
	 *
	 * ## OPTIONS
	 *
	 * --out=<file>
	 * : File the results go to (JSON).
	 *
	 * [--posts=<n>]
	 * : Number of events in the dataset.
	 *
	 * [--seed=<n>]
	 * : Seed.
	 *
	 * [--start-id=<id>]
	 * : Post ID of the first event.
	 *
	 * [--runs=<n>]
	 * : Most timed runs per workload.
	 *
	 * [--only=<labels>]
	 * : Run only these workloads (labels separated by "|").
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function perf( array $args, array $assoc ): void {
		unset( $args );
		global $wpdb;
		$dataset = self::dataset( $assoc );
		$bench   = new PerfBenchmark( $wpdb, $dataset, max( 1, absint( $assoc['runs'] ?? PerfBenchmark::RUNS ) ) );
		$result  = array(
			'posts'   => $dataset->posts,
			'side'    => defined( 'ACF_VERSION' ) ? 'acf' : 'nfields',
			'results' => $bench->run( static fn( string $label ) => \WP_CLI::log( $label ), isset( $assoc['only'] ) ? explode( '|', (string) $assoc['only'] ) : null ),
		);
		file_put_contents( $assoc['out'], wp_json_encode( $result, JSON_PRETTY_PRINT ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		\WP_CLI::success( sprintf( '%s results in %s.', strtoupper( $result['side'] ), $assoc['out'] ) );
	}

	/**
	 * Time registering many post types on the active plugin (ACF or NF).
	 *
	 * ## OPTIONS
	 *
	 * [--types=<n>]
	 * : Post types to register. Default 50.
	 *
	 * [--runs=<n>]
	 * : Timed runs. Default 11.
	 *
	 * [--out=<file>]
	 * : Write the result as JSON.
	 *
	 * @subcommand post-types
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function post_types( array $args, array $assoc ): void {
		unset( $args );
		$bench  = new PostTypeBenchmark( max( 1, absint( $assoc['types'] ?? 50 ) ), max( 1, absint( $assoc['runs'] ?? 11 ) ) );
		$result = $bench->run();
		if ( isset( $result['error'] ) ) {
			\WP_CLI::error( $result['error'] );
		}
		if ( isset( $assoc['out'] ) ) {
			file_put_contents( $assoc['out'], wp_json_encode( $result, JSON_PRETTY_PRINT ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		\WP_CLI::log( (string) wp_json_encode( $result ) );
		\WP_CLI::success( 'Done.' );
	}

	/**
	 * Compare two `perf` result files.
	 *
	 * ## OPTIONS
	 *
	 * <acf>
	 * : ACF results.
	 *
	 * <nfields>
	 * : NF results.
	 *
	 * [--least=<file>]
	 * : JSON file with the least speed-up by workload; fails when NF is below one.
	 *
	 * @subcommand perf-report
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function perf_report( array $args, array $assoc ): void {
		$read   = static fn( string $file ): array => (array) json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$report = new PerfReport( $read( $args[0] ), $read( $args[1] ) );
		\WP_CLI::line( $report->markdown() );
		$bad = $report->differences();
		if ( ! empty( $assoc['least'] ) ) {
			$bad = array_merge( $bad, $report->slow( $read( $assoc['least'] ) ) );
		}
		if ( array() !== $bad ) {
			\WP_CLI::error( implode( "\n", $bad ) );
		}
		\WP_CLI::success( 'NF returns what ACF returns on every workload.' );
	}

	/**
	 * Print the workloads on which NF is slower than a file allows, one per line (nothing when none).
	 *
	 * ## OPTIONS
	 *
	 * <acf>
	 * : ACF results.
	 *
	 * <nfields>
	 * : NF results.
	 *
	 * --least=<file>
	 * : JSON file with the least speed-up by workload.
	 *
	 * @subcommand perf-slow
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function perf_slow( array $args, array $assoc ): void {
		$read   = static fn( string $file ): array => (array) json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$report = new PerfReport( $read( $args[0] ), $read( $args[1] ) );
		foreach ( array_keys( $report->slowLabels( $read( $assoc['least'] ) ) ) as $label ) {
			\WP_CLI::line( (string) $label );
		}
	}

	/**
	 * Put the median timings of re-measured workloads into a result file.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Result file to update.
	 *
	 * <rounds>...
	 * : Result files of the re-measurement (one per round).
	 *
	 * @subcommand perf-merge
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function perf_merge( array $args, array $assoc ): void {
		unset( $assoc );
		$read = static fn( string $file ): array => (array) json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$file = array_shift( $args );
		$out  = PerfReport::mergeRounds( $read( $file ), array_map( $read, $args ) );
		file_put_contents( $file, wp_json_encode( $out, JSON_PRETTY_PRINT ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		\WP_CLI::success( sprintf( 'Merged %d rounds into %s.', count( $args ), $file ) );
	}

	/**
	 * Print the dataset fingerprint (sha256 of the logical records).
	 *
	 * ## OPTIONS
	 *
	 * [--posts=<n>]
	 * [--seed=<n>]
	 * [--start-id=<id>]
	 *
	 * @param string[]              $args  Positional args.
	 * @param array<string, string> $assoc Named args.
	 */
	public function fingerprint( array $args, array $assoc ): void {
		unset( $args );
		\WP_CLI::line( self::dataset( $assoc )->fingerprint() );
	}

	/**
	 * Build the dataset from CLI arguments.
	 *
	 * @param array<string, string> $assoc Named args.
	 */
	private static function dataset( array $assoc ): Dataset {
		try {
			return new Dataset(
				absint( $assoc['posts'] ?? 10000 ),
				absint( $assoc['seed'] ?? 1 ),
				absint( $assoc['start-id'] ?? 1000000 )
			);
		} catch ( \InvalidArgumentException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
	}

	/**
	 * Resolve the target store.
	 *
	 * @param array<string, string> $assoc Named args.
	 */
	private static function store( array $assoc ): StoreWriter {
		global $wpdb;
		$name = (string) ( $assoc['store'] ?? 'acf' );
		if ( 'nfields' === $name ) {
			return new NfStore( $wpdb, \NFields\Plugin::db(), empty( $assoc['posts-exist'] ) );
		}
		if ( 'acf' !== $name ) {
			\WP_CLI::error( "Unknown store '{$name}'." );
		}
		return new AcfStore( $wpdb );
	}
}

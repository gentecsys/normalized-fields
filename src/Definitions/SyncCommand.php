<?php
/**
 * WP-CLI: wp nfields sync, push definitions from this site to other sites of a network (WP 4.23b).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

defined( 'ABSPATH' ) || exit;

/**
 * Pushes stored post types, taxonomies and options pages to chosen sites with `NetworkSync`.
 */
final class SyncCommand {

	/**
	 * Constructor.
	 *
	 * @param Bundle      $bundle Exports the definitions of this site.
	 * @param NetworkSync $sync   Pushes a bundle to other sites.
	 */
	public function __construct( private readonly Bundle $bundle, private readonly NetworkSync $sync ) {}

	/**
	 * Push definitions from this site to other sites of the network.
	 *
	 * Run it as a network administrator (--user=<super admin>) on the site the definitions come from (--url=<that site>).
	 * Nothing is written on a site whose NF database needs an update. A site's own theme and plugin registrations are not
	 * loaded while the command works on it, so a clash with code that only that site registers is not reported.
	 *
	 * ## OPTIONS
	 *
	 * --sites=<sites>
	 * : Comma-separated site IDs, or `all` for every site of the network except this one.
	 *
	 * [--post-types[=<keys>]]
	 * : Push these post types (comma-separated keys); without a value, every stored post type.
	 *
	 * [--taxonomies[=<keys>]]
	 * : Push these taxonomies; without a value, every stored taxonomy.
	 *
	 * [--options-pages[=<slugs>]]
	 * : Push these options pages; without a value, every stored options page.
	 *
	 * [--on-conflict=<action>]
	 * : skip (default) or replace, for items a site already has.
	 *
	 * [--dry-run]
	 * : Say what would happen on each site; write nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields sync --sites=2,3 --post-types=book --dry-run --user=admin
	 *     wp nfields sync --sites=all --post-types --taxonomies --on-conflict=replace --user=admin
	 *
	 * @param string[]             $args  Unused.
	 * @param array<string,string> $assoc Flags.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc ): void {
		unset( $args );
		if ( ! is_multisite() ) {
			\WP_CLI::error( 'This is not a multisite network.' );
		}
		if ( ! current_user_can( 'manage_network' ) ) {
			\WP_CLI::error( 'Run this as a network administrator, for example with --user=<super admin>.' );
		}
		$conflict = (string) ( $assoc['on-conflict'] ?? 'skip' );
		if ( ! in_array( $conflict, array( 'skip', 'replace' ), true ) ) {
			\WP_CLI::error( 'Use --on-conflict=skip or --on-conflict=replace.' );
		}
		$dry    = ! empty( $assoc['dry-run'] );
		$sites  = $this->sites( (string) ( $assoc['sites'] ?? '' ) );
		$bundle = $this->bundle->export( $this->selection( $assoc ) );
		$items  = array();
		foreach ( array_keys( Bundle::KINDS ) as $kind ) {
			foreach ( is_array( $bundle[ $kind ] ?? null ) ? $bundle[ $kind ] : array() as $def ) {
				$key = is_array( $def ) ? (string) ( $def[ Bundle::KINDS[ $kind ] ] ?? '' ) : '';
				if ( '' !== $key ) {
					$items[] = $kind . ':' . $key;
				}
			}
		}
		if ( array() === $items ) {
			\WP_CLI::error( 'There is nothing stored to push.' );
		}
		$choices = array();
		if ( 'replace' === $conflict ) {
			foreach ( $sites as $id ) {
				$choices[ $id ] = array_fill_keys( $items, 'replace' );
			}
		}
		$reports = $this->sync->push( $bundle, $sites, $choices, $dry );
		if ( is_wp_error( $reports ) ) {
			\WP_CLI::error( $reports->get_error_message() );
		}
		$bad = 0;
		foreach ( $reports as $report ) {
			$bad += $this->print_report( $report ) ? 0 : 1;
		}
		if ( $bad > 0 ) {
			\WP_CLI::error( sprintf( '%d site(s) failed or were skipped.', $bad ) );
		}
		\WP_CLI::success( $dry ? 'Dry run: nothing written.' : sprintf( 'Pushed %d item(s) to %d site(s).', count( $items ), count( $sites ) ) );
	}

	/**
	 * Print one site's report.
	 *
	 * @param array<string,mixed> $report Report from NetworkSync.
	 * @return bool Whether the site went well.
	 */
	private function print_report( array $report ): bool {
		$status = (string) $report['status'];
		$line   = sprintf( 'Site %d: %s', (int) $report['site'], $status );
		if ( '' !== (string) $report['message'] ) {
			$line .= ' (' . (string) $report['message'] . ')';
		}
		\WP_CLI::line( $line );
		$result = (array) $report['result'];
		foreach ( (array) ( $result['items'] ?? array() ) as $row ) {
			$row = (array) $row;
			\WP_CLI::line( sprintf( '  %s:%s  %s', (string) $row['kind'], (string) $row['key'], (string) $row['status'] ) );
			foreach ( (array) $row['errors'] as $error ) {
				\WP_CLI::line( '    ' . (string) $error );
			}
		}
		foreach ( (array) ( $result['errors'] ?? array() ) as $id => $messages ) {
			\WP_CLI::line( '  ' . $id . ': ' . implode( ' ', (array) $messages ) );
		}
		foreach ( (array) ( $result['saved'] ?? array() ) as $id ) {
			\WP_CLI::line( '  saved ' . (string) $id );
		}
		foreach ( (array) ( $result['skipped'] ?? array() ) as $id ) {
			\WP_CLI::line( '  skipped ' . (string) $id );
		}
		return 'ok' === $status || ( 'dry_run' === $status && false !== ( $result['valid'] ?? true ) );
	}

	/**
	 * Target site IDs.
	 *
	 * @param string $value `--sites` value.
	 * @return int[]
	 */
	private function sites( string $value ): array {
		if ( 'all' === $value ) {
			$ids = array_map(
				'intval',
				get_sites(
					array(
						'fields'   => 'ids',
						'number'   => NetworkSync::MAX_SITES + 1,
						'archived' => 0,
						'deleted'  => 0,
						'spam'     => 0,
					)
				)
			);
			return array_values( array_diff( $ids, array( get_current_blog_id() ) ) );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $value ) ) ) ) );
		if ( array() === $ids ) {
			\WP_CLI::error( 'Give --sites=<ids> or --sites=all.' );
		}
		return $ids;
	}

	/**
	 * Which items to export, from the kind flags. No kind flag means every kind.
	 *
	 * @param array<string,string|true> $assoc Flags.
	 * @return array<string,string[]>
	 */
	private function selection( array $assoc ): array {
		$flags     = array(
			'post_types'    => 'post-types',
			'taxonomies'    => 'taxonomies',
			'options_pages' => 'options-pages',
		);
		$selection = array();
		foreach ( $flags as $kind => $flag ) {
			if ( ! isset( $assoc[ $flag ] ) ) {
				continue;
			}
			$value = $assoc[ $flag ];
			if ( true === $value || '' === $value ) {
				$selection[ $kind ] = array();
			} else {
				$selection[ $kind ] = array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) $value ) ) ) );
			}
		}
		return $selection;
	}
}

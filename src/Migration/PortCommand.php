<?php
/**
 * WP-CLI: wp nfields port (WP 2.6d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Port ACF data into NF from the command line.
 */
final class PortCommand {

	/**
	 * Dry-run report: what would be ported, and what would not.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table (default) or json.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function scan( array $args, array $assoc ): void {
		unset( $args );
		$scan = new ScanReport();
		if ( ! $scan->available() ) {
			\WP_CLI::error( 'ACF (or Secure Custom Fields) is not active.' );
		}
		$report = $scan->build();
		if ( 'json' === ( $assoc['format'] ?? '' ) ) {
			\WP_CLI::log( (string) wp_json_encode( $report, JSON_PRETTY_PRINT ) );
			return;
		}
		foreach ( (array) ( $report['collections'] ?? array() ) as $c ) {
			\WP_CLI::log( sprintf( '%s: %s', (string) ( $c['title'] ?? $c['key'] ?? '?' ), (string) ( $c['status'] ?? '?' ) ) );
		}
		foreach ( $report['offtype'] as $o ) {
			\WP_CLI::warning( sprintf( 'Field %s (%s) holds arrays in %s%d value(s); NF keeps them in nfields_json and they are not queryable.', $o['name'], $o['type'], $o['capped'] ? 'at least ' : '', $o['arrays'] ) );
		}
	}

	/**
	 * Register ACF field group definitions in NF without ACF running (field map, default pivot sets and slots).
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List the groups that would be registered, write nothing.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function definitions( array $args, array $assoc ): void {
		unset( $args );
		if ( ! \NFields\Install\Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF schema is behind. Run "wp nfields upgrade" first.' );
		}
		$source = new StoredDefinitions();
		$groups = $source->groups();
		foreach ( $source->skipped() as $key ) {
			\WP_CLI::warning( sprintf( 'Skipped %s: it holds a flexible content field, which NF does not support.', $key ) );
		}
		$active = array_values( array_filter( $groups, static fn( array $g ): bool => ! empty( $g['active'] ) ) );
		if ( isset( $assoc['dry-run'] ) ) {
			foreach ( $active as $g ) {
				\WP_CLI::log( sprintf( '%s: %s (%d field(s))', (string) $g['key'], (string) ( $g['title'] ?? '' ), count( (array) $g['fields'] ) ) );
			}
			\WP_CLI::success( sprintf( 'Dry run: %d group(s) would be registered.', count( $active ) ) );
			return;
		}
		( new \NFields\Pivot\LocalSync( Plugin::localRegistry() ) )->sync( $active );
		\WP_CLI::success( sprintf( 'Registered %d group(s).', count( $active ) ) );
	}

	/**
	 * Copy ACF values into NF. Safe to repeat: this is also the re-port.
	 *
	 * ## OPTIONS
	 *
	 * [--group=<group>]
	 * : Field group key, or "all". Ports its values from posts, terms, users, comments and options pages.
	 *
	 * [--post-type=<post_type>]
	 * : Instead of a group: the values of every field group, from the posts of one type only.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function run( array $args, array $assoc ): void {
		unset( $args );
		if ( isset( $assoc['group'] ) ) {
			$state = $this->runJob( GroupPortJob::PORT, $assoc );
			( new \NFields\Pivot\SlotSync() )->syncGroup( $assoc['group'] );
			if ( absint( $state['unsupported'] ) > 0 ) {
				\WP_CLI::warning( sprintf( '%d options page(s) with an ID of their own were left out: NF cannot store them.', absint( $state['unsupported'] ) ) );
			}
			\WP_CLI::success( sprintf( 'Ported %d value(s) from %d object(s).', absint( $state['values'] ), absint( $state['objects'] ) ) );
			return;
		}
		$state = $this->runJob( 'port_posts', $assoc );
		/**
		 * Fires after `wp nfields port run` ported a post type (WP-CLI only; trusted context).
		 *
		 * @param string $post_type Ported post type.
		 */
		do_action( 'nfields/port/finished', sanitize_key( $assoc['post-type'] ?? '' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		\WP_CLI::success( sprintf( 'Ported %d value(s) from %d post(s).', absint( $state['values'] ?? 0 ), absint( $state['posts'] ?? 0 ) ) );
	}

	/**
	 * Compare ACF and NF values and list the mismatches.
	 *
	 * ## OPTIONS
	 *
	 * [--group=<group>]
	 * : Field group key, or "all". Compares its values on posts, terms, users, comments and options pages.
	 *
	 * [--post-type=<post_type>]
	 * : Instead of a group: the values of every field group, on the posts of one type only.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function verify( array $args, array $assoc ): void {
		unset( $args );
		$state = $this->runJob( isset( $assoc['group'] ) ? GroupPortJob::VERIFY : 'port_verify', $assoc );
		$count = absint( $state['objects'] ?? $state['posts'] ?? 0 );
		foreach ( (array) ( $state['list'] ?? array() ) as $m ) {
			\WP_CLI::log( sprintf( 'Mismatch: object %s, field %s (%s)', (string) $m['object'], (string) $m['field'], implode( ', ', (array) $m['paths'] ) ) );
		}
		if ( absint( $state['mismatches'] ?? 0 ) > 0 ) {
			\WP_CLI::error( sprintf( '%d mismatch(es) in %d object(s). Run "wp nfields port run" for them again, then verify.', absint( $state['mismatches'] ), $count ) );
		}
		\WP_CLI::success( sprintf( 'Zero mismatches in %d object(s).', $count ) );
	}

	/**
	 * Start a job for a field group or post type, run it to the end and return its state.
	 *
	 * @param string               $key   Job type.
	 * @param array<string,string> $assoc Options.
	 * @return array<string,mixed>
	 */
	private function runJob( string $key, array $assoc ): array {
		$scan = new ScanReport();
		if ( ! $scan->available() ) {
			// Without ACF a port would read from NF, and a verify would compare NF with itself.
			\WP_CLI::error( 'ACF (or Secure Custom Fields) is not active.' );
		}
		$type = sanitize_key( $assoc['post-type'] ?? '' );
		if ( isset( $assoc['group'] ) ) {
			if ( ! $scan->portable( $assoc['group'] ) ) {
				\WP_CLI::error( 'No such field group, or it cannot be ported. "wp nfields port scan --format=json" lists the keys.' );
			}
		} elseif ( '' === $type ) {
			\WP_CLI::error( 'Pass --group=<group>, --group=all or --post-type=<post_type>.' );
		}
		$runner = Plugin::jobs();
		$id     = $runner->start( $key, isset( $assoc['group'] ) ? array( 'group' => $assoc['group'] ) : array( 'post_type' => $type ) );
		if ( '' === $id ) {
			\WP_CLI::error( 'Could not start the job (is the NF schema behind? run wp nfields upgrade).' );
		}
		$status = 'queued';
		while ( 'queued' === $status ) {
			$status = $runner->run( $id );
		}
		$record = $runner->record( $id );
		$state  = (array) ( $record['state'] ?? array() );
		if ( 'done' !== $status || '' !== (string) ( $state['error'] ?? '' ) ) {
			// A failed job keeps its exception on the record; the state's own error is often ''.
			$error = (string) ( $state['error'] ?? '' );
			\WP_CLI::error( sprintf( 'Job %s ended as %s: %s', $id, $status, '' !== $error ? $error : (string) ( $record['error'] ?? '' ) ) );
		}
		return $state;
	}
}

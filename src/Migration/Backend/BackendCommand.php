<?php
/**
 * WP-CLI: wp nfields backend copy (WP 5.7c).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration\Backend;

use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Copy the NF tables of the current site between MySQL and PostgreSQL, and compare the result.
 */
final class BackendCommand {

	/**
	 * Copy every NF table of this site and verify the copy (resumable; the target must be empty).
	 *
	 * With the NFIELDS_PGSQL_* constants set, the default copies MySQL into PostgreSQL. Writes must be paused ("wp maintenance-mode activate", which WordPress ends after ten minutes, or traffic stopped at the web server plus NFIELDS_WRITES_PAUSED); the outbox and the target must be empty. The copy stops if the pause ends. On a network, run it once per site with --url.
	 *
	 * ## OPTIONS
	 *
	 * [--direction=<direction>]
	 * : from-mysql (default) copies MySQL to PostgreSQL; to-mysql copies PostgreSQL back to MySQL.
	 *
	 * [--chunk=<rows>]
	 * : Rows per step (default 500).
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function copy( array $args, array $assoc ): void {
		unset( $args );
		$direction = BackendCopyJob::TO_MYSQL === ( $assoc['direction'] ?? '' ) ? BackendCopyJob::TO_MYSQL : BackendCopyJob::FROM_MYSQL;
		if ( isset( $assoc['direction'] ) && $assoc['direction'] !== $direction ) {
			\WP_CLI::error( 'Direction must be from-mysql or to-mysql.' );
		}
		$runner = Plugin::jobs();
		$id     = $runner->start(
			'backend_copy',
			array(
				'direction' => $direction,
				'chunk'     => absint( $assoc['chunk'] ?? BackendCopyJob::CHUNK ),
			)
		);
		if ( '' === $id ) {
			\WP_CLI::error( 'The NF schema is behind. Run "wp nfields upgrade" first.' );
		}
		$status = 'queued';
		while ( 'queued' === $status ) {
			$status = $runner->run( $id );
		}
		$record = $runner->record( $id );
		$state  = (array) ( $record['state'] ?? array() );
		if ( 'done' !== $status || '' !== (string) ( $state['error'] ?? '' ) ) {
			$error = CopyGuard::message( '' !== (string) ( $state['error'] ?? '' ) ? (string) $state['error'] : (string) ( $record['error'] ?? '' ) );
			\WP_CLI::error( sprintf( 'Copy %s ended as %s: %s', $id, $status, $error ) );
		}
		foreach ( (array) $state['copied'] as $table => $rows ) {
			\WP_CLI::log( sprintf( '%s: %d row(s) copied', (string) $table, (int) $rows ) );
		}
		foreach ( (array) $state['list'] as $line ) {
			\WP_CLI::warning( (string) $line );
		}
		if ( absint( $state['mismatches'] ) > 0 ) {
			\WP_CLI::error( sprintf( 'Verify found %d mismatch(es).', absint( $state['mismatches'] ) ) );
		}
		\WP_CLI::success( 'Copied and verified: zero mismatches.' );
	}
}

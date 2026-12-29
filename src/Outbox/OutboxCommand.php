<?php
/**
 * WP-CLI: wp nfields outbox.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Outbox;

use NFields\Install\Upgrader;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Inspect and replay writes that are waiting for PostgreSQL (a trusted context).
 */
final class OutboxCommand {

	/**
	 * Show the entries waiting to replay.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function status( array $args, array $assoc ): void {
		unset( $args, $assoc );
		$this->guard();
		$outbox = new OutboxStore();
		\WP_CLI::log( sprintf( '%d waiting.', $outbox->count() ) );
		foreach ( $outbox->pending( 200 ) as $entry ) {
			\WP_CLI::log(
				sprintf(
					'#%1$d type %2$d object %3$d queued %4$s attempts %5$d%6$s',
					$entry['id'],
					$entry['object_type'],
					$entry['object_id'],
					$entry['created'],
					$entry['attempts'],
					'' !== $entry['last_error'] ? ' error: ' . $entry['last_error'] : ''
				)
			);
		}
	}

	/**
	 * Replay waiting entries now, in order, stopping at the first failure.
	 *
	 * ## OPTIONS
	 *
	 * [--budget=<seconds>]
	 * : Seconds to work. Default 60.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function replay( array $args, array $assoc ): void {
		unset( $args );
		$this->guard();
		$result = ( new OutboxReplayer( Plugin::db(), new OutboxStore() ) )->run( max( 1, absint( $assoc['budget'] ?? 60 ) ) );
		if ( $result['remaining'] > 0 ) {
			OutboxCron::schedule( $result['wait'] );
			\WP_CLI::warning( sprintf( 'Replayed %1$d; %2$d still waiting (%3$s).', $result['replayed'], $result['remaining'], '' !== $result['error'] ? $result['error'] : 'out of time' ) );
			return;
		}
		\WP_CLI::success( sprintf( 'Replayed %d; the outbox is empty.', $result['replayed'] ) );
	}

	/**
	 * Stop unless NF data is on PostgreSQL and the schema is current.
	 *
	 * @return void
	 */
	private function guard(): void {
		if ( ! \NFields\Backend\BackendFactory::isPgsql() ) {
			\WP_CLI::error( 'NF data is not on PostgreSQL; there is no outbox to replay.' );
		}
		if ( ! Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF schema is behind; run wp nfields upgrade first.' );
		}
	}
}

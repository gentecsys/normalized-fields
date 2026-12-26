<?php
/**
 * WP-Cron event that replays the outbox.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Outbox;

use NF\Install\Upgrader;
use NF\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The single event `nf_outbox_replay`. A queued write schedules it; each run replays what it can and schedules the
 * next run while entries remain (backoff in OutboxReplayer). WP-Cron only. It runs no DDL: while the schema is behind
 * it does nothing and tries again later.
 */
final class OutboxCron {

	/**
	 * Event hook.
	 */
	public const HOOK = 'nf_outbox_replay';

	/**
	 * Wait while the schema is behind, in seconds.
	 */
	private const BEHIND_WAIT = 300;

	/**
	 * Hook the event.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\\WP_CLI' ) ) {
			\WP_CLI::add_command( 'nf outbox', OutboxCommand::class );
		}
	}

	/**
	 * Queue a run, unless one is already queued.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	public static function schedule( int $delay = 0 ): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + max( 0, $delay ), self::HOOK );
		}
	}

	/**
	 * Replay the outbox for a slice of time (filter `nf/jobs/budget`, as for jobs).
	 *
	 * @return void
	 */
	public function run(): void {
		if ( ! Upgrader::isCurrent() ) {
			self::schedule( self::BEHIND_WAIT );
			return;
		}
		$budget = max( 1, (int) apply_filters( 'nf/jobs/budget', 15 ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$wait   = 60;
		try {
			$result = ( new OutboxReplayer( Plugin::db(), new OutboxStore() ) )->run( $budget );
			$wait   = $result['remaining'] > 0 ? $result['wait'] : 0;
		} finally {
			// Whatever happened, entries that wait keep an event queued (this one was removed before it ran).
			if ( 0 !== $wait ) {
				self::schedule( $wait );
			}
		}
	}
}

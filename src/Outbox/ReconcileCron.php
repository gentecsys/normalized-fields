<?php
/**
 * Daily WP-Cron event that queues the reconcile job.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Outbox;

use Closure;
use NFields\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Only when NF data is on PostgreSQL. The event is scheduled from the admin (a visitor request never writes the cron
 * option); the job does the work in slices through the normal job runner.
 */
final class ReconcileCron {

	/**
	 * Event hook.
	 */
	public const HOOK = 'nfields_reconcile_check';

	/**
	 * Constructor.
	 *
	 * @param Closure $start `fn( array $args ): string` that starts the job.
	 */
	public function __construct( private Closure $start ) {}

	/**
	 * Hook the event.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'syncSchedule' ) );
		add_action( self::HOOK, array( $this, 'queue' ) );
	}

	/**
	 * Keep the daily event scheduled. Admin only.
	 *
	 * @return void
	 */
	public function syncSchedule(): void {
		if ( current_user_can( 'manage_options' ) && false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Cron event: queue the job. It removes values left by deleted objects unless the `nfields/reconcile/fix` filter
	 * returns false, in which case it only reports.
	 *
	 * @return void
	 */
	public function queue(): void {
		if ( ! Upgrader::isCurrent() ) {
			return;
		}
		/**
		 * Whether the scheduled reconcile removes what it finds (default true).
		 *
		 * @param bool $fix Remove.
		 */
		$fix = (bool) apply_filters( 'nfields/reconcile/fix', true ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		( $this->start )( array( 'fix' => $fix ) );
	}
}

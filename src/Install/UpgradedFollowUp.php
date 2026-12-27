<?php
/**
 * The `nf/upgraded` follow-up an upgrade held back while writes were paused.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Install;

use NF\Pivot\SlotSync;

defined( 'ABSPATH' ) || exit;

/**
 * Fires the held `nf/upgraded` once writes resume, on the first request from an administrator in the admin or WP-CLI.
 * It never upgrades: only activation, the admin button and `wp nf upgrade` do (see Upgrader).
 */
final class UpgradedFollowUp {

	/**
	 * Hook the check, late on `init`.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'fire' ), 100 );
	}

	/**
	 * Fire the held `nf/upgraded` once, when writes are no longer paused. Visitors never pay for the check.
	 *
	 * @return void
	 */
	public function fire(): void {
		if ( ! SlotSync::trusted() || Upgrader::writesPaused() ) {
			return;
		}
		$from = get_option( Upgrader::UPGRADED_PENDING, false );
		if ( false === $from ) {
			return;
		}
		delete_option( Upgrader::UPGRADED_PENDING );
		do_action( 'nf/upgraded', (int) $from, Upgrader::SCHEMA_VERSION ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}
}

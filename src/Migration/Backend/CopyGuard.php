<?php
/**
 * Preconditions of a backend copy (WP 5.7d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration\Backend;

use NFields\Backend\BackendInterface;
use NFields\Outbox\OutboxStore;

defined( 'ABSPATH' ) || exit;

/**
 * A copy of live data is only meaningful while nothing writes to the source. Refuses to start while writes are
 * not paused, while the PostgreSQL outbox still holds queued writes, or while the target already has rows.
 */
final class CopyGuard {

	public const NOT_PAUSED    = 'writes_not_paused';
	public const OUTBOX_FILLED = 'outbox_not_empty';
	public const TARGET_FILLED = 'target_not_empty';
	public const PAUSE_ENDED   = 'writes_resumed';

	/**
	 * Constructor.
	 *
	 * @param OutboxStore   $outbox Outbox of queued PostgreSQL writes (always MySQL).
	 * @param \Closure|null $paused fn(): bool, whether writes are paused; defaults to self::writesPaused().
	 */
	public function __construct( private OutboxStore $outbox, private ?\Closure $paused = null ) {}

	/**
	 * Whether writes are paused: the NFIELDS_WRITES_PAUSED constant is true, or WordPress is in maintenance mode.
	 *
	 * @return bool
	 */
	public static function writesPaused(): bool {
		$paused = ( defined( 'NFIELDS_WRITES_PAUSED' ) && true === NFIELDS_WRITES_PAUSED ) || ( function_exists( 'wp_is_maintenance_mode' ) && wp_is_maintenance_mode() );
		/**
		 * Filters whether NF treats writes as paused (a backend cutover): automatic syncs then write nothing.
		 *
		 * @param bool $paused NFIELDS_WRITES_PAUSED is true, or maintenance mode is on.
		 */
		return (bool) apply_filters( 'nfields/writes_paused', $paused ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Whether writes are paused right now. The job asks before every batch: WordPress ends maintenance mode by itself
	 * ten minutes after it began, so a long copy can outlive the pause.
	 *
	 * @return bool
	 */
	public function paused(): bool {
		return null !== $this->paused ? (bool) ( $this->paused )() : self::writesPaused();
	}

	/**
	 * First failing precondition.
	 *
	 * @param BackendInterface $target Backend the copy writes to.
	 * @return string Error code, or an empty string when the copy may start.
	 */
	public function check( BackendInterface $target ): string {
		if ( ! $this->paused() ) {
			return self::NOT_PAUSED;
		}
		if ( $this->outbox->count() > 0 ) {
			return self::OUTBOX_FILLED;
		}
		$verifier = new CopyVerifier( $target, $target );
		foreach ( BackendCopyJob::tables() as $table ) {
			$spec = TableSpec::find( $table );
			if ( null !== $spec && $verifier->count( $target, $spec ) > 0 ) {
				return self::TARGET_FILLED;
			}
		}
		return '';
	}

	/**
	 * Plain-language text for an error code.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	public static function message( string $code ): string {
		switch ( $code ) {
			case self::NOT_PAUSED:
				return 'Writes are not paused. Run "wp maintenance-mode activate", or stop traffic at the web server and define NFIELDS_WRITES_PAUSED as true in wp-config.php (the constant only confirms the pause; it does not stop writes).';
			case self::PAUSE_ENDED:
				return 'Writes stopped being paused during the copy (WordPress ends maintenance mode ten minutes after it began), so the copy stopped. Pause writes again, empty the target and run the copy again.';
			case self::OUTBOX_FILLED:
				return 'The outbox still holds queued writes. Run "wp nfields outbox replay" until "wp nfields outbox status" shows none.';
			case self::TARGET_FILLED:
				return 'The target already holds NF rows. A copy needs an empty target; clear it or use a new database.';
			case 'pgsql_not_configured':
				return 'PostgreSQL is not configured. Define the NFIELDS_PGSQL_* constants in wp-config.php.';
			default:
				return $code;
		}
	}
}

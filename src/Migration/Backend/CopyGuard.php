<?php
/**
 * Preconditions of a backend copy (WP 5.7d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration\Backend;

use NF\Backend\BackendInterface;
use NF\Outbox\OutboxStore;

defined( 'ABSPATH' ) || exit;

/**
 * A copy of live data is only meaningful while nothing writes to the source. Refuses to start while writes are
 * not paused, while the PostgreSQL outbox still holds queued writes, or while the target already has rows.
 */
final class CopyGuard {

	public const NOT_PAUSED    = 'writes_not_paused';
	public const OUTBOX_FILLED = 'outbox_not_empty';
	public const TARGET_FILLED = 'target_not_empty';

	/**
	 * Constructor.
	 *
	 * @param OutboxStore   $outbox Outbox of queued PostgreSQL writes (always MySQL).
	 * @param \Closure|null $paused fn(): bool, whether writes are paused; defaults to self::writesPaused().
	 */
	public function __construct( private OutboxStore $outbox, private ?\Closure $paused = null ) {}

	/**
	 * Whether writes are paused: the NF_WRITES_PAUSED constant is true, or WordPress is in maintenance mode.
	 *
	 * @return bool
	 */
	public static function writesPaused(): bool {
		if ( defined( 'NF_WRITES_PAUSED' ) && true === NF_WRITES_PAUSED ) {
			return true;
		}
		return function_exists( 'wp_is_maintenance_mode' ) && wp_is_maintenance_mode();
	}

	/**
	 * First failing precondition.
	 *
	 * @param BackendInterface $target Backend the copy writes to.
	 * @return string Error code, or an empty string when the copy may start.
	 */
	public function check( BackendInterface $target ): string {
		$paused = null !== $this->paused ? (bool) ( $this->paused )() : self::writesPaused();
		if ( ! $paused ) {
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
				return 'Writes are not paused. Pause them first: define NF_WRITES_PAUSED as true in wp-config.php, or run "wp maintenance-mode activate".';
			case self::OUTBOX_FILLED:
				return 'The outbox still holds queued writes. Run "wp nf outbox replay" until "wp nf outbox status" shows none.';
			case self::TARGET_FILLED:
				return 'The target already holds NF rows. A copy needs an empty target; clear it or use a new database.';
			case 'pgsql_not_configured':
				return 'PostgreSQL is not configured. Define the NF_PGSQL_* constants in wp-config.php.';
			default:
				return $code;
		}
	}
}

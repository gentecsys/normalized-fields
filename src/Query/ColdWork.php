<?php
/**
 * Request-level policy for cold queries: who is limited, and the statement timeout (WP 3.9e2).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Query;

defined( 'ABSPATH' ) || exit;

/**
 * Anonymous web requests run cold queries under a statement timeout, and live counts take a count slot.
 * REST routes hold their own slot and wrap the work in `scope()`, so the same work is never slotted twice.
 * CLI, cron and logged-in requests are exempt.
 */
final class ColdWork {

	/**
	 * Default statement timeout in milliseconds.
	 */
	public const TIMEOUT_MS = 250;

	/**
	 * Nesting depth of caller-held slots.
	 *
	 * @var int
	 */
	private static int $held = 0;

	/**
	 * Test seam: force the anonymous-web decision (null = detect).
	 *
	 * @var bool|null
	 */
	private static ?bool $forced = null;

	/**
	 * Run work whose slot the caller already holds: the timeout applies and no second slot is taken.
	 *
	 * @param \Closure $work Work.
	 * @return mixed
	 */
	public static function scope( \Closure $work ): mixed {
		++self::$held;
		try {
			return $work();
		} finally {
			--self::$held;
		}
	}

	/**
	 * Whether a caller holds a slot for the running work.
	 *
	 * @return bool
	 */
	public static function held(): bool {
		return self::$held > 0;
	}

	/**
	 * Whether this is an anonymous web request (not CLI, cron or logged in).
	 *
	 * @return bool
	 */
	public static function anonymousWeb(): bool {
		if ( null !== self::$forced ) {
			return self::$forced;
		}
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || 'cli' === PHP_SAPI ) {
			return false;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return false;
		}
		return function_exists( 'is_user_logged_in' ) && \NFields\Rest\LimitScope::limited();
	}

	/**
	 * Statement timeout for the running cold work, 0 when none applies.
	 *
	 * @return int Milliseconds.
	 */
	public static function timeoutMs(): int {
		if ( ! self::held() && ! self::anonymousWeb() ) {
			return 0;
		}
		return max( 0, (int) apply_filters( 'nfields/rest/statement_timeout_ms', self::TIMEOUT_MS ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Whether a database error message means the statement timeout fired (MySQL 3024, MariaDB 1969, PostgreSQL 57014).
	 *
	 * @param string $message Error text.
	 * @return bool
	 */
	public static function isTimeout( string $message ): bool {
		return false !== stripos( $message, 'maximum statement execution time' ) || false !== stripos( $message, 'max_statement_time' ) || false !== stripos( $message, 'canceling statement due to statement timeout' );
	}

	/**
	 * Force the anonymous-web decision in tests; null restores detection.
	 *
	 * @internal
	 * @param bool|null $anonymous Forced value.
	 * @return void
	 */
	public static function forceAnonymous( ?bool $anonymous ): void {
		self::$forced = $anonymous;
	}
}

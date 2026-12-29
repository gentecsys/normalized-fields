<?php
/**
 * The PDO connection to PostgreSQL, with timeouts, retry and a circuit breaker.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend\Pgsql;

use Closure;
use PDO;
use PDOException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Opens the connection lazily (a request that never touches NF fields never connects) and keeps the session state
 * pooler-safe: nothing is set on the session. Each unit of work is one transaction that starts with
 * `SET LOCAL search_path` and `SET LOCAL statement_timeout`, which a transaction-mode pooler (PgBouncer, RDS Proxy,
 * Neon's pooled endpoint, Supavisor) keeps for exactly that transaction. Prepared statements are emulated on the client.
 *
 * When the database cannot be reached, is too slow or drops the link, the failure is counted by the breaker and
 * surfaces as PgsqlUnavailableException; once the breaker is open calls fail at once without connecting. Errors that
 * come from the SQL itself (syntax, constraints) pass through unchanged and do not count.
 */
final class PgsqlConnection {

	/**
	 * The open connection.
	 *
	 * @var PDO|null
	 */
	private ?PDO $pdo = null;

	/**
	 * Connector, so tests can fail it.
	 *
	 * @var Closure
	 */
	private Closure $connector;

	/**
	 * Pause between connect attempts, in microseconds.
	 *
	 * @var Closure
	 */
	private Closure $pause;

	/**
	 * Constructor.
	 *
	 * @param PgsqlConfig    $config    Settings.
	 * @param CircuitBreaker $breaker   Breaker.
	 * @param Closure|null   $connector fn( PgsqlConfig ): PDO; null for the real one.
	 * @param Closure|null   $pause     fn( int $microseconds ): void; null for usleep.
	 */
	public function __construct( private readonly PgsqlConfig $config, private readonly CircuitBreaker $breaker, ?Closure $connector = null, ?Closure $pause = null ) {
		$this->connector = $connector ?? static fn( PgsqlConfig $c ): PDO => self::open( $c );
		$this->pause     = $pause ?? static function ( int $us ): void {
			usleep( $us );
		};
	}

	/**
	 * Run a unit of work in one transaction. Commits on return, rolls back on a throw.
	 *
	 * @param callable $fn fn( PDO $pdo ): mixed.
	 * @return mixed What $fn returned.
	 * @throws PgsqlUnavailableException When the database is down, too slow or the breaker is open.
	 * @throws Throwable Any other error from $fn.
	 */
	public function transaction( callable $fn ): mixed {
		$reused = null !== $this->pdo;
		$pdo    = $this->pdo();
		try {
			try {
				$this->begin( $pdo );
			} catch ( Throwable $e ) {
				if ( ! $reused || ! self::isOutage( $e ) ) {
					throw $e;
				}
				// A kept connection that died while idle (server restart, pooler idle timeout): nothing has run yet,
				// so open a fresh one once instead of failing the call and counting it against the breaker.
				$this->rollBack( $pdo );
				$this->pdo = null;
				$pdo       = $this->pdo();
				$this->begin( $pdo );
			}
			$result = $fn( $pdo );
			$pdo->commit();
		} catch ( PgsqlUnavailableException $e ) {
			// The reconnect failed (pdo() has counted it), or the unit of work passed one up.
			$this->rollBack( $pdo );
			throw $e;
		} catch ( Throwable $e ) {
			$this->rollBack( $pdo );
			if ( ! self::isOutage( $e ) ) {
				// The link worked (the error came from the SQL), so a half-open probe has proved the database is back.
				$this->breaker->recordSuccess();
				throw $e;
			}
			$this->pdo = null;
			$this->breaker->recordFailure();
			throw new PgsqlUnavailableException( 'PostgreSQL is not available (' . self::reason( $e ) . ').', false ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- SQLSTATE only.
		}
		$this->breaker->recordSuccess();
		return $result;
	}

	/**
	 * Start the transaction with its local settings.
	 *
	 * @param PDO $pdo Connection.
	 * @return void
	 */
	private function begin( PDO $pdo ): void {
		$pdo->beginTransaction();
		$pdo->exec( 'SET LOCAL search_path TO ' . $this->config->schema . ', pg_catalog' );
		$pdo->exec( 'SET LOCAL statement_timeout = ' . $this->config->statementTimeoutMs );
	}

	/**
	 * Whether the database answers.
	 *
	 * @return bool
	 */
	public function ping(): bool {
		return null !== $this->latencyMs();
	}

	/**
	 * Round-trip time of `SELECT 1`, for the health screen.
	 *
	 * @return float|null Milliseconds, or null when the database is not available.
	 */
	public function latencyMs(): ?float {
		$start = hrtime( true );
		try {
			$this->transaction(
				static function ( PDO $pdo ): void {
					$pdo->query( 'SELECT 1' )->fetchColumn();
				}
			);
		} catch ( PgsqlUnavailableException ) {
			return null;
		}
		return ( hrtime( true ) - $start ) / 1e6;
	}

	/**
	 * Breaker state, for the status screen.
	 *
	 * @return array{open:bool,failures:int,retry_in:int}
	 */
	public function state(): array {
		return $this->breaker->status();
	}

	/**
	 * Drop the connection (it is reopened on the next call).
	 *
	 * @return void
	 */
	public function disconnect(): void {
		$this->pdo = null;
	}

	/**
	 * The raw connection for the schema migrator, which runs its own transactions (activation, the update button and
	 * `wp nfields upgrade` only).
	 *
	 * @return PDO
	 * @throws PgsqlUnavailableException When the breaker is open or every attempt failed.
	 */
	public function migrationPdo(): PDO {
		return $this->pdo();
	}

	/**
	 * The connection, opened on first use.
	 *
	 * @return PDO
	 * @throws PgsqlUnavailableException When the breaker is open or every attempt failed.
	 */
	private function pdo(): PDO {
		if ( null !== $this->pdo ) {
			return $this->pdo;
		}
		if ( ! $this->breaker->allow() ) {
			throw new PgsqlUnavailableException( 'PostgreSQL is marked unavailable; retrying shortly.', true );
		}
		$last = null;
		for ( $attempt = 1; $attempt <= $this->config->connectAttempts; $attempt++ ) {
			try {
				$this->pdo = ( $this->connector )( $this->config );
				return $this->pdo;
			} catch ( Throwable $e ) {
				$last = $e;
				if ( self::isAuthFailure( $e ) ) {
					break;
				}
				if ( $attempt < $this->config->connectAttempts ) {
					( $this->pause )( 100000 * $attempt );
				}
			}
		}
		$this->breaker->recordFailure();
		throw new PgsqlUnavailableException( 'PostgreSQL could not be reached (' . self::reason( $last ) . ').', false ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- SQLSTATE only.
	}

	/**
	 * Open a PDO connection.
	 *
	 * @param PgsqlConfig $config Settings.
	 * @return PDO
	 * @throws PDOException When it fails.
	 */
	private static function open( PgsqlConfig $config ): PDO {
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- the PostgreSQL backend is the one place that opens PDO.
		return new PDO(
			$config->dsn(),
			$config->user,
			$config->password(),
			array(
				PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_EMULATE_PREPARES   => true,
				PDO::ATTR_STRINGIFY_FETCHES  => false,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				PDO::ATTR_PERSISTENT         => $config->persistent,
			)
		);
	}

	/**
	 * Roll back, ignoring a dead connection.
	 *
	 * @param PDO $pdo Connection.
	 * @return void
	 */
	private function rollBack( PDO $pdo ): void {
		try {
			if ( $pdo->inTransaction() ) {
				$pdo->rollBack();
			}
		} catch ( Throwable ) {
			unset( $pdo );
		}
	}

	/**
	 * Whether an error means the database is unreachable or too slow (as opposed to a bad statement).
	 *
	 * @param Throwable $e Error.
	 * @return bool
	 */
	public static function isOutage( Throwable $e ): bool {
		if ( ! $e instanceof PDOException ) {
			return false;
		}
		$state = self::sqlState( $e );
		if ( '08P01' === $state ) {
			return false; // Protocol violation: bad bind data, not a lost link.
		}
		if ( str_starts_with( $state, '08' ) || in_array( $state, array( '57014', '57P01', '57P02', '57P03', '53300', '53400', '53200', '58030', '25P03' ), true ) ) {
			return true;
		}
		// The message decides only when there is no usable SQLSTATE: it can carry user data (constraint DETAIL).
		if ( '' !== $state && 'HY000' !== $state ) {
			return false;
		}
		return 1 === preg_match( '/server closed the connection|terminating connection|connection to server|could not (?:connect|receive|send)|no connection to the server|SSL (?:SYSCALL|error)|timeout expired|canceling statement due to statement timeout/i', $e->getMessage() );
	}

	/**
	 * Whether a connect failure is a wrong password or role, which a retry will not fix.
	 *
	 * @param Throwable $e Error.
	 * @return bool
	 */
	private static function isAuthFailure( Throwable $e ): bool {
		return $e instanceof PDOException && ( str_starts_with( self::sqlState( $e ), '28' ) || str_contains( $e->getMessage(), 'authentication failed' ) );
	}

	/**
	 * SQLSTATE of a PDO error.
	 *
	 * @param PDOException $e Error.
	 * @return string
	 */
	private static function sqlState( PDOException $e ): string {
		$info = $e->errorInfo;
		if ( is_array( $info ) && isset( $info[0] ) ) {
			return (string) $info[0];
		}
		return 1 === preg_match( '/SQLSTATE\[([0-9A-Z]{5})\]/', $e->getMessage(), $m ) ? $m[1] : '';
	}

	/**
	 * A short reason that carries no host, user or password.
	 *
	 * @param Throwable|null $e Error.
	 * @return string
	 */
	private static function reason( ?Throwable $e ): string {
		if ( $e instanceof PDOException ) {
			$state = self::sqlState( $e );
			return '' !== $state ? 'SQLSTATE ' . $state : 'connection error';
		}
		return 'connection error';
	}
}

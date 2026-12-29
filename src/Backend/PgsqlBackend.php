<?php
/**
 * PostgreSQL backend adapter.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend;

use Closure;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Backend\Pgsql\PgsqlUnavailableException;
use NFields\Install\Pgsql\PgsqlSchema;
use PDO;
use PDOException;

defined( 'ABSPATH' ) || exit;

/**
 * BackendInterface over PgsqlConnection (contracts/backend.md). Every statement runs in a transaction, because the
 * connection layer keeps no session state (pooler-safe): a statement outside transaction() gets a one-statement
 * transaction of its own.
 */
final class PgsqlBackend implements BackendInterface {

	/**
	 * Dialect.
	 *
	 * @var PgsqlDialect
	 */
	private PgsqlDialect $dialect;

	/**
	 * Open transaction depth (inner transaction() calls join the outer one).
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * PDO of the open transaction.
	 *
	 * @var PDO|null
	 */
	private ?PDO $pdo = null;

	/**
	 * Identity column of each table that has one, from the schema.
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $identity = null;

	/**
	 * First generated ID of the last INSERT.
	 *
	 * @var int
	 */
	private int $insertId = 0;

	/**
	 * Site the open transaction is scoped to (nfields.site_id), null before the first statement.
	 *
	 * @var int|null
	 */
	private ?int $scope = null;

	/**
	 * Keys of the locks this request holds, by name.
	 *
	 * @var array<string,int>
	 */
	private array $lockKeys = array();

	/**
	 * Constructor.
	 *
	 * @param PgsqlConnection $connection Connection layer.
	 * @param Closure|null    $siteId     Returns the current site ID; defaults to get_current_blog_id().
	 */
	public function __construct( private readonly PgsqlConnection $connection, private readonly ?Closure $siteId = null ) {
		$this->dialect = new PgsqlDialect();
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'pgsql';
	}

	/**
	 * Dialect.
	 *
	 * @return DialectInterface
	 */
	public function dialect(): DialectInterface {
		return $this->dialect;
	}

	/**
	 * Site ID that leads every key on PostgreSQL, re-read on each call so switch_blog works (ADR-0011).
	 *
	 * @return int
	 */
	public function siteId(): int {
		return null !== $this->siteId ? (int) ( $this->siteId )() : (int) get_current_blog_id();
	}

	/**
	 * Table name. The schema comes from the connection's search_path, so the logical name is the physical one.
	 *
	 * @param string $logical Logical name, e.g. nfields_int.
	 * @return string
	 * @throws \InvalidArgumentException When the name is invalid.
	 */
	public function table( string $logical ): string {
		if ( ! preg_match( '/^nfields_[a-z_]+$/', $logical ) ) {
			throw new \InvalidArgumentException( 'Invalid NF table name.' );
		}
		return $logical;
	}

	/**
	 * Select.
	 *
	 * @param string                        $sql    SQL with ? placeholders.
	 * @param array<int|string,scalar|null> $params Values.
	 * @return array<int,array<string,scalar|null>>
	 */
	public function select( string $sql, array $params = array() ): array {
		/**
		 * Rows as PDO returns them.
		 *
		 * @var array<int,array<string,scalar|null>> $rows
		 */
		$rows = $this->run(
			function ( PDO $pdo ) use ( $sql, $params ): array {
				$st = $this->bind( $pdo, $sql, $params );
				$st->execute();
				return $st->fetchAll( PDO::FETCH_ASSOC );
			}
		);
		return array_map( array( self::class, 'asMysql' ), $rows );
	}

	/**
	 * Execute. An INSERT into a table with an identity column returns that column, and insertId() reads it.
	 *
	 * @param string                        $sql    SQL with ? placeholders.
	 * @param array<int|string,scalar|null> $params Values.
	 * @return int Affected rows.
	 */
	public function execute( string $sql, array $params = array() ): int {
		$column = $this->identityColumn( $sql );
		if ( null !== $column ) {
			$sql .= ' RETURNING ' . $this->dialect->quoteIdentifier( $column );
		}
		/**
		 * Affected rows and returned identity rows.
		 *
		 * @var array{int,array<int,array<string,mixed>>} $out
		 */
		$out = $this->run(
			function ( PDO $pdo ) use ( $sql, $params, $column ): array {
				$st = $this->bind( $pdo, $sql, $params );
				$st->execute();
				$rows = null !== $column ? $st->fetchAll( PDO::FETCH_ASSOC ) : array();
				return array( $st->rowCount(), $rows );
			}
		);
		if ( null !== $column ) {
			$this->insertId = array() === $out[1] ? 0 : (int) reset( $out[1][0] ); // Like MySQL: the first ID of a multi-row insert.
		}
		return $out[0];
	}

	/**
	 * A row with the value types MySQL returns through $wpdb: every non-NULL value is a string and booleans are
	 * '1' / '0', so callers see the same values on both backends (contracts/backend.md).
	 *
	 * @param array<string,scalar|null> $row Row as PDO returns it.
	 * @return array<string,string|null>
	 */
	private static function asMysql( array $row ): array {
		foreach ( $row as $k => $v ) {
			if ( is_bool( $v ) ) {
				$row[ $k ] = $v ? '1' : '0';
			} elseif ( null !== $v && ! is_string( $v ) ) {
				$row[ $k ] = (string) $v;
			}
		}
		return $row;
	}

	/**
	 * First ID generated by the last INSERT through execute(); 0 when it generated none.
	 *
	 * @return int
	 */
	public function insertId(): int {
		return $this->insertId;
	}

	/**
	 * Transaction with nesting (inner calls join the outer one).
	 *
	 * @param callable $fn Work.
	 * @return mixed
	 * @throws \Throwable Whatever the callable throws, after rollback.
	 */
	public function transaction( callable $fn ): mixed {
		if ( $this->depth > 0 && null !== $this->pdo ) {
			// An inner call is a savepoint: if it fails and the caller catches that, the outer transaction stays usable.
			$name = 'nfields_sp_' . $this->depth;
			++$this->depth;
			$this->pdo->exec( 'SAVEPOINT ' . $name );
			try {
				$result = $fn();
				$this->pdo->exec( 'RELEASE SAVEPOINT ' . $name );
				return $result;
			} catch ( \Throwable $e ) {
				if ( ! $e instanceof PgsqlUnavailableException && ! ( $e instanceof PDOException && PgsqlConnection::isOutage( $e ) ) ) {
					$this->pdo->exec( 'ROLLBACK TO SAVEPOINT ' . $name );
					$this->scope = null; // The rollback may have undone the scope setting.
				}
				throw $e;
			} finally {
				--$this->depth;
			}
		}
		return $this->wrap(
			function () use ( $fn ): mixed {
				return $this->connection->transaction(
					function ( PDO $pdo ) use ( $fn ): mixed {
						$this->pdo   = $pdo;
						$this->scope = null;
						$this->depth = 1;
						try {
							return $fn();
						} finally {
							$this->depth = 0;
							$this->pdo   = null;
						}
					}
				);
			}
		);
	}

	/**
	 * Ping.
	 *
	 * @return bool
	 */
	public function ping(): bool {
		try {
			return $this->connection->ping();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Non-blocking session advisory lock, held until unlock() or the end of the connection. It is a mutex for jobs and
	 * cold-query slots, never for data writes: behind a transaction-mode pooler the statements of one request can land
	 * on different server connections, so a lock can outlive its owner there (pg_advisory_unlock then returns false).
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public function tryLock( string $name ): bool {
		$key  = $this->lockKey( $name );
		$rows = $this->select( 'SELECT pg_try_advisory_lock(?) AS locked', array( $key ) );
		$ok   = $this->isTrue( $rows[0]['locked'] ?? false );
		if ( $ok ) {
			$this->lockKeys[ $name ] = $key; // Unlock with the key taken, even if switch_blog changed the site since.
		}
		return $ok;
	}

	/**
	 * Release.
	 *
	 * @param string $name Name.
	 * @return void
	 */
	public function unlock( string $name ): void {
		$key = $this->lockKeys[ $name ] ?? $this->lockKey( $name );
		unset( $this->lockKeys[ $name ] );
		$this->select( 'SELECT pg_advisory_unlock(?) AS unlocked', array( $key ) );
	}

	/**
	 * Boolean as PDO returns it (true, 't' or '1').
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	private function isTrue( mixed $v ): bool {
		return true === $v || 't' === $v || '1' === (string) $v;
	}

	/**
	 * Values bound into the SQL text, for a query something else runs. Strings become standard SQL literals
	 * (quotes doubled, NUL bytes dropped; standard_conforming_strings is on from PostgreSQL 9.1).
	 *
	 * @param string                        $sql    SQL with positional ? placeholders.
	 * @param array<int|string,scalar|null> $params Values.
	 * @return string
	 */
	public function prepare( string $sql, array $params ): string {
		if ( array() === $params ) {
			return $sql;
		}
		$values = array_values( $params );
		$i      = 0;
		return (string) preg_replace_callback(
			'/\?/',
			static function () use ( &$i, $values ): string {
				$v = $values[ $i++ ] ?? null;
				return match ( true ) {
					null === $v    => 'NULL',
					is_bool( $v )  => $v ? 'TRUE' : 'FALSE',
					is_int( $v )   => (string) $v,
					is_float( $v ) => is_finite( $v ) ? rtrim( rtrim( sprintf( '%.14F', $v ), '0' ), '.' ) : 'NULL',
					default        => "'" . str_replace( array( "\0", "'" ), array( '', "''" ), (string) $v ) . "'",
				};
			},
			$sql
		);
	}

	/**
	 * Advisory lock key: 63 bits of a hash of the site and the name.
	 *
	 * @param string $name Name.
	 * @return int
	 */
	private function lockKey( string $name ): int {
		return (int) hexdec( substr( md5( $this->siteId() . ':' . $name ), 0, 15 ) );
	}

	/**
	 * Run one unit of work on the open transaction's PDO, or in a one-statement transaction.
	 *
	 * @param Closure $work fn( PDO ): mixed.
	 * @return mixed
	 * @throws PDOException An outage inside a transaction passes up for the connection layer to classify; a SQL error becomes a RuntimeException.
	 */
	private function run( Closure $work ): mixed {
		if ( null === $this->pdo ) {
			return $this->wrap(
				function () use ( $work ): mixed {
					return $this->connection->transaction(
						function ( PDO $pdo ) use ( $work ): mixed {
							$this->scopeTo( $pdo, $this->siteId() );
							return $work( $pdo );
						}
					);
				}
			);
		}
		// Inside transaction(): a failed statement must not poison the transaction for a caller that catches it.
		$pdo = $this->pdo;
		$this->scopeTo( $pdo, $this->siteId() ); // Before the savepoint, so a rolled back statement does not undo it.
		$pdo->exec( 'SAVEPOINT nfields_stmt' );
		try {
			$result = $work( $pdo );
			$pdo->exec( 'RELEASE SAVEPOINT nfields_stmt' );
			return $result;
		} catch ( PDOException $e ) {
			if ( PgsqlConnection::isOutage( $e ) ) {
				throw $e; // The connection layer classifies it when the outer transaction unwinds.
			}
			$pdo->exec( 'ROLLBACK TO SAVEPOINT nfields_stmt' );
			throw $this->scrub( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Scope the transaction to a site: the tables show and accept only that site's rows (P002SiteScope). The setting is
	 * transaction-local, so it needs no session state and is safe behind a pooler. Inside transaction() it is only
	 * sent again when the site changes.
	 *
	 * @param PDO $pdo  Connection of the open transaction.
	 * @param int $site Site ID.
	 * @return void
	 */
	private function scopeTo( PDO $pdo, int $site ): void {
		if ( $this->pdo === $pdo && $this->scope === $site ) {
			return;
		}
		$pdo->query( "SELECT set_config('nfields.site_id', '" . $site . "', true)" ); // $site is an int.
		if ( $this->pdo === $pdo ) {
			$this->scope = $site;
		}
	}

	/**
	 * Turn a SQL error into an exception without schema detail; outages pass through unchanged.
	 *
	 * @param Closure $work Work.
	 * @return mixed
	 * @throws \RuntimeException On a database error.
	 */
	private function wrap( Closure $work ): mixed {
		try {
			return $work();
		} catch ( PDOException $e ) {
			throw $this->scrub( $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Generic exception for a SQL error; the SQLSTATE goes to the log, the server text (it can hold values) does not.
	 *
	 * @param PDOException $e Error.
	 * @return \RuntimeException
	 */
	private function scrub( PDOException $e ): \RuntimeException {
		error_log( 'NF database error: SQLSTATE ' . preg_replace( '/[^0-9A-Z]/', '', (string) $e->getCode() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return new \RuntimeException( 'NF database error.' );
	}

	/**
	 * Prepare and bind with ? placeholders (client-side prepares, so a pooler in transaction mode is fine).
	 *
	 * @param PDO                           $pdo    Connection.
	 * @param string                        $sql    SQL.
	 * @param array<int|string,scalar|null> $params Values.
	 * @return \PDOStatement
	 */
	private function bind( PDO $pdo, string $sql, array $params ): \PDOStatement {
		$st = $pdo->prepare( $sql );
		$i  = 1;
		foreach ( array_values( $params ) as $v ) {
			$type = match ( true ) {
				null === $v   => PDO::PARAM_NULL,
				is_int( $v )  => PDO::PARAM_INT,
				is_bool( $v ) => PDO::PARAM_BOOL,
				default       => PDO::PARAM_STR,
			};
			$st->bindValue( $i++, is_float( $v ) ? (string) $v : $v, $type );
		}
		return $st;
	}

	/**
	 * The identity column to return for an INSERT without RETURNING.
	 *
	 * @param string $sql SQL.
	 * @return string|null
	 */
	private function identityColumn( string $sql ): ?string {
		if ( 1 !== preg_match( '/^\s*INSERT\s+INTO\s+"?([a-z_]+)"?/i', $sql, $m ) || false !== stripos( $sql, ' RETURNING ' ) ) {
			return null;
		}
		if ( null === self::$identity ) {
			self::$identity = array();
			foreach ( PgsqlSchema::statements() as $statement ) {
				if ( 1 === preg_match( '/^CREATE TABLE (\w+) /', $statement, $t ) && 1 === preg_match( '/^\s*(\w+) \w+ GENERATED ALWAYS AS IDENTITY/m', $statement, $c ) ) {
					self::$identity[ $t[1] ] = $c[1];
				}
			}
		}
		return self::$identity[ strtolower( $m[1] ) ] ?? null;
	}
}

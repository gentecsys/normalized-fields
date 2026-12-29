<?php
/**
 * Runs the versioned PostgreSQL migrations.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install\Pgsql;

use PDO;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Applies PgsqlMigrationInterface steps in version order on a PDO connection and records the schema version in
 * nfields_meta (site_id 0, key `schema_version`). Each step and its version bump are one transaction, so a failed step
 * leaves the database at the previous version. A transaction-level advisory lock keeps two runs apart.
 *
 * Like the MySQL upgrade it is called only from activation, the update button and `wp nfields upgrade`, never from a
 * request. It uses `SET LOCAL search_path` and no server-side prepared statements, so it works through a
 * transaction-mode pooler.
 */
final class PgsqlMigrator {

	/**
	 * Key of the schema version in nfields_meta.
	 */
	public const VERSION_KEY = 'schema_version';

	/**
	 * Advisory lock key (two 32-bit halves of "NFPG").
	 */
	private const LOCK_KEY = 1313097799;

	/**
	 * Migrations in version order.
	 *
	 * @var PgsqlMigrationInterface[]
	 */
	private array $migrations;

	/**
	 * Constructor.
	 *
	 * @param PDO                            $pdo        A PostgreSQL connection with ERRMODE_EXCEPTION.
	 * @param string                         $schema     Schema holding the NF tables.
	 * @param PgsqlMigrationInterface[]|null $migrations Migrations; null for NF's own (defaults()).
	 * @throws RuntimeException If the schema name is not a plain identifier or the versions are not consecutive from 1.
	 */
	public function __construct( private readonly PDO $pdo, private readonly string $schema = 'public', ?array $migrations = null ) {
		if ( 1 !== preg_match( '/^[a-z_][a-z0-9_]{0,62}$/', $schema ) ) {
			throw new RuntimeException( 'Invalid PostgreSQL schema name.' );
		}
		$migrations ??= self::defaults();
		usort( $migrations, static fn( PgsqlMigrationInterface $a, PgsqlMigrationInterface $b ): int => $a->version() <=> $b->version() );
		foreach ( $migrations as $i => $migration ) {
			if ( $migration->version() !== $i + 1 ) {
				throw new RuntimeException( 'PostgreSQL migration versions must be consecutive from 1.' );
			}
		}
		$this->migrations = $migrations;
	}

	/**
	 * NF's migrations.
	 *
	 * @return PgsqlMigrationInterface[]
	 */
	public static function defaults(): array {
		return array( new P001InitialSchema(), new P002SiteScope(), new P003TrimmedSlotNames(), new P004JsonAsText(), new P005Definitions() );
	}

	/**
	 * Highest version the code knows.
	 *
	 * @return int
	 */
	public function target(): int {
		return count( $this->migrations );
	}

	/**
	 * Installed schema version; 0 when nfields_meta does not exist yet.
	 *
	 * @return int
	 */
	public function installed(): int {
		if ( ! $this->exists( 'nfields_meta' ) ) {
			return 0;
		}
		$stmt = $this->statement( 'SELECT meta_value FROM "' . $this->schema . '".nfields_meta WHERE site_id = 0 AND meta_key = :k' );
		$stmt->execute( array( 'k' => self::VERSION_KEY ) );
		$value = $stmt->fetchColumn();
		return false === $value ? 0 : (int) $value;
	}

	/**
	 * Whether the connected role ignores row level security (superuser or BYPASSRLS). Then the per-site scoping of
	 * P002SiteScope does not filter anything, which a multisite install must not run with.
	 *
	 * @return bool
	 */
	public function bypassesRls(): bool {
		$stmt = $this->statement( 'SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user' );
		$stmt->execute();
		return (bool) $stmt->fetchColumn();
	}

	/**
	 * Refuse a role that ignores row level security on a multisite network: there the sites would see and change each
	 * other's NF rows. A single site has only its own rows, so it may use any role.
	 *
	 * @param bool $multisite Whether the install is a multisite network.
	 * @return void
	 * @throws \RuntimeException When the role bypasses row level security on a network.
	 */
	public function assertScoped( bool $multisite ): void {
		if ( $multisite && $this->bypassesRls() ) {
			throw new \RuntimeException( 'The PostgreSQL role ignores row level security (superuser or BYPASSRLS), so the sites of this network would see each other\'s NF data. Connect NF with a plain role.' );
		}
	}

	/**
	 * Whether the database is at the target version.
	 *
	 * @return bool
	 */
	public function isCurrent(): bool {
		return $this->installed() >= $this->target();
	}

	/**
	 * Prepare a statement on the client side: a server-side prepared statement is bound to one backend, which a
	 * transaction-mode pooler does not guarantee outside a transaction.
	 *
	 * @param string $sql Statement with named placeholders.
	 * @return \PDOStatement
	 */
	private function statement( string $sql ): \PDOStatement {
		return $this->pdo->prepare( $sql, array( PDO::ATTR_EMULATE_PREPARES => true ) );
	}

	/**
	 * Run every pending migration.
	 *
	 * @return int Number of migrations applied.
	 * @throws RuntimeException When another run holds the lock, or a step fails (the failed step is rolled back).
	 */
	public function run(): int {
		$applied = 0;
		$this->pdo->exec( 'CREATE SCHEMA IF NOT EXISTS "' . $this->schema . '"' );
		$this->movePrefix();
		foreach ( $this->migrations as $migration ) {
			if ( $this->apply( $migration ) ) {
				++$applied;
			}
		}
		return $applied;
	}

	/**
	 * Give a release candidate's tables their current names, in one transaction.
	 *
	 * @return void
	 * @throws RuntimeException When another run holds the lock or a statement fails.
	 */
	private function movePrefix(): void {
		if ( ! $this->exists( 'nf_meta' ) || $this->exists( 'nfields_meta' ) ) {
			return;
		}
		$this->pdo->beginTransaction();
		try {
			$lock = $this->statement( 'SELECT pg_try_advisory_xact_lock(:k)' );
			$lock->execute( array( 'k' => self::LOCK_KEY ) );
			if ( ! $lock->fetchColumn() ) {
				throw new RuntimeException( 'Another PostgreSQL upgrade is running.' );
			}
			$this->pdo->exec( 'SET LOCAL search_path TO "' . $this->schema . '"' );
			foreach ( PgsqlPrefixMove::statements() as $statement ) {
				$this->pdo->exec( $statement );
			}
			$this->pdo->commit();
		} catch ( \Throwable $e ) {
			if ( $this->pdo->inTransaction() ) {
				$this->pdo->rollBack();
			}
			throw new RuntimeException( 'Could not rename the PostgreSQL tables: ' . $e->getMessage(), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Whether a table exists in the NF schema.
	 *
	 * @param string $table Table.
	 * @return bool
	 */
	private function exists( string $table ): bool {
		$stmt = $this->statement( 'SELECT to_regclass(:name) IS NOT NULL' );
		$stmt->execute( array( 'name' => '"' . $this->schema . '".' . $table ) );
		return (bool) $stmt->fetchColumn();
	}

	/**
	 * Run one migration and record its version in one transaction.
	 *
	 * @param PgsqlMigrationInterface $migration Migration.
	 * @return bool False when the database was already at or past this version.
	 * @throws RuntimeException When another run holds the lock or a statement fails.
	 */
	private function apply( PgsqlMigrationInterface $migration ): bool {
		$this->pdo->beginTransaction();
		try {
			// A transaction-level advisory lock is released with the transaction, on the same backend,
			// so it is safe behind a transaction-mode pooler.
			$lock = $this->statement( 'SELECT pg_try_advisory_xact_lock(:k)' );
			$lock->execute( array( 'k' => self::LOCK_KEY ) );
			if ( ! $lock->fetchColumn() ) {
				throw new RuntimeException( 'Another PostgreSQL upgrade is running.' );
			}
			if ( $this->installed() >= $migration->version() ) {
				$this->pdo->commit();
				return false;
			}
			$this->pdo->exec( 'SET LOCAL search_path TO "' . $this->schema . '"' );
			foreach ( $migration->statements() as $statement ) {
				$this->pdo->exec( $statement );
			}
			$stmt = $this->statement(
				'INSERT INTO nfields_meta (site_id, meta_key, meta_value) VALUES (0, :k, :v)
				ON CONFLICT (site_id, meta_key) DO UPDATE SET meta_value = EXCLUDED.meta_value'
			);
			$stmt->execute(
				array(
					'k' => self::VERSION_KEY,
					'v' => (string) $migration->version(),
				)
			);
			$this->pdo->commit();
			return true;
		} catch ( \Throwable $e ) {
			if ( $this->pdo->inTransaction() ) {
				$this->pdo->rollBack();
			}
			$this->fail( $migration, $e );
		}
	}

	/**
	 * Rethrow a lock error as is and wrap any other failure with the migration version.
	 *
	 * @param PgsqlMigrationInterface $migration Migration.
	 * @param \Throwable              $e         Error.
	 * @return never
	 * @throws RuntimeException Always.
	 */
	private function fail( PgsqlMigrationInterface $migration, \Throwable $e ): never {
		$locked  = $e instanceof RuntimeException && str_contains( $e->getMessage(), 'running' );
		$message = $locked ? $e->getMessage() : sprintf( 'PostgreSQL migration %d failed: %s', $migration->version(), $e->getMessage() );
		throw new RuntimeException( $message, 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}
}

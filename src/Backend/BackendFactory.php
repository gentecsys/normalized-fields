<?php
/**
 * Chooses the backend behind nfields_db().
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend;

use NFields\Backend\Pgsql\CacheBreakerStore;
use NFields\Backend\Pgsql\CircuitBreaker;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Install\Pgsql\PgsqlMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * MySQL through $wpdb unless the NFIELDS_PGSQL_* constants configure PostgreSQL (contracts/backend.md). The choice is made
 * from wp-config.php constants only, never from stored options. An unusable PostgreSQL setting throws
 * InvalidArgumentException instead of silently falling back to MySQL, which would write to the wrong database.
 */
final class BackendFactory {

	/**
	 * Connection layer, shared by the backend and the migrator.
	 *
	 * @var PgsqlConnection|null
	 */
	private static ?PgsqlConnection $connection = null;

	/**
	 * Settings, read once.
	 *
	 * @var PgsqlConfig|null
	 */
	private static ?PgsqlConfig $config = null;

	/**
	 * Whether the settings were read.
	 *
	 * @var bool
	 */
	private static bool $configRead = false;

	/**
	 * Whether PostgreSQL is configured.
	 *
	 * @return bool
	 * @throws \InvalidArgumentException On an unsafe or unusable PostgreSQL setting.
	 */
	public static function isPgsql(): bool {
		return null !== self::config();
	}

	/**
	 * The backend for this request.
	 *
	 * @return BackendInterface
	 * @throws \InvalidArgumentException On an unsafe or unusable PostgreSQL setting.
	 */
	public static function create(): BackendInterface {
		$connection = self::connection();
		return null === $connection ? new MysqlBackend() : new PgsqlBackend( $connection );
	}

	/**
	 * A migrator for the configured PostgreSQL database, or null on MySQL. Used by the upgrade only.
	 *
	 * @return PgsqlMigrator|null
	 * @throws \InvalidArgumentException On an unsafe or unusable PostgreSQL setting.
	 */
	public static function migrator(): ?PgsqlMigrator {
		$config     = self::config();
		$connection = self::connection();
		if ( null === $config || null === $connection ) {
			return null;
		}
		return new PgsqlMigrator( $connection->migrationPdo(), $config->schema );
	}

	/**
	 * The shared PostgreSQL connection, or null on MySQL (status screen).
	 *
	 * @return PgsqlConnection|null
	 * @throws \InvalidArgumentException On an unsafe or unusable PostgreSQL setting.
	 */
	public static function connectionOrNull(): ?PgsqlConnection {
		return self::connection();
	}

	/**
	 * Identifies the configured PostgreSQL schema and how far NF migrates it; changes when either does. Empty on MySQL.
	 *
	 * @return string
	 */
	public static function pgsqlFingerprint(): string {
		$config = self::config();
		if ( null === $config ) {
			return '';
		}
		return md5( $config->host . '|' . $config->port . '|' . $config->dbname . '|' . $config->schema . '|' . count( PgsqlMigrator::defaults() ) );
	}

	/**
	 * Identifies the configured PostgreSQL database and schema only (host, port, database, schema), without the
	 * migration count, so it changes when the site points at another database but not when NF adds a migration.
	 * Empty on MySQL. Never connects.
	 *
	 * @return string
	 */
	public static function pgsqlLocation(): string {
		$config = self::config();
		if ( null === $config ) {
			return '';
		}
		return md5( $config->host . '|' . $config->port . '|' . $config->dbname . '|' . $config->schema );
	}

	/**
	 * Forget the cached settings and connection (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$connection = null;
		self::$config     = null;
		self::$configRead = false;
	}

	/**
	 * Settings from the constants.
	 *
	 * @return PgsqlConfig|null
	 */
	private static function config(): ?PgsqlConfig {
		if ( ! self::$configRead ) {
			self::$config     = PgsqlConfig::fromConstants();
			self::$configRead = true;
		}
		return self::$config;
	}

	/**
	 * The shared connection layer, or null when PostgreSQL is not configured.
	 *
	 * @return PgsqlConnection|null
	 */
	private static function connection(): ?PgsqlConnection {
		$config = self::config();
		if ( null === $config ) {
			return null;
		}
		return self::$connection ??= new PgsqlConnection( $config, new CircuitBreaker( new CacheBreakerStore() ) );
	}
}

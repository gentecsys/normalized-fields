<?php
/**
 * A versioned PostgreSQL schema migration.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * One step of the PostgreSQL schema. Migrations are additive (schema N-1 must keep working with code N) and run in
 * one transaction each (PostgreSQL DDL is transactional).
 */
interface PgsqlMigrationInterface {

	/**
	 * Schema version this migration brings the database to. Versions are consecutive from 1.
	 *
	 * @return int
	 */
	public function version(): int;

	/**
	 * SQL statements to run, in order. Table names are unqualified; the migrator sets the search path.
	 *
	 * @return string[]
	 */
	public function statements(): array;
}

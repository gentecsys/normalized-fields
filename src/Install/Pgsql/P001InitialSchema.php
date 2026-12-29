<?php
/**
 * PostgreSQL migration 1: the full schema.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * Creates every NF table (see PgsqlSchema).
 */
final class P001InitialSchema implements PgsqlMigrationInterface {

	/**
	 * Version this migration brings the database to.
	 *
	 * @return int
	 */
	public function version(): int {
		return 1;
	}

	/**
	 * Statements to run.
	 *
	 * @return string[]
	 */
	public function statements(): array {
		return PgsqlSchema::statements();
	}
}

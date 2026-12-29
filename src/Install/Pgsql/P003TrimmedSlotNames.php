<?php
/**
 * PostgreSQL migration 3: slot and dimension names without blank padding.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * `char(3)` pads "i1" to "i1 " on PostgreSQL, where MySQL returns it trimmed, so a slot name read back would
 * not match the column of the same name. `varchar(3)` returns what was stored; the cast drops existing padding.
 */
final class P003TrimmedSlotNames implements PgsqlMigrationInterface {

	/**
	 * Version this migration brings the database to.
	 *
	 * @return int
	 */
	public function version(): int {
		return 3;
	}

	/**
	 * Statements to run.
	 *
	 * @return string[]
	 */
	public function statements(): array {
		return array(
			'ALTER TABLE nfields_pivot_slots ALTER COLUMN slot TYPE varchar(3)',
			'ALTER TABLE nfields_count ALTER COLUMN dim TYPE varchar(3)',
		);
	}
}

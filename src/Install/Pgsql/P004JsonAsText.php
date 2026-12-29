<?php
/**
 * PostgreSQL migration 4: JSON values keep the text they were saved with.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * `jsonb` sorts object keys and drops their order, so an array saved as `array( 'b' => 1, 'a' => 2 )`, or a map with
 * integer keys out of order, came back reordered; MySQL keeps the text (LONGTEXT). NF never queries inside these
 * values, so `json` (validated, stored as written) gives the same result on both backends. Rows already stored keep
 * their current (sorted) text.
 */
final class P004JsonAsText implements PgsqlMigrationInterface {

	/**
	 * Version this migration brings the database to.
	 *
	 * @return int
	 */
	public function version(): int {
		return 4;
	}

	/**
	 * Statements to run.
	 *
	 * @return string[]
	 */
	public function statements(): array {
		return array( 'ALTER TABLE nfields_json ALTER COLUMN value TYPE json USING value::json' );
	}
}

<?php
/**
 * PostgreSQL migration 2: scope every table to the current site.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * Makes `site_id` invisible to store code (contracts/backend.md, Multisite). The backend sets the transaction setting
 * `nfields.site_id` before each statement; `nfields_site_id()` reads it. Every table then
 * - fills `site_id` from it when an INSERT leaves it out,
 * - hides rows of other sites from SELECT, UPDATE and DELETE and refuses to write them (row level security, forced so
 *   the table owner is bound too).
 * With the setting missing `nfields_site_id()` is NULL, so a statement sees no rows and cannot insert: a missed scope fails
 * closed. `nfields_meta` also shows the network row set (`site_id` 0), which the migrator uses. Network-wide user tables
 * (`nfields_user_*`) are pinned to `site_id` 0.
 *
 * Superusers and roles with BYPASSRLS ignore row level security; PgsqlMigrator::bypassesRls() reports that.
 */
final class P002SiteScope implements PgsqlMigrationInterface {

	/**
	 * Version this migration brings the database to.
	 *
	 * @return int
	 */
	public function version(): int {
		return 2;
	}

	/**
	 * Statements to run.
	 *
	 * @return string[]
	 */
	public function statements(): array {
		$sql = array(
			"CREATE FUNCTION nfields_site_id() RETURNS integer LANGUAGE sql STABLE AS \$\$ SELECT NULLIF(current_setting('nfields.site_id', true), '')::integer \$\$",
		);
		foreach ( PgsqlSchema::tables() as $table ) {
			$network = str_starts_with( $table, 'nfields_user_' );
			$site    = $network ? '0' : 'nfields_site_id()';
			$allowed = 'nfields_meta' === $table ? 'site_id IN (0, nfields_site_id())' : "site_id = {$site}";
			$sql[]   = "ALTER TABLE {$table} ALTER COLUMN site_id SET DEFAULT {$site}";
			$sql[]   = "ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY";
			$sql[]   = "ALTER TABLE {$table} FORCE ROW LEVEL SECURITY";
			$sql[]   = "CREATE POLICY nfields_site ON {$table} USING ({$allowed}) WITH CHECK ({$allowed})";
		}
		return $sql;
	}
}

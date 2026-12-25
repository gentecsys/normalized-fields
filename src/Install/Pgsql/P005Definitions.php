<?php
/**
 * PostgreSQL migration 5: the definitions table.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Install\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * Adds `nf_definitions` with the same site scoping as migration 2 (default `site_id`, forced row level security).
 * `settings` is `json`, which keeps the text as saved (see migration 4).
 */
final class P005Definitions implements PgsqlMigrationInterface {

	/**
	 * Version this migration brings the database to.
	 *
	 * @return int
	 */
	public function version(): int {
		return 5;
	}

	/**
	 * Statements to run.
	 *
	 * @return string[]
	 */
	public function statements(): array {
		$c = PgsqlSchema::COLLATION;
		return array(
			"CREATE TABLE nf_definitions (
  site_id integer NOT NULL,
  kind varchar(20) NOT NULL CHECK (kind IN ('collection','post_type','taxonomy','options_page','meta')),
  def_key varchar(191) NOT NULL COLLATE {$c},
  active smallint NOT NULL DEFAULT 1 CHECK (active IN (0,1)),
  settings json NOT NULL,
  updated timestamp(0) NOT NULL,
  updated_by bigint NOT NULL DEFAULT 0 CHECK (updated_by >= 0),
  PRIMARY KEY (site_id, kind, def_key)
)",
			'ALTER TABLE nf_definitions ALTER COLUMN site_id SET DEFAULT nf_site_id()',
			'ALTER TABLE nf_definitions ENABLE ROW LEVEL SECURITY',
			'ALTER TABLE nf_definitions FORCE ROW LEVEL SECURITY',
			'CREATE POLICY nf_site ON nf_definitions USING (site_id = nf_site_id()) WITH CHECK (site_id = nf_site_id())',
		);
	}
}

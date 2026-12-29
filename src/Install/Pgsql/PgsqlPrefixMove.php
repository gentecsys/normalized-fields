<?php
/**
 * Renames a release candidate's PostgreSQL tables to the names used since 1.0.0.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * The PostgreSQL side of NFields\Install\PrefixMove: tables with their indexes, constraints, sequences and policies,
 * the collation, and the function that scopes rows to a site. PgsqlMigrator runs it in one transaction before its
 * migrations when `nf_meta` exists and `nfields_meta` does not.
 */
final class PgsqlPrefixMove {

	/**
	 * Statements to run with the NF schema first in the search_path.
	 *
	 * @return string[]
	 */
	public static function statements(): array {
		$tables = array_map( static fn( string $table ): string => "'nf_" . substr( $table, strlen( 'nfields_' ) ) . "'", array_merge( PgsqlSchema::tables(), array( 'nfields_definitions' ) ) );
		$list   = implode( ', ', array_unique( $tables ) );
		$rename = "'nfields_' || substr(%s, 4)";
		$name   = sprintf( $rename, 'r.name' );
		return array(
			"DO \$move\$
DECLARE r record;
BEGIN
  FOR r IN SELECT p.polname AS name, c.relname AS tab FROM pg_policy p JOIN pg_class c ON c.oid = p.polrelid
    WHERE c.relnamespace = current_schema()::regnamespace AND c.relname IN ({$list}) AND p.polname LIKE 'nf\\_%' LOOP
    EXECUTE format('ALTER POLICY %I ON %I RENAME TO %I', r.name, r.tab, {$name});
  END LOOP;
  FOR r IN SELECT i.relname AS name FROM pg_index x JOIN pg_class i ON i.oid = x.indexrelid JOIN pg_class c ON c.oid = x.indrelid
    WHERE c.relnamespace = current_schema()::regnamespace AND c.relname IN ({$list}) AND i.relname LIKE 'nf\\_%' LOOP
    EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, {$name});
  END LOOP;
  FOR r IN SELECT k.conname AS name, c.relname AS tab FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid
    WHERE c.relnamespace = current_schema()::regnamespace AND c.relname IN ({$list}) AND k.contype = 'c' AND k.conname LIKE 'nf\\_%' LOOP
    EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, {$name});
  END LOOP;
  FOR r IN SELECT s.relname AS name FROM pg_depend d JOIN pg_class s ON s.oid = d.objid AND s.relkind = 'S' JOIN pg_class c ON c.oid = d.refobjid
    WHERE d.classid = 'pg_class'::regclass AND d.refclassid = 'pg_class'::regclass AND d.deptype IN ('a', 'i')
    AND c.relnamespace = current_schema()::regnamespace AND c.relname IN ({$list}) AND s.relname LIKE 'nf\\_%' LOOP
    EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, {$name});
  END LOOP;
  FOR r IN SELECT c.relname AS name FROM pg_class c
    WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind = 'r' AND c.relname IN ({$list}) LOOP
    EXECUTE format('ALTER TABLE %I RENAME TO %I', r.name, {$name});
  END LOOP;
  IF EXISTS (SELECT 1 FROM pg_collation WHERE collname = 'nf_ci' AND collnamespace = current_schema()::regnamespace) THEN
    ALTER COLLATION nf_ci RENAME TO nfields_ci;
  END IF;
  IF to_regprocedure('nf_site_id()') IS NOT NULL THEN
    ALTER FUNCTION nf_site_id() RENAME TO nfields_site_id;
    CREATE OR REPLACE FUNCTION nfields_site_id() RETURNS integer LANGUAGE sql STABLE AS \$f\$ SELECT NULLIF(current_setting('nfields.site_id', true), '')::integer \$f\$;
  END IF;
END
\$move\$",
		);
	}
}

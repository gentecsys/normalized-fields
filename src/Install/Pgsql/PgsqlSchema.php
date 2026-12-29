<?php
/**
 * PostgreSQL DDL for NF's tables.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the PostgreSQL form of contracts/schema.sql. Same tables, columns, keys and meaning as MySQL, with
 * `site_id` as the first column of every key (user values use site_id 0).
 *
 * Type mapping: unsigned integers become signed ones with a CHECK (widened where unsigned would overflow), ENUM
 * becomes text with a CHECK, DATETIME becomes `timestamp`, `str` values are text capped at 191 characters (the
 * contract keeps the MySQL limit), nfields_json.value is jsonb (json from migration 4), AUTO_INCREMENT becomes an identity column. Text that must
 * compare like MySQL (case- and accent-insensitive) uses the ICU collation `nfields_ci`.
 */
final class PgsqlSchema {

	/**
	 * Name of the case- and accent-insensitive collation.
	 */
	public const COLLATION = 'nfields_ci';

	/**
	 * Every statement of the first schema version: the collation, then the tables with their indexes.
	 *
	 * @return string[]
	 */
	public static function statements(): array {
		$c   = self::COLLATION;
		$sql = array( "CREATE COLLATION IF NOT EXISTS {$c} (provider = icu, locale = 'und-u-ks-level1', deterministic = false)" );

		$sql[] = 'CREATE TABLE nfields_meta (
  site_id integer NOT NULL,
  meta_key varchar(64) NOT NULL,
  meta_value text NOT NULL,
  PRIMARY KEY (site_id, meta_key)
)';
		$sql[] = "CREATE TABLE nfields_fields (
  site_id integer NOT NULL,
  field_id integer GENERATED ALWAYS AS IDENTITY,
  field_key varchar(64) NOT NULL,
  field_name varchar(191) NOT NULL COLLATE {$c},
  parent_id integer NOT NULL DEFAULT 0 CHECK (parent_id >= 0),
  data_table text NOT NULL CHECK (data_table IN ('int','dec','date','str','text','json','rows','none')),
  multi smallint NOT NULL DEFAULT 0,
  row_count bigint NOT NULL DEFAULT 0 CHECK (row_count >= 0),
  distinct_count bigint NOT NULL DEFAULT 0 CHECK (distinct_count >= 0),
  PRIMARY KEY (site_id, field_id),
  CONSTRAINT nfields_fields_field_key UNIQUE (site_id, field_key)
)";
		$sql[] = 'CREATE INDEX nfields_fields_by_name ON nfields_fields (site_id, field_name, parent_id)';

		$sql[] = 'CREATE TABLE nfields_rows (
  site_id integer NOT NULL,
  row_id bigint GENERATED ALWAYS AS IDENTITY,
  object_type smallint NOT NULL,
  object_id bigint NOT NULL CHECK (object_id >= 0),
  field_id integer NOT NULL,
  parent_row_id bigint NOT NULL DEFAULT 0 CHECK (parent_row_id >= 0),
  row_order integer NOT NULL CHECK (row_order >= 0),
  PRIMARY KEY (site_id, row_id)
)';
		$sql[] = 'CREATE INDEX nfields_rows_owner ON nfields_rows (site_id, object_type, object_id, field_id, parent_row_id, row_order)';

		$typed = array(
			'int'  => array( 'bigint NOT NULL', true ),
			'dec'  => array( 'numeric(24,10) NOT NULL', true ),
			'date' => array( 'timestamp(0) NOT NULL', true ),
			'str'  => array( "text NOT NULL COLLATE {$c} CHECK (char_length(value) <= 191)", true ),
			'text' => array( 'text NOT NULL', false ),
			'json' => array( 'jsonb NOT NULL', false ),
		);
		foreach ( $typed as $name => list( $col, $indexed ) ) {
			$sql[] = "CREATE TABLE nfields_{$name} (
  site_id integer NOT NULL,
  object_type smallint NOT NULL,
  object_id bigint NOT NULL CHECK (object_id >= 0),
  field_id integer NOT NULL,
  row_id bigint NOT NULL DEFAULT 0 CHECK (row_id >= 0),
  position integer NOT NULL DEFAULT 0 CHECK (position >= 0),
  value {$col},
  PRIMARY KEY (site_id, object_type, object_id, field_id, row_id, position)
)";
			$sql[] = $indexed
				? "CREATE INDEX nfields_{$name}_by_value ON nfields_{$name} (site_id, field_id, value, object_type, object_id)"
				: "CREATE INDEX nfields_{$name}_by_field ON nfields_{$name} (site_id, field_id, object_type, object_id)";
		}

		$sql[] = 'CREATE TABLE nfields_pivot_sets (
  site_id integer NOT NULL,
  pivot_id integer GENERATED ALWAYS AS IDENTITY,
  object_type smallint NOT NULL,
  subtype varchar(64) NOT NULL,
  write_version bigint NOT NULL DEFAULT 0 CHECK (write_version >= 0),
  PRIMARY KEY (site_id, pivot_id),
  CONSTRAINT nfields_pivot_sets_set_key UNIQUE (site_id, object_type, subtype)
)';
		$sql[] = "CREATE TABLE nfields_pivot_slots (
  site_id integer NOT NULL,
  pivot_id integer NOT NULL,
  repeater_id integer NOT NULL DEFAULT 0,
  slot char(3) NOT NULL,
  field_id integer NOT NULL,
  rollup text NOT NULL DEFAULT 'none' CHECK (rollup IN ('none','min','max','count')),
  PRIMARY KEY (site_id, pivot_id, repeater_id, slot)
)";

		$sql = array_merge( $sql, self::pivotTable(), self::rowPivotTable() );

		$sql[] = 'CREATE TABLE nfields_count (
  site_id integer NOT NULL,
  pivot_id integer NOT NULL,
  status smallint NOT NULL,
  dim char(3) NOT NULL,
  val bigint NOT NULL,
  day date NOT NULL,
  n integer NOT NULL CHECK (n >= 0),
  PRIMARY KEY (site_id, pivot_id, status, dim, val, day)
)';
		$sql[] = 'CREATE INDEX nfields_count_by_day ON nfields_count (site_id, pivot_id, status, dim, day, val, n)';
		$sql[] = 'CREATE TABLE nfields_count_cache (
  site_id integer NOT NULL,
  cache_key char(40) NOT NULL,
  pivot_id integer NOT NULL,
  version bigint NOT NULL CHECK (version >= 0),
  n bigint NOT NULL CHECK (n >= 0),
  expires timestamp(0) NOT NULL,
  PRIMARY KEY (site_id, cache_key)
)';
		$sql[] = 'CREATE INDEX nfields_count_cache_by_pivot ON nfields_count_cache (site_id, pivot_id, version)';
		$sql[] = 'CREATE INDEX nfields_count_cache_by_expires ON nfields_count_cache (site_id, expires)';

		$sql[] = "CREATE TABLE nfields_dict (
  site_id integer NOT NULL,
  dict_id integer GENERATED ALWAYS AS IDENTITY,
  field_id integer NOT NULL,
  value varchar(191) NOT NULL COLLATE {$c},
  bit smallint NULL CHECK (bit BETWEEN 0 AND 63),
  PRIMARY KEY (site_id, dict_id),
  CONSTRAINT nfields_dict_field_value UNIQUE (site_id, field_id, value),
  CONSTRAINT nfields_dict_field_bit UNIQUE (site_id, field_id, bit)
)";
		$sql[] = 'CREATE TABLE nfields_archive (
  site_id integer NOT NULL,
  object_type smallint NOT NULL,
  object_id bigint NOT NULL CHECK (object_id >= 0),
  parent_id bigint NOT NULL CHECK (parent_id >= 0),
  snapshot text NOT NULL,
  PRIMARY KEY (site_id, object_type, object_id)
)';
		$sql[] = 'CREATE INDEX nfields_archive_parent ON nfields_archive (site_id, object_type, parent_id)';
		$sql[] = "CREATE TABLE nfields_options_history (
  site_id integer NOT NULL,
  history_id bigint GENERATED ALWAYS AS IDENTITY,
  page varchar(191) NOT NULL COLLATE {$c},
  user_id bigint NOT NULL DEFAULT 0 CHECK (user_id >= 0),
  created timestamp(0) NOT NULL,
  changes text NOT NULL,
  PRIMARY KEY (site_id, history_id)
)";
		$sql[] = 'CREATE INDEX nfields_options_history_by_page ON nfields_options_history (site_id, page, history_id)';

		// Term mirror (PostgreSQL only): filterable taxonomies resolve here, with no join to core tables.
		$sql[] = 'CREATE TABLE nfields_terms (
  site_id integer NOT NULL,
  object_id bigint NOT NULL CHECK (object_id >= 0),
  taxonomy varchar(32) NOT NULL,
  term_taxonomy_id bigint NOT NULL CHECK (term_taxonomy_id >= 0),
  PRIMARY KEY (site_id, taxonomy, term_taxonomy_id, object_id)
)';
		$sql[] = 'CREATE INDEX nfields_terms_by_object ON nfields_terms (site_id, object_id, taxonomy)';
		return $sql;
	}

	/**
	 * Logical table names the first schema version creates.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		$out = array();
		foreach ( self::statements() as $statement ) {
			if ( 1 === preg_match( '/^CREATE TABLE (\w+) /', $statement, $m ) ) {
				$out[] = $m[1];
			}
		}
		return $out;
	}

	/**
	 * DDL for nfields_pivot: core columns, 26 filter slots (8 i, 4 n, 6 t, 8 s) and 4 bitmask slots, 31 indexes in all.
	 *
	 * @return string[]
	 */
	private static function pivotTable(): array {
		$cols = '';
		$idx  = array();
		$defs = array(
			'i' => array( 8, 'bigint NULL' ),
			'n' => array( 4, 'numeric(24,10) NULL' ),
			't' => array( 6, 'timestamp(0) NULL' ),
			's' => array( 8, 'bigint NULL CHECK (%s >= 0)' ),
			'm' => array( 4, 'bigint NOT NULL DEFAULT 0' ),
		);
		foreach ( $defs as $letter => list( $count, $type ) ) {
			for ( $n = 1; $n <= $count; $n++ ) {
				$cols .= "  {$letter}{$n} " . str_replace( '%s', $letter . $n, $type ) . ",\n";
				if ( 'm' !== $letter ) {
					$idx[] = "CREATE INDEX nfields_pivot_{$letter}{$n} ON nfields_pivot (site_id, pivot_id, {$letter}{$n}, object_id)";
				}
			}
		}
		$c = self::COLLATION;
		return array_merge(
			array(
				"CREATE TABLE nfields_pivot (
  site_id integer NOT NULL,
  pivot_id integer NOT NULL,
  object_id bigint NOT NULL CHECK (object_id >= 0),
  status smallint NOT NULL,
  author_id bigint NOT NULL DEFAULT 0 CHECK (author_id >= 0),
  parent_id bigint NOT NULL DEFAULT 0 CHECK (parent_id >= 0),
  published timestamp(0) NULL,
  modified timestamp(0) NULL,
  menu_order integer NOT NULL DEFAULT 0,
  title varchar(191) NULL COLLATE {$c},
{$cols}  PRIMARY KEY (site_id, pivot_id, object_id)
)",
				'CREATE INDEX nfields_pivot_by_published ON nfields_pivot (site_id, pivot_id, status, published, object_id)',
				'CREATE INDEX nfields_pivot_by_modified ON nfields_pivot (site_id, pivot_id, status, modified, object_id)',
				'CREATE INDEX nfields_pivot_by_title ON nfields_pivot (site_id, pivot_id, status, title, object_id)',
				'CREATE INDEX nfields_pivot_by_author ON nfields_pivot (site_id, pivot_id, author_id, object_id)',
			),
			$idx
		);
	}

	/**
	 * DDL for nfields_row_pivot: one row per Series row, 4 + 2 + 4 + 4 filter slots and one bitmask slot.
	 *
	 * @return string[]
	 */
	private static function rowPivotTable(): array {
		$cols = '';
		$idx  = array();
		foreach ( array(
			'i' => array( 4, 'bigint NULL' ),
			'n' => array( 2, 'numeric(24,10) NULL' ),
			't' => array( 4, 'timestamp(0) NULL' ),
			's' => array( 4, 'bigint NULL CHECK (%s >= 0)' ),
		) as $letter => list( $count, $type ) ) {
			for ( $i = 1; $i <= $count; $i++ ) {
				$cols .= "  {$letter}{$i} " . str_replace( '%s', $letter . $i, $type ) . ",\n";
				$idx[] = "CREATE INDEX nfields_row_pivot_{$letter}{$i} ON nfields_row_pivot (site_id, field_id, {$letter}{$i}, object_id)";
			}
		}
		return array_merge(
			array(
				"CREATE TABLE nfields_row_pivot (
  site_id integer NOT NULL,
  row_id bigint NOT NULL CHECK (row_id >= 0),
  pivot_id integer NOT NULL,
  object_id bigint NOT NULL CHECK (object_id >= 0),
  field_id integer NOT NULL,
{$cols}  m1 bigint NOT NULL DEFAULT 0,
  PRIMARY KEY (site_id, row_id)
)",
				'CREATE INDEX nfields_row_pivot_by_object ON nfields_row_pivot (site_id, pivot_id, object_id, field_id)',
			),
			$idx
		);
	}
}

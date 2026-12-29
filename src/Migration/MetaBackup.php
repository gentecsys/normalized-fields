<?php
/**
 * Backup of the core meta rows a collection leaves behind at standalone (WP 4.4c3).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Backend\BackendInterface;
use NFields\Backend\MysqlBackend;
use NFields\Install\Upgrader;
use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

/**
 * Moves the meta rows of a collection's fields (the value rows and their `_name` references) from the core meta
 * tables into `nfields_meta_backup`, and puts them back. The backup table sits in the WordPress MySQL database, so it is
 * reached through a MySQL backend and never through nfields_db() (contracts/schema.sql section 17). Core tables are
 * read and changed with `$wpdb` and core's metadata API (ADR-0009).
 *
 * A field's rows are found through its `_name` reference row, which must hold the field's key, so a meta row of the
 * same name that another plugin wrote is left alone. Rows go out in batches: copied first, then deleted with
 * `delete_metadata_by_mid()`, which does not pass through the meta API filters NF intercepts.
 */
class MetaBackup {

	/**
	 * Core meta table suffix, object column and id column by ObjectType value.
	 *
	 * @var array<int,array{0:string,1:string,2:string,3:string}> Meta type, table property, object column, id column.
	 */
	private const KINDS = array(
		1 => array( 'post', 'postmeta', 'post_id', 'meta_id' ),
		2 => array( 'term', 'termmeta', 'term_id', 'meta_id' ),
		3 => array( 'user', 'usermeta', 'user_id', 'umeta_id' ),
		4 => array( 'comment', 'commentmeta', 'comment_id', 'meta_id' ),
	);

	/**
	 * ObjectType value of users. On multisite the user meta table is shared by every site of the network, so a
	 * collection going standalone on one site leaves its user rows in place: another site may still read them.
	 *
	 * @var int
	 */
	private const SHARED_USER_META = 3;

	/**
	 * Objects counted in the current move, by "type:id", so an object with several fields counts once.
	 *
	 * @var array<string,bool>
	 */
	private array $seen = array();

	/**
	 * Backend on the MySQL side.
	 *
	 * @var BackendInterface
	 */
	private BackendInterface $db;

	/**
	 * Constructor.
	 *
	 * @param BackendInterface|null $db MySQL backend; defaults to a new MysqlBackend.
	 */
	public function __construct( ?BackendInterface $db = null ) {
		$this->db = $db ?? new MysqlBackend();
	}

	/**
	 * Move the unmirrored meta rows of a collection into the backup. On multisite, user meta rows stay (see
	 * SHARED_USER_META) and are only counted.
	 *
	 * @param string                         $collection Collection key.
	 * @param array<int,array<string,mixed>> $fields     Top-level fields of the collection (`key`, `name`, `type`).
	 * @param string[]                       $mirrored   Field keys whose rows the postmeta mirror keeps; these stay.
	 * @param int                            $userId     User who runs it.
	 * @param bool                           $dryRun     Count only.
	 * @param int                            $batch      Reference rows handled per round.
	 * @return array{fields:int,objects:int,rows:int,failed:int,shared:int}|null Null when the NF schema is behind. `shared`
	 *                                                                            counts user meta rows left in place on multisite.
	 */
	public function move( string $collection, array $fields, array $mirrored, int $userId, bool $dryRun = false, int $batch = 200 ): ?array {
		if ( ! Upgrader::isCurrent() ) {
			update_option( Upgrader::NEEDS_RESYNC, 1, false );
			do_action( 'nfields/meta_backup/write_skipped', $collection ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return null;
		}
		$this->seen = array();
		$out        = array(
			'fields'  => 0,
			'objects' => 0,
			'rows'    => 0,
			'failed'  => 0,
			'shared'  => 0,
		);
		foreach ( $fields as $field ) {
			$key  = (string) ( $field['key'] ?? '' );
			$name = (string) ( $field['name'] ?? '' );
			if ( '' === $key || '' === $name || in_array( $key, $mirrored, true ) ) {
				continue;
			}
			++$out['fields'];
			foreach ( self::KINDS as $type => $kind ) {
				if ( self::SHARED_USER_META === $type && is_multisite() ) {
					// Every site of the network reads the same user meta table, so another site may still use these rows.
					$count = array(
						'fields'  => 0,
						'objects' => 0,
						'rows'    => 0,
						'failed'  => 0,
					);
					$this->moveField( $collection, $key, $name, $field, $type, $kind, $userId, true, max( 1, $batch ), $count );
					$out['shared'] += $count['rows'];
					continue;
				}
				$this->moveField( $collection, $key, $name, $field, $type, $kind, $userId, $dryRun, max( 1, $batch ), $out );
			}
		}
		return $out;
	}

	/**
	 * Move one field's rows in one meta table.
	 *
	 * @param string                                     $collection Collection key.
	 * @param string                                     $key        Field key.
	 * @param string                                     $name       Field name.
	 * @param array<string,mixed>                        $field      The field.
	 * @param int                                        $type       ObjectType value.
	 * @param array{0:string,1:string,2:string,3:string} $kind       Table description.
	 * @param int                                        $userId     User.
	 * @param bool                                       $dryRun     Count only.
	 * @param int                                        $batch      Reference rows per round.
	 * @param array<string,int>                          $out        Totals (`objects`, `rows`, `failed`).
	 * @return void
	 */
	private function moveField( string $collection, string $key, string $name, array $field, int $type, array $kind, int $userId, bool $dryRun, int $batch, array &$out ): void {
		global $wpdb;
		list( $metaType, $suffix, $objCol, $idCol ) = $kind;
		$table                                      = $wpdb->$suffix;
		$after                                      = 0;
		$handled                                    = array();
		do {
			// A dry run leaves the reference rows in place, so it walks them by id; a real run removes them, so it starts over.
			$refs  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT {$objCol} AS oid FROM {$table} WHERE meta_key = %s AND meta_value = %s AND {$idCol} > %d ORDER BY {$idCol} ASC LIMIT %d", '_' . $name, $key, $dryRun ? $after : 0, $batch ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
			$moved = 0;
			foreach ( $refs as $ref ) {
				$oid = (int) $ref['oid'];
				if ( isset( $handled[ $oid ] ) ) {
					continue;
				}
				$handled[ $oid ] = true;
				$rows            = $this->objectRows( $table, $objCol, $idCol, $oid, $name, $field );
				if ( ! isset( $this->seen[ $type . ':' . $oid ] ) ) {
					$this->seen[ $type . ':' . $oid ] = true;
					++$out['objects'];
				}
				if ( $dryRun ) {
					$out['rows'] += count( $rows );
					continue;
				}
				foreach ( $rows as $row ) {
					if ( $this->take( $collection, $type, $oid, $row, $metaType, $userId ) ) {
						++$out['rows'];
						++$moved;
					} else {
						++$out['failed'];
					}
				}
			}
			if ( $dryRun ) {
				$last  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare( "SELECT MAX({$idCol}) AS m FROM (SELECT {$idCol} FROM {$table} WHERE meta_key = %s AND meta_value = %s AND {$idCol} > %d ORDER BY {$idCol} ASC LIMIT %d) t", '_' . $name, $key, $after, $batch ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					ARRAY_A
				);
				$after = (int) ( $last[0]['m'] ?? 0 );
			}
			// A real run that moved nothing (every write failed) stops here instead of reading the same rows again.
			$more = count( $refs ) >= $batch;
		} while ( $more && ( $dryRun || $moved > 0 ) );
	}

	/**
	 * One object's meta rows that belong to a field: its value and reference, and the rows below a Series or group.
	 *
	 * @param string              $table     Core meta table.
	 * @param string              $objCol    Object column.
	 * @param string              $idCol     Row id column.
	 * @param int                 $oid       Object ID.
	 * @param string              $name      Field name.
	 * @param array<string,mixed> $field The field.
	 * @return array<int,array{id:int,key:string,value:string|null}>
	 */
	private function objectRows( string $table, string $objCol, string $idCol, int $oid, string $name, array $field ): array {
		global $wpdb;
		$nested = in_array( (string) ( $field['type'] ?? '' ), array( 'repeater', 'group' ), true );
		$sql    = "SELECT {$idCol} AS id, meta_key, meta_value FROM {$table} WHERE {$objCol} = %d AND (meta_key = %s OR meta_key = %s";
		$args   = array( $oid, $name, '_' . $name );
		if ( $nested ) {
			$sql   .= ' OR meta_key LIKE %s OR meta_key LIKE %s';
			$args[] = $wpdb->esc_like( $name . '_' ) . '%';
			$args[] = $wpdb->esc_like( '_' . $name . '_' ) . '%';
		}
		$sql .= ") ORDER BY {$idCol} ASC";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		$match = '/^_?(?:' . self::pattern( $field, preg_quote( $name, '/' ) ) . ')$/';
		$out   = array();
		foreach ( $found as $row ) {
			if ( 1 === preg_match( $match, (string) $row['meta_key'] ) ) {
				$out[] = array(
					'id'    => (int) $row['id'],
					'key'   => (string) $row['meta_key'],
					'value' => null === $row['meta_value'] ? null : (string) $row['meta_value'],
				);
			}
		}
		return $out;
	}

	/**
	 * Regex (no delimiters) for the meta keys a field owns: its own name, and for a group or Series the keys of its
	 * sub-fields, so a separate field whose name merely starts with the group's name is never matched.
	 *
	 * @param array<string,mixed> $field  Field.
	 * @param string              $prefix Regex of the meta key so far (the quoted name, with row indexes).
	 * @return string
	 */
	private static function pattern( array $field, string $prefix ): string {
		$own  = $prefix;
		$type = (string) ( $field['type'] ?? '' );
		if ( ! in_array( $type, array( 'repeater', 'group' ), true ) ) {
			return $own;
		}
		$parts = array( $own );
		foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
			$name = is_array( $sub ) ? (string) ( $sub['name'] ?? '' ) : '';
			if ( '' === $name ) {
				continue;
			}
			$parts[] = self::pattern( $sub, $prefix . ( 'repeater' === $type ? '_\\d+_' : '_' ) . preg_quote( $name, '/' ) );
		}
		return implode( '|', $parts );
	}

	/**
	 * Copy one row into the backup, then delete it from core.
	 *
	 * @param string                                     $collection Collection key.
	 * @param int                                        $type       ObjectType value.
	 * @param int                                        $oid        Object ID.
	 * @param array{id:int,key:string,value:string|null} $row        The row.
	 * @param string                                     $metaType   Core meta type.
	 * @param int                                        $userId     User.
	 * @return bool Whether the row is in the backup and gone from core.
	 */
	private function take( string $collection, int $type, int $oid, array $row, string $metaType, int $userId ): bool {
		try {
			$done = $this->db->execute(
				'INSERT INTO ' . $this->db->table( 'nfields_meta_backup' ) . ' (collection, object_type, object_id, meta_id, meta_key, meta_value, taken, taken_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
				array( $collection, $type, $oid, $row['id'], $row['key'], $row['value'], gmdate( 'Y-m-d H:i:s' ), $userId )
			);
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( $done < 1 ) {
			return false;
		}
		if ( delete_metadata_by_mid( $metaType, $row['id'] ) ) {
			return true;
		}
		// Not deleted: drop the copy again, so a second run does not store the row twice.
		$this->db->execute( 'DELETE FROM ' . $this->db->table( 'nfields_meta_backup' ) . ' WHERE backup_id = ?', array( $this->db->insertId() ) );
		return false;
	}

	/**
	 * Collections with a backup.
	 *
	 * @return array<int,array{collection:string,rows:int,taken:string,taken_by:int}>
	 */
	public function lists(): array {
		if ( ! Upgrader::isCurrent() ) {
			return array();
		}
		$out = array();
		foreach ( $this->db->select( 'SELECT collection, COUNT(*) AS n, MIN(taken) AS taken, MAX(taken_by) AS taken_by FROM ' . $this->db->table( 'nfields_meta_backup' ) . ' GROUP BY collection ORDER BY collection ASC' ) as $row ) {
			$out[] = array(
				'collection' => (string) $row['collection'],
				'rows'       => (int) $row['n'],
				'taken'      => (string) $row['taken'],
				'taken_by'   => (int) $row['taken_by'],
			);
		}
		return $out;
	}

	/**
	 * Put a collection's backed-up rows back into the core meta tables, with the ids they had.
	 *
	 * A row is skipped, and stays in the backup, when its meta key has a row again for that object, or when its id is
	 * taken. The rows are inserted straight into the core table: the meta API would give them new ids and NF's meta
	 * interception would take the values into NF.
	 *
	 * @param string $collection Collection key.
	 * @param int    $batch      Rows per round.
	 * @return array{restored:int,skipped:array<int,array{object_type:int,object_id:int,meta_key:string,reason:string}>}|null Null when the schema is behind.
	 */
	public function restore( string $collection, int $batch = 200 ): ?array {
		global $wpdb;
		if ( ! Upgrader::isCurrent() ) {
			update_option( Upgrader::NEEDS_RESYNC, 1, false );
			do_action( 'nfields/meta_backup/write_skipped', $collection ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return null;
		}
		$out   = array(
			'restored' => 0,
			'skipped'  => array(),
		);
		$after = 0;
		do {
			$rows = $this->db->select(
				'SELECT backup_id, object_type, object_id, meta_id, meta_key, meta_value FROM ' . $this->db->table( 'nfields_meta_backup' ) . ' WHERE collection = ? AND backup_id > ? ORDER BY backup_id ASC LIMIT ' . max( 1, $batch ),
				array( $collection, $after )
			);
			foreach ( $rows as $row ) {
				$after = (int) $row['backup_id'];
				$kind  = self::KINDS[ (int) $row['object_type'] ] ?? null;
				if ( null === $kind ) {
					continue;
				}
				list( $metaType, $suffix, $objCol, $idCol ) = $kind;
				$table                                      = $wpdb->$suffix;
				$oid                                        = (int) $row['object_id'];
				$skipped                                    = static fn( string $reason ): array => array(
					'object_type' => (int) $row['object_type'],
					'object_id'   => $oid,
					'meta_key'    => (string) $row['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'reason'      => $reason,
				);
				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$taken = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$idCol} = %d", (int) $row['meta_id'] ) );
				$has   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$objCol} = %d AND meta_key = %s", $oid, (string) $row['meta_key'] ) );
				if ( $has > 0 ) {
					$out['skipped'][] = $skipped( 'has_value' );
					continue;
				}
				if ( $taken > 0 ) {
					$out['skipped'][] = $skipped( 'id_taken' );
					continue;
				}
				$ok = $wpdb->insert(
					$table,
					array(
						$idCol       => (int) $row['meta_id'],
						$objCol      => $oid,
						'meta_key'   => (string) $row['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value' => $row['meta_value'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! $ok ) {
					$out['skipped'][] = $skipped( 'failed' );
					continue;
				}
				wp_cache_delete( $oid, $metaType . '_meta' );
				$this->db->execute( 'DELETE FROM ' . $this->db->table( 'nfields_meta_backup' ) . ' WHERE backup_id = ?', array( (int) $row['backup_id'] ) );
				++$out['restored'];
			}
			$more = count( $rows ) >= max( 1, $batch );
		} while ( $more );
		return $out;
	}

	/**
	 * Delete the backed-up rows of one field of one object, in every collection.
	 *
	 * @param ObjectType          $type  Object type.
	 * @param int                 $id    Object ID.
	 * @param array<string,mixed> $field The field.
	 * @return int Rows deleted.
	 */
	public function forget( ObjectType $type, int $id, array $field ): int {
		$name = (string) ( $field['name'] ?? '' );
		if ( '' === $name || ! Upgrader::isCurrent() ) {
			return 0;
		}
		$own  = '/^_?(?:' . self::pattern( $field, preg_quote( $name, '/' ) ) . ')$/D';
		$gone = 0;
		foreach ( $this->db->select( 'SELECT backup_id, meta_key FROM ' . $this->db->table( 'nfields_meta_backup' ) . ' WHERE object_type = ? AND object_id = ?', array( $type->value, $id ) ) as $row ) {
			if ( 1 === preg_match( $own, (string) $row['meta_key'] ) ) {
				$gone += $this->db->execute( 'DELETE FROM ' . $this->db->table( 'nfields_meta_backup' ) . ' WHERE backup_id = ?', array( (int) $row['backup_id'] ) );
			}
		}
		return $gone;
	}

	/**
	 * Delete a collection's backup for good.
	 *
	 * @param string $collection Collection key.
	 * @return int Rows deleted.
	 */
	public function purge( string $collection ): int {
		if ( ! Upgrader::isCurrent() ) {
			return 0;
		}
		return $this->db->execute( 'DELETE FROM ' . $this->db->table( 'nfields_meta_backup' ) . ' WHERE collection = ?', array( $collection ) );
	}
}

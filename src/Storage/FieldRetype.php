<?php
/**
 * Field type changes: move a field to its new storage and clear what it held in the old one.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Storage;

use NFields\Backend\BackendInterface;
use NFields\Pivot\Pivot;

defined( 'ABSPATH' ) || exit;

/**
 * Editors may change a field's type at any time, and a field whose type changes loses its values (owner,
 * 2026-12-14): nothing saved under the old type stays behind. When the new type is stored in another table the
 * field also moves to it. What is removed:
 * the field's and its sub-fields' values, Series rows, dictionary entries, row pivot entries, and its query slots
 * with their counts (the slot sync assigns a slot that fits the new type). Small fields are cleared at once, larger
 * ones by the `field_purge` job.
 */
final class FieldRetype {

	/**
	 * Tables that hold values by field_id.
	 */
	public const VALUE_TABLES = array( 'nfields_int', 'nfields_dec', 'nfields_date', 'nfields_str', 'nfields_text', 'nfields_json' );

	/**
	 * Rows removed per table per statement.
	 */
	public const CHUNK = 5000;

	/**
	 * Constructor.
	 *
	 * @param BackendInterface                 $db     Database.
	 * @param FieldMap                         $fields Field map.
	 * @param (\Closure(array<int>):void)|null $queue  Starts the purge job for field ids (null: purge in full now).
	 */
	public function __construct( private BackendInterface $db, private FieldMap $fields, private ?\Closure $queue = null ) {}

	/**
	 * The field and its registered sub-fields, recursively.
	 *
	 * @param FieldDef $def Field.
	 * @return int[] Field ids.
	 */
	public function family( FieldDef $def ): array {
		$ids  = array( $def->id );
		$todo = array( $def->id );
		while ( array() !== $todo ) {
			$id = array_shift( $todo );
			foreach ( $this->fields->children( $id ) as $child ) {
				if ( ! in_array( $child->id, $ids, true ) ) {
					$ids[]  = $child->id;
					$todo[] = $child->id;
				}
			}
		}
		return $ids;
	}

	/**
	 * Saved values a field and its sub-fields hold (index counts, one per table).
	 *
	 * @param FieldDef $def Field.
	 * @return int Values.
	 */
	public function valueCount( FieldDef $def ): int {
		$ids = $this->family( $def );
		$in  = implode( ',', array_fill( 0, count( $ids ), '?' ) );
		$n   = 0;
		foreach ( self::VALUE_TABLES as $table ) {
			$row = $this->db->select( 'SELECT COUNT(*) AS n FROM ' . $this->db->table( $table ) . ' WHERE field_id IN (' . $in . ')', $ids );
			$n  += (int) ( $row[0]['n'] ?? 0 );
		}
		return $n;
	}

	/**
	 * Move a field to new storage and clear what it held in the old one.
	 *
	 * @param FieldDef  $def   Field as registered now.
	 * @param DataTable $table New data table.
	 * @param bool      $multi New multi flag.
	 * @return FieldDef The field as registered after the change.
	 */
	public function retype( FieldDef $def, DataTable $table, bool $multi ): FieldDef {
		if ( $def->table === $table && $def->multi === $multi ) {
			return $def;
		}
		if ( $def->table === $table ) {
			// Only the multi flag changed: both layouts keep the first value at position 0, so values are converted, not cleared.
			$this->convertMulti( $def, $multi );
			$new = $this->fields->retype( $def->key, $table, $multi ) ?? $def;
			return $new;
		}
		$this->clear( $def );
		$new = $this->fields->retype( $def->key, $table, $multi ) ?? $def;
		/**
		 * Fires after a field moved to new storage and its old values were cleared (or queued for clearing).
		 *
		 * @param string    $key   Field key.
		 * @param DataTable $from  Old data table.
		 * @param DataTable $to    New data table.
		 */
		do_action( 'nfields/field/retyped', $def->key, $def->table, $table ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return $new;
	}

	/**
	 * Saved values a list-to-single change would drop: rows after the first position, in the field's own table.
	 *
	 * @param FieldDef $def Field.
	 * @return int Values.
	 */
	public function extraValues( FieldDef $def ): int {
		if ( ! $def->table->hasValues() ) {
			return 0;
		}
		$row = $this->db->select( 'SELECT COUNT(*) AS n FROM ' . $this->db->table( $def->table->table() ) . ' WHERE field_id = ? AND position > 0', array( $def->id ) );
		return (int) ( $row[0]['n'] ?? 0 );
	}

	/**
	 * Switch a field between one value and a list in the same table. A single value becomes a one-item list, a list
	 * keeps its first value. Slots, dictionary and row pivot entries go (the next slot assignment rebuilds them).
	 *
	 * @param FieldDef $def   Field as registered now.
	 * @param bool     $multi New multi flag.
	 * @return void
	 */
	private function convertMulti( FieldDef $def, bool $multi ): void {
		$this->releaseSlots( array( $def->id ) );
		$this->clearSide( array( $def->id ) );
		if ( $multi || ! $def->table->hasValues() ) {
			return;
		}
		// Long texts also have a row in nfields_text at the same position.
		$tables = DataTable::Str === $def->table ? array( 'nfields_str', 'nfields_text' ) : array( $def->table->table() );
		foreach ( $tables as $name ) {
			do {
				$gone = $this->db->execute( $this->db->dialect()->deleteLimited( $this->db->table( $name ), 'field_id = ? AND position > 0', self::CHUNK ), array( $def->id ) );
			} while ( $gone >= self::CHUNK );
		}
		ValueCache::reset( $this->db );
	}

	/**
	 * Remove everything a field and its sub-fields hold, keeping the field registered as it is: values, Series rows,
	 * dictionary and row pivot entries, and its query slots with their counts. Used for every type change (owner:
	 * a field whose type changes loses its values), with or without a storage change.
	 *
	 * @param FieldDef $def Field.
	 * @return void
	 */
	public function clear( FieldDef $def ): void {
		$defs = $this->familyDefs( $def );
		$ids  = array_map( static fn( FieldDef $d ): int => $d->id, $defs );
		$this->releaseSlots( $ids );
		$this->clearSide( $ids );
		// The old ids leave the map and only the purge touches them; the fields come back under new ids, so values
		// saved from now on are never in the purge's reach.
		foreach ( $defs as $old ) {
			$this->fields->retire( $old );
		}
		$renamed = array( $def->parentId => $def->parentId ); // A sub-field stays in its Series.
		foreach ( $defs as $old ) {
			$parent = $renamed[ $old->parentId ] ?? 0;
			$fresh  = $this->fields->register( $old->key, $old->name, $old->table, $old->multi, $parent );

			$renamed[ $old->id ] = $fresh->id;
		}
		$done = $this->purgeChunk( $ids );
		if ( ! $done ) {
			if ( null !== $this->queue ) {
				( $this->queue )( $ids );
			} else {
				do {
					$done = $this->purgeChunk( $ids );
				} while ( ! $done );
			}
		}
	}

	/**
	 * The field and its registered sub-fields, parents before children.
	 *
	 * @param FieldDef $def Field.
	 * @return FieldDef[]
	 */
	private function familyDefs( FieldDef $def ): array {
		$defs = array( $def->id => $def );
		$todo = array( $def->id );
		while ( array() !== $todo ) {
			$id = array_shift( $todo );
			foreach ( $this->fields->children( $id ) as $child ) {
				if ( ! isset( $defs[ $child->id ] ) ) {
					$defs[ $child->id ] = $child;
					$todo[]             = $child->id;
				}
			}
		}
		return array_values( $defs );
	}

	/**
	 * Remove up to CHUNK rows per table for the fields.
	 *
	 * @param int[] $ids Field ids.
	 * @return bool True when nothing is left.
	 */
	public function purgeChunk( array $ids ): bool {
		if ( array() === $ids ) {
			return true;
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '?' ) );
		$done = true;
		foreach ( array_merge( self::VALUE_TABLES, array( 'nfields_rows' ) ) as $table ) {
			$gone = $this->db->execute( $this->db->dialect()->deleteLimited( $this->db->table( $table ), 'field_id IN (' . $in . ')', self::CHUNK ), $ids );
			if ( $gone >= self::CHUNK ) {
				$done = false;
			}
		}
		if ( $done ) {
			$this->fields->discardRetired( $ids );
		}
		return $done;
	}

	/**
	 * Take the fields out of their query slots and drop the slots' counts; the pivot rebuild after the next slot
	 * assignment rewrites the columns.
	 *
	 * @param int[] $ids Field ids.
	 * @return void
	 */
	private function releaseSlots( array $ids ): void {
		$in    = implode( ',', array_fill( 0, count( $ids ), '?' ) );
		$slots = $this->db->table( 'nfields_pivot_slots' );
		$held  = $this->db->select( 'SELECT pivot_id, repeater_id, slot FROM ' . $slots . ' WHERE field_id IN (' . $in . ') OR repeater_id IN (' . $in . ')', array_merge( $ids, $ids ) );
		if ( array() === $held ) {
			return;
		}
		foreach ( $held as $row ) {
			$this->db->execute( 'DELETE FROM ' . $slots . ' WHERE pivot_id = ? AND repeater_id = ? AND slot = ?', array( (int) $row['pivot_id'], (int) $row['repeater_id'], (string) $row['slot'] ) );
			if ( 0 === (int) $row['repeater_id'] ) {
				$this->db->execute( 'DELETE FROM ' . $this->db->table( 'nfields_count' ) . ' WHERE pivot_id = ? AND dim = ?', array( (int) $row['pivot_id'], (string) $row['slot'] ) );
			}
		}
		Pivot::definitionsChanged();
	}

	/**
	 * Dictionary and row pivot entries of the fields.
	 *
	 * @param int[] $ids Field ids.
	 * @return void
	 */
	private function clearSide( array $ids ): void {
		$in = implode( ',', array_fill( 0, count( $ids ), '?' ) );
		$this->db->execute( 'DELETE FROM ' . $this->db->table( 'nfields_dict' ) . ' WHERE field_id IN (' . $in . ')', $ids );
		$this->db->execute( 'DELETE FROM ' . $this->db->table( 'nfields_row_pivot' ) . ' WHERE field_id IN (' . $in . ')', $ids );
	}
}

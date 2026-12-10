<?php
/**
 * Read/write store for scalar, multi-valued and Series fields.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Storage;

use NF\Backend\BackendInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Typed-table store (design: "Storage by field type"). Pivot sync is added by the pivot WPs.
 * Series rows are one level deep here; nested Series are a later WP.
 */
final class Store {

	/**
	 * Longest value kept whole in nf_str; longer values keep this prefix there and the full value in nf_text.
	 */
	private const STR_MAX = 191;

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db     Backend.
	 * @param FieldMap         $fields Field map.
	 * @param RowSorter|null   $sorter Series row sorter.
	 */
	public function __construct( private BackendInterface $db, private FieldMap $fields, private ?RowSorter $sorter = null ) {}

	/**
	 * Option listing the field IDs that have held an off-type value (see offTypeIds()).
	 */
	public const OFF_TYPE_OPTION = 'nf_offtype_fields';

	/**
	 * Memo of the option, keyed by field ID.
	 *
	 * @var array<int,true>|null
	 */
	private ?array $offType = null;

	/**
	 * Option listing the fields of OFF_TYPE_OPTION that have held an array, not only `''` (see holdsArrays()).
	 */
	public const ARRAYS_OPTION = 'nf_array_fields';

	/**
	 * Option listing the Series field IDs that have been saved with no rows (see hasEmptyRows()).
	 */
	public const EMPTY_ROWS_OPTION = 'nf_empty_series_fields';

	/**
	 * Memo of the empty-Series option, keyed by field ID.
	 *
	 * @var array<int,true>|null
	 */
	private ?array $emptyRows = null;

	/**
	 * Saved-empty memo from reads: "type|object|field" => whether a saved-empty marker exists, `list` for one of an
	 * empty array.
	 *
	 * @var array<string,bool|string>
	 */
	private array $savedEmpty = array();

	/**
	 * Read a field. Scalar fields return the value or null; multi-valued fields return a list in order.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Field key.
	 * @return mixed
	 */
	public function get( ObjectType $type, int $id, string $key ): mixed {
		$def = $this->valueField( $key );
		if ( DataTable::None === $def->table ) {
			return $this->readGroup( $def, $type, $id );
		}
		$out = $this->readValues( $def, $type, $id, 0 );
		return $def->multi ? $out : ( $out[0] ?? null );
	}

	/**
	 * Read one field for many objects: one query per typed table touched (plus one for long text and one for
	 * off-type values when present), whatever the number of objects.
	 *
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @param string     $key  Field key.
	 * @return array<int,mixed> Value per object ID, shaped as get() returns it (null or an empty list when unset).
	 */
	public function getMany( ObjectType $type, array $ids, string $key ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$def = $this->valueField( $key );
		if ( array() === $ids ) {
			return array();
		}
		return $this->readMany( $def, $type, $ids );
	}

	/**
	 * Batch read for a value or group-like field.
	 *
	 * @param FieldDef   $def  Field.
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @return array<int,mixed>
	 */
	private function readMany( FieldDef $def, ObjectType $type, array $ids ): array {
		$out = array();
		if ( DataTable::None === $def->table ) {
			foreach ( $ids as $id ) {
				$out[ $id ] = array();
			}
			foreach ( $this->fields->children( $def->id ) as $child ) {
				foreach ( $this->readMany( $child, $type, $ids ) as $id => $value ) {
					$out[ $id ][ $child->name ] = $value;
				}
			}
			return $out;
		}
		$by = $this->readValuesMany( $def, $type, $ids );
		foreach ( $ids as $id ) {
			$vals       = $by[ $id ] ?? array();
			$out[ $id ] = $def->multi ? $vals : ( $vals[0] ?? null );
		}
		return $out;
	}

	/**
	 * Values per object for (field, row 0) in position order.
	 *
	 * @param FieldDef   $def  Field.
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @return array<int,array<int,mixed>>
	 */
	private function readValuesMany( FieldDef $def, ObjectType $type, array $ids ): array {
		$rows = $this->valueRows( $def->table->table(), $type, $def->id, $ids, 0 );
		if ( DataTable::Str === $def->table ) {
			$rows = $this->withSpillMany( $def, $type, $rows );
		}
		$by = array();
		foreach ( $rows as $r ) {
			$by[ (int) $r['object_id'] ][] = $def->table->fromDb( $r['value'] );
		}
		if ( $this->hasOffType( $def ) ) {
			$missing = array_values( array_diff( $ids, array_keys( $by ) ) );
			if ( array() !== $missing ) {
				$json = $this->valueRows( 'nf_json', $type, $def->id, $missing, 0, 0 );
				foreach ( $missing as $oid ) {
					$this->savedEmpty[ self::memoKey( $type, (int) $oid, $def ) ] = false;
				}
				foreach ( $json as $r ) {
					$value = DataTable::Json->fromDb( $r['value'] );
					if ( null === $value || array() === $value ) {
						$this->savedEmpty[ self::memoKey( $type, (int) $r['object_id'], $def ) ] = null === $value ? true : 'list';
						continue;
					}
					$by[ (int) $r['object_id'] ] = array( $value );
				}
			}
		}
		return $by;
	}

	/**
	 * Replace 191-char prefixes with the full value from nf_text, for many objects at once.
	 *
	 * @param FieldDef                       $def  Field.
	 * @param ObjectType                     $type Object type.
	 * @param array<int,array<string,mixed>> $rows nf_str rows ordered by object and position.
	 * @return array<int,array<string,mixed>>
	 */
	private function withSpillMany( FieldDef $def, ObjectType $type, array $rows ): array {
		$long = array();
		foreach ( $rows as $r ) {
			if ( mb_strlen( (string) $r['value'] ) >= self::STR_MAX ) {
				$long[ (int) $r['object_id'] ] = true;
			}
		}
		if ( array() === $long ) {
			return $rows;
		}
		$full = $this->valueRows( 'nf_text', $type, $def->id, array_keys( $long ), 0 );
		$by   = array();
		foreach ( $full as $f ) {
			$by[ (int) $f['object_id'] ][ (int) $f['position'] ] = $f['value'];
		}
		$index = array();
		foreach ( $rows as $i => $r ) {
			$oid = (int) $r['object_id'];
			$pos = $index[ $oid ] ?? 0;
			if ( isset( $by[ $oid ][ $pos ] ) ) {
				$rows[ $i ]['value'] = $by[ $oid ][ $pos ];
			}
			$index[ $oid ] = $pos + 1;
		}
		return $rows;
	}

	/**
	 * Write a field, replacing what was there. Null or an empty list removes it.
	 *
	 * @param ObjectType $type  Object type.
	 * @param int        $id    Object ID.
	 * @param string     $key   Field key.
	 * @param mixed      $value Scalar, or a list for multi-valued fields.
	 * @return void
	 */
	public function set( ObjectType $type, int $id, string $key, mixed $value ): void {
		$def = $this->valueField( $key );
		$this->db->transaction(
			function () use ( $def, $type, $id, $value ): void {
				if ( DataTable::None === $def->table ) {
					$this->writeComposite( $def, $type, $id, $value );
					return;
				}
				$this->writeValues( $def, $type, $id, 0, $value );
			}
		);
		$this->changed( $type, $id );
	}

	/**
	 * Record that a field was saved empty (ACF keeps `''` or `array()` and its reference): no typed value, but the
	 * field counts as saved. The marker is a JSON `null` (or `[]` for `array()`) row in nf_json, so it needs no
	 * table of its own; reads through get() and getMany() still return null or an empty list. A composite (link,
	 * Google Map) has one too; a Series keeps its own.
	 *
	 * @param ObjectType $type    Object type.
	 * @param int        $id      Object ID.
	 * @param string     $key     Field key.
	 * @param bool       $asArray Saved as `array()`, not `''`: ACF reads back the one it was given.
	 * @return void
	 */
	public function setEmpty( ObjectType $type, int $id, string $key, bool $asArray = false ): void {
		$def = $this->valueField( $key );
		if ( DataTable::Json === $def->table ) {
			$this->set( $type, $id, $key, null );
			return;
		}
		$this->db->transaction(
			function () use ( $def, $type, $id, $asArray ): void {
				$this->markOffType( $def, $asArray && ! $def->multi );
				if ( DataTable::None === $def->table ) {
					$this->writeComposite( $def, $type, $id, null );
				} else {
					$this->deleteValues( $def, $type, $id, 0 );
				}
				$this->db->execute(
					'INSERT INTO ' . $this->db->table( 'nf_json' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)',
					array( $type->value, $id, $def->id, DataTable::Json->toDb( $asArray ? array() : null ) )
				);
				unset( $this->savedEmpty[ self::memoKey( $type, $id, $def ) ] );
			}
		);
		$this->changed( $type, $id );
	}

	/**
	 * Whether a field was saved empty on an object (a marker from setEmpty() and no value). Reads already done
	 * through get() or getMany() answer from memory; otherwise one query, and only for fields that ever held a marker.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Field key.
	 * @return bool
	 */
	public function isSavedEmpty( ObjectType $type, int $id, string $key ): bool {
		$def = $this->fields->byKey( $key );
		if ( null === $def || DataTable::Rows === $def->table || DataTable::Json === $def->table || ! $this->hasOffType( $def ) ) {
			return false;
		}
		$memo = self::memoKey( $type, $id, $def );
		if ( ! isset( $this->savedEmpty[ $memo ] ) ) {
			if ( DataTable::None === $def->table ) {
				$this->savedEmpty[ $memo ] = array() !== $this->valueRows( 'nf_json', $type, $def->id, array( $id ), 0 );
			} else {
				$this->get( $type, $id, $key );
			}
		}
		return false !== ( $this->savedEmpty[ $memo ] ?? false );
	}

	/**
	 * Whether a field was saved empty on an object as `array()`, not `''`.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Field key.
	 * @return bool
	 */
	public function isSavedEmptyList( ObjectType $type, int $id, string $key ): bool {
		$def = $this->fields->byKey( $key );
		return null !== $def && $this->isSavedEmpty( $type, $id, $key ) && 'list' === ( $this->savedEmpty[ self::memoKey( $type, $id, $def ) ] ?? false );
	}

	/**
	 * Whether a Series was saved with no rows on an object (ACF keeps `''` and its reference). One query, and only
	 * for Series that ever were saved empty.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Series field key.
	 * @return bool
	 */
	public function hasEmptyRows( ObjectType $type, int $id, string $key ): bool {
		$def = $this->fields->byKey( $key );
		if ( null === $def || DataTable::Rows !== $def->table || ! isset( $this->emptyRowIds()[ $def->id ] ) ) {
			return false;
		}
		$memo = self::memoKey( $type, $id, $def );
		if ( ! isset( $this->savedEmpty[ $memo ] ) ) {
			$this->savedEmpty[ $memo ] = array() !== $this->valueRows( 'nf_json', $type, $def->id, array( $id ), 0 );
		}
		return false !== $this->savedEmpty[ $memo ];
	}

	/**
	 * Forget the saved-empty memo (switch_blog, or a flush).
	 *
	 * @return void
	 */
	public function forgetSavedEmpty(): void {
		$this->savedEmpty = array();
		$this->present    = array();
		$this->primed     = array();
		$this->raw        = array();
		$this->offType    = null;
		$this->emptyRows  = null;
	}

	/**
	 * Memo key of an (object, field).
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param FieldDef   $def  Field.
	 * @return string
	 */
	private static function memoKey( ObjectType $type, int $id, FieldDef $def ): string {
		return $type->value . '|' . $id . '|' . $def->id;
	}

	/**
	 * Delete a field's value (and rows, for a Series).
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Field key.
	 * @return void
	 */
	public function delete( ObjectType $type, int $id, string $key ): void {
		$def = $this->fields->byKey( $key );
		if ( null === $def ) {
			return;
		}
		$this->db->transaction(
			function () use ( $def, $type, $id ): void {
				if ( DataTable::Rows === $def->table ) {
					$this->deleteRows( $def, $type, $id );
				} elseif ( DataTable::None === $def->table ) {
					$this->writeComposite( $def, $type, $id, null );
				} else {
					$this->deleteValues( $def, $type, $id, 0 );
				}
			}
		);
		$this->changed( $type, $id );
	}

	/**
	 * Delete what an object holds in other top-level fields of the same name: ACF keeps one meta row per name, so a
	 * write or a delete through one field's key replaces them all.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Key of the field just written or deleted.
	 * @return void
	 */
	public function dropSameName( ObjectType $type, int $id, string $key ): void {
		$def = $this->fields->byKey( $key );
		if ( null === $def || 0 !== $def->parentId || '' === $def->name ) {
			return;
		}
		$others = array();
		foreach ( $this->fields->children( 0 ) as $other ) {
			if ( $other->name === $def->name && $other->id !== $def->id ) {
				$others[] = $other;
			}
		}
		if ( array() === $others ) {
			return;
		}
		$held = $this->topLevelWithValues( $type, $id );
		foreach ( $others as $other ) {
			if ( isset( $held[ $other->id ] ) ) {
				$this->delete( $type, $id, $other->key );
			}
		}
	}

	/**
	 * Read Series rows as a list of arrays keyed by sub-field name.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Series field key.
	 * @return array<int,array<string,mixed>>
	 */
	public function getRows( ObjectType $type, int $id, string $key ): array {
		$out  = $this->readRows( $type, $id, $key );
		$rule = $this->sorter?->rule( $key );
		if ( null !== $rule && RowSortRule::ON_READ === $rule->mode ) {
			return $this->sorter->sort( $out, $rule, $key, $id );
		}
		return $out;
	}

	/**
	 * Read Series rows for many objects: one query for the row ids plus one per sub-field typed table (and one
	 * for long text or off-type values when present), whatever the number of objects.
	 *
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @param string     $key  Series field key.
	 * @return array<int,array<int,array<string,mixed>>> Rows per object ID, shaped as getRows() returns them.
	 */
	public function getRowsMany( ObjectType $type, array $ids, string $key ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$def = $this->rowsField( $key );
		if ( array() === $ids ) {
			return array();
		}
		$rowRows = $this->seriesRowIds( $type, $def->id, $ids );
		$out     = array();
		$owner   = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = array();
		}
		foreach ( $rowRows as $r ) {
			$owner[ (int) $r['row_id'] ] = (int) $r['object_id'];
		}
		$cells = array();
		if ( array() !== $owner ) {
			foreach ( $this->fields->children( $def->id ) as $sub ) {
				foreach ( $this->readSubValuesMany( $sub, $type, $ids, $owner ) as $row_id => $vals ) {
					$cells[ $row_id ][ $sub->name ] = $vals;
				}
			}
		}
		$rule = $this->sorter?->rule( $key );
		foreach ( $rowRows as $r ) {
			$row_id = (int) $r['row_id'];
			$row    = array();
			foreach ( $this->fields->children( $def->id ) as $sub ) {
				$vals              = $cells[ $row_id ][ $sub->name ] ?? array();
				$row[ $sub->name ] = $sub->multi ? $vals : ( $vals[0] ?? null );
			}
			$out[ (int) $r['object_id'] ][] = $row;
		}
		if ( null !== $rule && RowSortRule::ON_READ === $rule->mode ) {
			foreach ( $out as $id => $rows ) {
				$out[ $id ] = $this->sorter->sort( $rows, $rule, $key, $id );
			}
		}
		return $out;
	}

	/**
	 * Sub-field values for many rows: one query, plus long text and off-type lookups only when needed.
	 *
	 * @param FieldDef       $sub   Sub-field.
	 * @param ObjectType     $type  Object type.
	 * @param int[]          $ids   Object IDs.
	 * @param array<int,int> $owner Object ID by row ID.
	 * @return array<int,array<int,mixed>> Values by row ID in position order.
	 */
	private function readSubValuesMany( FieldDef $sub, ObjectType $type, array $ids, array $owner ): array {
		$rows = $this->valueRows( $sub->table->table(), $type, $sub->id, $ids );
		$rows = array_values( array_filter( $rows, static fn( array $r ): bool => isset( $owner[ (int) $r['row_id'] ] ) ) );
		if ( DataTable::Str === $sub->table ) {
			$long = false;
			foreach ( $rows as $r ) {
				if ( mb_strlen( (string) $r['value'] ) >= self::STR_MAX ) {
					$long = true;
					break;
				}
			}
			if ( $long ) {
				$full = array();
				foreach ( $this->valueRows( 'nf_text', $type, $sub->id, $ids ) as $f ) {
					$full[ (int) $f['row_id'] ][ (int) $f['position'] ] = $f['value'];
				}
				$seen = array();
				foreach ( $rows as $i => $r ) {
					$rid = (int) $r['row_id'];
					$pos = $seen[ $rid ] ?? 0;
					if ( isset( $full[ $rid ][ $pos ] ) ) {
						$rows[ $i ]['value'] = $full[ $rid ][ $pos ];
					}
					$seen[ $rid ] = $pos + 1;
				}
			}
		}
		$by = array();
		foreach ( $rows as $r ) {
			$by[ (int) $r['row_id'] ][] = $sub->table->fromDb( $r['value'] );
		}
		if ( $this->hasOffType( $sub ) ) {
			foreach ( $this->valueRows( 'nf_json', $type, $sub->id, $ids, null, 0 ) as $j ) {
				$rid = (int) $j['row_id'];
				if ( isset( $owner[ $rid ] ) && ! isset( $by[ $rid ] ) ) {
					$by[ $rid ] = array( DataTable::Json->fromDb( $j['value'] ) );
				}
			}
		}
		return $by;
	}

	/**
	 * Series rows in stored (`row_order`) order, bypassing any read-time sort rule: row i is the i-th row id.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Series field key.
	 * @return array<int,array<string,mixed>>
	 */
	public function getStoredRows( ObjectType $type, int $id, string $key ): array {
		return $this->readRows( $type, $id, $key );
	}

	/**
	 * Read Series rows in stored order.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param string     $key  Series field key.
	 * @return array<int,array<string,mixed>>
	 */
	private function readRows( ObjectType $type, int $id, string $key ): array {
		$def  = $this->rowsField( $key );
		$subs = $this->fields->children( $def->id );
		$rows = $this->seriesRowIds( $type, $def->id, array( $id ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$row_id = (int) $r['row_id'];
			$row    = array();
			foreach ( $subs as $sub ) {
				$vals = $this->readValues( $sub, $type, $id, $row_id );
				if ( $sub->multi ) {
					$row[ $sub->name ] = $vals;
				} elseif ( array() !== $vals ) {
					$row[ $sub->name ] = $vals[0];
				} else {
					$row[ $sub->name ] = null;
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Sort the stored Series rows once and rewrite `row_order` in one statement (editor action, or any mode on demand).
	 *
	 * @param ObjectType       $type Object type.
	 * @param int              $id   Object ID.
	 * @param string           $key  Series field key.
	 * @param RowSortRule|null $rule Rule; defaults to the field's own rule.
	 * @return bool False when there is no rule or no sorter.
	 */
	public function sortRows( ObjectType $type, int $id, string $key, ?RowSortRule $rule = null ): bool {
		$rule ??= $this->sorter?->rule( $key );
		if ( null === $this->sorter || null === $rule ) {
			return false;
		}
		$def    = $this->rowsField( $key );
		$ids    = $this->db->select(
			'SELECT row_id FROM ' . $this->db->table( 'nf_rows' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND parent_row_id = 0 ORDER BY row_order',
			array( $type->value, $id, $def->id )
		);
		$rows   = $this->readRows( $type, $id, $key );
		$rowIds = array_map( static fn( array $r ): int => (int) $r['row_id'], $ids );
		$tagged = array();
		foreach ( $rows as $i => $row ) {
			$row['__nf_row_id'] = $rowIds[ $i ];
			$tagged[]           = $row;
		}
		$sorted = $this->sorter->sort( $tagged, $rule->withMode( RowSortRule::MANUAL ), $key, $id );
		$order  = array();
		foreach ( $sorted as $row ) {
			if ( isset( $row['__nf_row_id'] ) ) {
				$order[] = (int) $row['__nf_row_id'];
			}
		}
		if ( count( $order ) !== count( $rowIds ) || array_diff( $order, $rowIds ) !== array() ) {
			return false; // A filter dropped or rebuilt rows: keep the stored order.
		}
		if ( $order === $rowIds ) {
			return true;
		}
		$case = 'CASE row_id';
		$args = array();
		foreach ( $order as $pos => $row_id ) {
			$case  .= ' WHEN ? THEN ?';
			$args[] = $row_id;
			$args[] = $pos;
		}
		$case .= ' END';
		$marks = implode( ',', array_fill( 0, count( $order ), '?' ) );
		$this->db->execute(
			'UPDATE ' . $this->db->table( 'nf_rows' ) . ' SET row_order = ' . $case . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND parent_row_id = 0 AND row_id IN (' . $marks . ')',
			array_merge( $args, array( $type->value, $id, $def->id ), $order )
		);
		/**
		 * Fires after rows were re-sorted and stored.
		 *
		 * @param array{key:string} $field Field info.
		 * @param int               $id    Object ID.
		 * @param int[]             $order New row_id order.
		 */
		do_action( 'nf/repeater/sorted', array( 'key' => $key ), $id, $order ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$this->changed( $type, $id );
		return true;
	}

	/**
	 * Replace all Series rows. Row order is the list order. Sub-fields must be registered with the Series as parent.
	 *
	 * @param ObjectType                     $type Object type.
	 * @param int                            $id   Object ID.
	 * @param string                         $key  Series field key.
	 * @param array<int,array<string,mixed>> $rows Rows keyed by sub-field name.
	 * @return void
	 * @throws \InvalidArgumentException On an unknown sub-field.
	 */
	public function setRows( ObjectType $type, int $id, string $key, array $rows ): void {
		$def    = $this->rowsField( $key );
		$byName = array();
		$rule   = $this->sorter?->rule( $key );
		if ( null !== $rule && RowSortRule::ON_SAVE === $rule->mode ) {
			$rows = $this->sorter->sort( $rows, $rule, $key, $id );
		}
		foreach ( $this->fields->children( $def->id ) as $sub ) {
			if ( ! $sub->table->hasValues() ) {
				throw new \InvalidArgumentException( 'Nested Series are not supported yet.' );
			}
			$byName[ $sub->name ] = $sub;
		}
		$this->db->transaction(
			function () use ( $def, $type, $id, $rows, $byName ): void {
				$this->deleteRows( $def, $type, $id );
				if ( array() === $rows ) {
					// Saved with no rows: a marker, so reads tell it from a Series never saved.
					$this->markEmptyRows( $def );
					$this->db->execute(
						'INSERT INTO ' . $this->db->table( 'nf_json' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)',
						array( $type->value, $id, $def->id, DataTable::Json->toDb( null ) )
					);
					$this->savedEmpty[ self::memoKey( $type, $id, $def ) ] = true;
					return;
				}
				$order = 0;
				foreach ( array_values( $rows ) as $row ) {
					$this->db->execute(
						'INSERT INTO ' . $this->db->table( 'nf_rows' ) . ' (object_type, object_id, field_id, parent_row_id, row_order) VALUES (?, ?, ?, 0, ?)',
						array( $type->value, $id, $def->id, $order++ )
					);
					$row_id = $this->db->insertId();
					foreach ( $row as $name => $value ) {
						if ( ! isset( $byName[ $name ] ) ) {
							throw new \InvalidArgumentException( 'Unknown Series sub-field: ' . sanitize_key( (string) $name ) );
						}
						$this->writeValues( $byName[ $name ], $type, $id, $row_id, $value );
					}
				}
			}
		);
		$this->changed( $type, $id );
	}

	/**
	 * Remove every NF value of an object (post deletion).
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return void
	 */
	public function deleteObject( ObjectType $type, int $id ): void {
		$this->savedEmpty = array();
		$this->db->transaction(
			function () use ( $type, $id ): void {
				foreach ( DataTable::cases() as $t ) {
					if ( $t->hasValues() ) {
						$this->db->execute( 'DELETE FROM ' . $this->db->table( $t->table() ) . ' WHERE object_type = ? AND object_id = ?', array( $type->value, $id ) );
					}
				}
				$this->db->execute( 'DELETE FROM ' . $this->db->table( 'nf_rows' ) . ' WHERE object_type = ? AND object_id = ?', array( $type->value, $id ) );
			}
		);
		$this->changed( $type, $id );
	}

	/**
	 * Top-level fields holding anything for one object (values, Series rows or saved-empty markers), in one query.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array<int,true> Top-level field IDs.
	 */
	public function topLevelWithValues( ObjectType $type, int $id ): array {
		$memo = $this->db->table( 'nf_fields' ) . '|' . $type->value . '|' . $id;
		if ( isset( $this->present[ $memo ] ) ) {
			return $this->present[ $memo ];
		}
		return $this->topLevelWithValuesMany( $type, array( $id ) )[ $id ];
	}

	/**
	 * Top-level fields holding anything for each of many objects, in one query.
	 *
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @return array<int,array<int,true>> Top-level field IDs per object ID (every requested ID is present).
	 */
	public function topLevelWithValuesMany( ObjectType $type, array $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		if ( count( $this->present ) + count( $ids ) > self::PRESENT_CAP ) {
			$this->present = array();
		}
		$in     = implode( ', ', array_fill( 0, count( $ids ), '?' ) );
		$parts  = array();
		$params = array();
		$tables = array();
		foreach ( DataTable::cases() as $t ) {
			if ( $t->hasValues() ) {
				$tables[] = $t->table();
			}
		}
		$tables[] = 'nf_rows';
		foreach ( $tables as $table ) {
			$parts[] = 'SELECT object_id, field_id FROM ' . $this->db->table( $table ) . ' WHERE object_type = ? AND object_id IN (' . $in . ')';
			array_push( $params, $type->value, ...$ids );
		}
		$out = array_fill_keys( $ids, array() );
		foreach ( $this->db->select( implode( ' UNION ', $parts ), $params ) as $row ) {
			$out[ (int) $row['object_id'] ][ $this->topLevelOf( (int) $row['field_id'] ) ] = true;
		}
		$prefix = $this->db->table( 'nf_fields' ) . '|' . $type->value . '|';
		foreach ( $out as $id => $fields ) {
			$this->present[ $prefix . $id ] = $fields;
		}
		return $out;
	}

	/**
	 * Most objects held by primeMany() at once.
	 */
	private const PRIMED_CAP = 3000;

	/**
	 * Objects whose stored values primeMany() holds, by "table prefix|type|id".
	 *
	 * @var array<string,true>
	 */
	private array $primed = array();

	/**
	 * Stored rows held by primeMany(): logical table, then "table prefix|type|id", then field ID, rows in
	 * (row_id, position) order. For `nf_rows`, each entry is array( row_id, row_order ) in row order, parent 0 only.
	 *
	 * @var array<string,array<string,array<int,array<int,array<string,int|string>>>>>
	 */
	private array $raw = array();

	/**
	 * Load every stored value, Series row and saved-empty marker of many objects in one query (one UNION ALL over
	 * the typed tables and `nf_rows`). Later reads of those objects through get(), getMany(), getRows() and
	 * getRowsMany() answer from memory, with the same values as before. A write to an object drops it again.
	 *
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @return void
	 */
	public function primeMany( ObjectType $type, array $ids ): void {
		$todo = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( ! isset( $this->primed[ $this->objectKey( $type, $id ) ] ) ) {
				$todo[] = $id;
			}
		}
		if ( array() === $todo ) {
			return;
		}
		if ( count( $this->primed ) + count( $todo ) > self::PRIMED_CAP ) {
			$this->primed = array();
			$this->raw    = array();
		}
		$in      = implode( ', ', array_fill( 0, count( $todo ), '?' ) );
		$parts   = array();
		$params  = array();
		$dialect = $this->db->dialect();
		// One text column for every branch, cast explicitly (portable; the strings match what each table returns).
		foreach ( DataTable::cases() as $t ) {
			if ( $t->hasValues() ) {
				$value   = in_array( $t, array( DataTable::Text, DataTable::Json ), true ) ? 'value' : $dialect->cast( 'value', 'str' );
				$parts[] = 'SELECT \'' . $t->table() . '\' AS t, object_id, field_id, row_id, position, ' . $value . ' AS value FROM ' . $this->db->table( $t->table() ) . ' WHERE object_type = ? AND object_id IN (' . $in . ')';
				array_push( $params, $type->value, ...$todo );
			}
		}
		$parts[] = 'SELECT \'nf_rows\' AS t, object_id, field_id, row_id, parent_row_id AS position, ' . $dialect->cast( 'row_order', 'str' ) . ' AS value FROM ' . $this->db->table( 'nf_rows' ) . ' WHERE object_type = ? AND object_id IN (' . $in . ')';
		array_push( $params, $type->value, ...$todo );
		$rows = $this->db->select( implode( ' UNION ALL ', $parts ), $params );
		$new  = array();
		foreach ( $rows as $r ) {
			$okey  = $this->objectKey( $type, (int) $r['object_id'] );
			$table = (string) $r['t'];
			if ( 'nf_rows' === $table ) {
				if ( 0 === (int) $r['position'] ) {
					$new[ $table ][ $okey ][ (int) $r['field_id'] ][] = array(
						'row_id'    => (int) $r['row_id'],
						'row_order' => (int) $r['value'],
					);
				}
				continue;
			}
			$new[ $table ][ $okey ][ (int) $r['field_id'] ][] = array(
				'row_id'   => (int) $r['row_id'],
				'position' => (int) $r['position'],
				'value'    => $r['value'],
			);
		}
		foreach ( $new as $table => $by_object ) {
			foreach ( $by_object as $okey => $by_field ) {
				foreach ( $by_field as $field_id => $list ) {
					if ( 'nf_rows' === $table ) {
						usort( $list, static fn( array $a, array $b ): int => array( $a['row_order'], $a['row_id'] ) <=> array( $b['row_order'], $b['row_id'] ) );
					} else {
						usort( $list, static fn( array $a, array $b ): int => array( $a['row_id'], $a['position'] ) <=> array( $b['row_id'], $b['position'] ) );
					}
					$this->raw[ $table ][ $okey ][ $field_id ] = $list;
				}
			}
		}
		$prefix = $this->db->table( 'nf_fields' ) . '|' . $type->value . '|';
		foreach ( $todo as $id ) {
			$this->primed[ $this->objectKey( $type, $id ) ] = true;

			$fields = array();
			foreach ( $this->raw as $by_object ) {
				foreach ( array_keys( $by_object[ $this->objectKey( $type, $id ) ] ?? array() ) as $field_id ) {
					$fields[ $this->topLevelOf( (int) $field_id ) ] = true;
				}
			}
			$this->present[ $prefix . $id ] = $fields;
		}
	}

	/**
	 * Hold objects that are known to have nothing stored, as primeMany() would, without a query.
	 *
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @return void
	 */
	public function primeEmpty( ObjectType $type, array $ids ): void {
		foreach ( $ids as $id ) {
			$okey = $this->objectKey( $type, $id );
			if ( ! isset( $this->primed[ $okey ] ) ) {
				$this->primed[ $okey ]  = true;
				$this->present[ $okey ] = array();
			}
		}
	}

	/**
	 * Whether primeMany() holds an object.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return bool
	 */
	public function isPrimed( ObjectType $type, int $id ): bool {
		return isset( $this->primed[ $this->objectKey( $type, $id ) ] );
	}

	/**
	 * Drop one object from the primed rows.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return void
	 */
	private function unprime( ObjectType $type, int $id ): void {
		$okey = $this->objectKey( $type, $id );
		if ( ! isset( $this->primed[ $okey ] ) ) {
			return;
		}
		unset( $this->primed[ $okey ] );
		foreach ( array_keys( $this->raw ) as $table ) {
			unset( $this->raw[ $table ][ $okey ] );
		}
	}

	/**
	 * Key of an object in the primed rows.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return string
	 */
	private function objectKey( ObjectType $type, int $id ): string {
		return $this->db->table( 'nf_fields' ) . '|' . $type->value . '|' . $id;
	}

	/**
	 * Whether every object is held by primeMany().
	 *
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @return bool
	 */
	private function allPrimed( ObjectType $type, array $ids ): bool {
		if ( array() === $this->primed ) {
			return false;
		}
		foreach ( $ids as $id ) {
			if ( ! isset( $this->primed[ $this->objectKey( $type, (int) $id ) ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Stored values of one field for objects, as rows with object_id, row_id, position and value, ordered by
	 * object, row and position. Served from primeMany() when it holds every object, else one query.
	 *
	 * @param string     $table    Logical value table.
	 * @param ObjectType $type     Object type.
	 * @param int        $field_id Field ID.
	 * @param int[]      $ids      Object IDs.
	 * @param int|null   $row_id   Only this row (0 for top-level values), or every row when null.
	 * @param int|null   $position Only this position, or every position when null.
	 * @return array<int,array<string,mixed>>
	 */
	private function valueRows( string $table, ObjectType $type, int $field_id, array $ids, ?int $row_id = null, ?int $position = null ): array {
		$out = array();
		if ( $this->allPrimed( $type, $ids ) ) {
			foreach ( $ids as $id ) {
				foreach ( $this->raw[ $table ][ $this->objectKey( $type, (int) $id ) ][ $field_id ] ?? array() as $r ) {
					if ( ( null === $row_id || $r['row_id'] === $row_id ) && ( null === $position || $r['position'] === $position ) ) {
						$out[] = array( 'object_id' => (int) $id ) + $r;
					}
				}
			}
			usort( $out, static fn( array $a, array $b ): int => array( $a['object_id'], $a['row_id'], $a['position'] ) <=> array( $b['object_id'], $b['row_id'], $b['position'] ) );
			return $out;
		}
		$sql    = 'SELECT object_id, row_id, position, value FROM ' . $this->db->table( $table ) . ' WHERE object_type = ? AND field_id = ? AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '?' ) ) . ')';
		$params = array_merge( array( $type->value, $field_id ), array_values( $ids ) );
		if ( null !== $row_id ) {
			array_push( $params, $row_id );
			$sql .= ' AND row_id = ?';
		}
		if ( null !== $position ) {
			array_push( $params, $position );
			$sql .= ' AND position = ?';
		}
		return $this->db->select( $sql . ' ORDER BY object_id, row_id, position', $params );
	}

	/**
	 * Top-level Series row IDs of one field for objects, as rows with object_id and row_id, ordered by object and
	 * `row_order`. Served from primeMany() when it holds every object, else one query.
	 *
	 * @param ObjectType $type     Object type.
	 * @param int        $field_id Series field ID.
	 * @param int[]      $ids      Object IDs.
	 * @return array<int,array<string,mixed>>
	 */
	private function seriesRowIds( ObjectType $type, int $field_id, array $ids ): array {
		if ( $this->allPrimed( $type, $ids ) ) {
			$out = array();
			foreach ( $ids as $id ) {
				foreach ( $this->raw['nf_rows'][ $this->objectKey( $type, (int) $id ) ][ $field_id ] ?? array() as $r ) {
					$out[] = array(
						'object_id' => (int) $id,
						'row_id'    => $r['row_id'],
					);
				}
			}
			return $out;
		}
		return $this->db->select(
			'SELECT object_id, row_id FROM ' . $this->db->table( 'nf_rows' ) . ' WHERE object_type = ? AND field_id = ? AND parent_row_id = 0 AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '?' ) ) . ') ORDER BY object_id, row_order',
			array_merge( array( $type->value, $field_id ), array_values( $ids ) )
		);
	}

	/**
	 * Most objects kept in the topLevelWithValues() memo.
	 */
	private const PRESENT_CAP = 5000;

	/**
	 * Memo of topLevelWithValues(), per table prefix, object type and ID; dropped for an object when it changes.
	 *
	 * @var array<string,array<int,true>>
	 */
	private array $present = array();

	/**
	 * The top-level ancestor of a field.
	 *
	 * @param int $fieldId Field ID.
	 * @return int
	 */
	private function topLevelOf( int $fieldId ): int {
		$rows = FieldMap::rows( $this->db );
		for ( $i = 0; $i < 32; $i++ ) {
			$parent = (int) ( $rows[ $fieldId ]['parent_id'] ?? 0 );
			if ( $parent < 1 ) {
				break;
			}
			$fieldId = $parent;
		}
		return $fieldId;
	}

	/**
	 * Tell listeners (the loader's value cache) that an object's stored values changed.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return void
	 */
	private function changed( ObjectType $type, int $id ): void {
		unset( $this->present[ $this->db->table( 'nf_fields' ) . '|' . $type->value . '|' . $id ] );
		$this->unprime( $type, $id );
		do_action( 'nf/store/changed', $type->value, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Look up a field that stores values directly.
	 *
	 * @param string $key Field key.
	 * @return FieldDef
	 * @throws \InvalidArgumentException When unknown or not a value field.
	 */
	private function valueField( string $key ): FieldDef {
		$def = $this->fields->byKey( $key );
		if ( null === $def || ( ! $def->table->hasValues() && DataTable::None !== $def->table ) ) {
			throw new \InvalidArgumentException( 'Not a value field: ' . sanitize_key( $key ) );
		}
		return $def;
	}

	/**
	 * Look up a Series field.
	 *
	 * @param string $key Field key.
	 * @return FieldDef
	 * @throws \InvalidArgumentException When unknown or not a Series.
	 */
	private function rowsField( string $key ): FieldDef {
		$def = $this->fields->byKey( $key );
		if ( null === $def || DataTable::Rows !== $def->table ) {
			throw new \InvalidArgumentException( 'Not a Series field: ' . sanitize_key( $key ) );
		}
		return $def;
	}

	/**
	 * Read a group-like field (group, link, Google Map): its children keyed by name, stored on row 0 of the parent.
	 *
	 * @param FieldDef   $def  Parent field (data table `none`).
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return array<string,mixed>
	 */
	private function readGroup( FieldDef $def, ObjectType $type, int $id ): array {
		$out = array();
		foreach ( $this->fields->children( $def->id ) as $child ) {
			if ( DataTable::None === $child->table ) {
				$out[ $child->name ] = $this->readGroup( $child, $type, $id );
				continue;
			}
			$vals                = $this->readValues( $child, $type, $id, 0 );
			$out[ $child->name ] = $child->multi ? $vals : ( $vals[0] ?? null );
		}
		return $out;
	}

	/**
	 * Write a top-level composite (group, link, Google Map) and drop its saved-empty marker.
	 *
	 * @param FieldDef   $def   Composite field.
	 * @param ObjectType $type  Object type.
	 * @param int        $id    Object ID.
	 * @param mixed      $value Children by name, or null to clear.
	 * @return void
	 */
	private function writeComposite( FieldDef $def, ObjectType $type, int $id, mixed $value ): void {
		unset( $this->savedEmpty[ self::memoKey( $type, $id, $def ) ] );
		if ( $this->hasOffType( $def ) ) {
			$this->db->execute(
				'DELETE FROM ' . $this->db->table( 'nf_json' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND row_id = 0',
				array( $type->value, $id, $def->id )
			);
		}
		$this->writeGroup( $def, $type, $id, $value );
	}

	/**
	 * Replace a group-like field. Children missing from $value (or a null value) are removed.
	 *
	 * @param FieldDef   $def   Parent field (data table `none`).
	 * @param ObjectType $type  Object type.
	 * @param int        $id    Object ID.
	 * @param mixed      $value Array keyed by child name, or null.
	 * @return void
	 */
	private function writeGroup( FieldDef $def, ObjectType $type, int $id, mixed $value ): void {
		$map = is_array( $value ) ? $value : array();
		foreach ( $this->fields->children( $def->id ) as $child ) {
			$part = $map[ $child->name ] ?? null;
			if ( DataTable::None === $child->table ) {
				$this->writeGroup( $child, $type, $id, $part );
			} else {
				$this->writeValues( $child, $type, $id, 0, $part );
			}
		}
	}

	/**
	 * Read values for (object, field, row) in position order.
	 *
	 * @param FieldDef   $def    Field.
	 * @param ObjectType $type   Object type.
	 * @param int        $id     Object ID.
	 * @param int        $row_id Row ID, 0 outside a Series.
	 * @return array<int,mixed>
	 */
	private function readValues( FieldDef $def, ObjectType $type, int $id, int $row_id ): array {
		$rows = $this->valueRows( $def->table->table(), $type, $def->id, array( $id ), $row_id );
		if ( DataTable::Str === $def->table ) {
			$rows = $this->withSpill( $def, $type, $id, $row_id, $rows );
		}
		if ( array() === $rows && $this->hasOffType( $def ) ) {
			$json = $this->valueRows( 'nf_json', $type, $def->id, array( $id ), $row_id, 0 );
			if ( array() === $json ) {
				$this->savedEmpty[ self::memoKey( $type, $id, $def ) ] = false;
				return array();
			}
			$value = DataTable::Json->fromDb( $json[0]['value'] );
			if ( null === $value || ( array() === $value && 0 === $row_id ) ) {
				$this->savedEmpty[ self::memoKey( $type, $id, $def ) ] = null === $value ? true : 'list';
				return array();
			}
			return array( $value );
		}
		return array_map( fn( array $r ): mixed => $def->table->fromDb( $r['value'] ), $rows );
	}

	/**
	 * Series field IDs that have been saved with no rows, from the option.
	 *
	 * @return array<int,true>
	 */
	private function emptyRowIds(): array {
		if ( null === $this->emptyRows ) {
			$ids             = get_option( self::EMPTY_ROWS_OPTION, array() );
			$this->emptyRows = array_fill_keys( array_map( 'intval', is_array( $ids ) ? $ids : array() ), true );
		}
		return $this->emptyRows;
	}

	/**
	 * Record that a Series has been saved with no rows.
	 *
	 * @param FieldDef $def Series field.
	 * @return void
	 */
	private function markEmptyRows( FieldDef $def ): void {
		if ( isset( $this->emptyRowIds()[ $def->id ] ) ) {
			return;
		}
		$this->emptyRows[ $def->id ] = true;
		update_option( self::EMPTY_ROWS_OPTION, array_keys( (array) $this->emptyRows ), true );
	}

	/**
	 * Field IDs that have held an off-type value: an array in a scalar field (an importer that writes arrays
	 * into an ACF text field). Only these fields pay for the nf_json lookup on an empty read.
	 *
	 * @return array<int,true>
	 */
	private function offTypeIds(): array {
		if ( null === $this->offType ) {
			$ids           = get_option( self::OFF_TYPE_OPTION, array() );
			$this->offType = array_fill_keys( array_map( 'intval', is_array( $ids ) ? $ids : array() ), true );
		}
		return $this->offType;
	}

	/**
	 * Whether a scalar field may have values in nf_json.
	 *
	 * @param FieldDef $def Field.
	 * @return bool
	 */
	private function hasOffType( FieldDef $def ): bool {
		return DataTable::Json !== $def->table && isset( $this->offTypeIds()[ $def->id ] );
	}

	/**
	 * Whether a value cannot go into the field's typed table and is kept in nf_json instead, as ACF returns it.
	 *
	 * @param FieldDef $def   Field.
	 * @param mixed    $value Value.
	 * @return bool
	 */
	private static function isOffType( FieldDef $def, mixed $value ): bool {
		return ! $def->multi && DataTable::Json !== $def->table && $def->table->hasValues() && ( is_array( $value ) || is_object( $value ) );
	}

	/**
	 * Whether a single-valued field may hold an array somewhere. Otherwise its rows in nf_json all stand for `''`, so
	 * a query can read them as that.
	 *
	 * @param BackendInterface $db      Backend.
	 * @param int              $fieldId Field ID.
	 * @return bool
	 */
	public static function holdsArrays( BackendInterface $db, int $fieldId ): bool {
		return in_array( $fieldId, self::arrayIds( $db ), true );
	}

	/**
	 * Field IDs of ARRAYS_OPTION, found in the tables the first time.
	 *
	 * @param BackendInterface $db Backend.
	 * @return int[]
	 */
	private static function arrayIds( BackendInterface $db ): array {
		$ids = get_option( self::ARRAYS_OPTION );
		if ( ! is_array( $ids ) ) {
			$ids = array();
			$off = get_option( self::OFF_TYPE_OPTION, array() );
			foreach ( is_array( $off ) ? $off : array() as $id ) {
				$rows = $db->select(
					'SELECT value FROM ' . $db->table( 'nf_json' ) . ' WHERE field_id = ? AND row_id = 0 AND value <> ? LIMIT 1',
					array( (int) $id, 'null' )
				);
				if ( array() !== $rows ) {
					$ids[] = (int) $id;
				}
			}
			update_option( self::ARRAYS_OPTION, $ids, true );
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Record that a field holds an off-type value.
	 *
	 * @param FieldDef $def    Field.
	 * @param bool     $arrays Whether it is an array, not `''`.
	 * @return void
	 */
	private function markOffType( FieldDef $def, bool $arrays = false ): void {
		if ( $arrays && ! self::holdsArrays( $this->db, $def->id ) ) {
			update_option( self::ARRAYS_OPTION, array_merge( self::arrayIds( $this->db ), array( $def->id ) ), true );
		}
		if ( isset( $this->offTypeIds()[ $def->id ] ) ) {
			return;
		}
		$this->offType[ $def->id ] = true;
		update_option( self::OFF_TYPE_OPTION, array_keys( (array) $this->offType ), true );
	}

	/**
	 * Replace 191-char prefixes with the full value from nf_text.
	 *
	 * @param FieldDef                       $def    Field.
	 * @param ObjectType                     $type   Object type.
	 * @param int                            $id     Object ID.
	 * @param int                            $row_id Row ID.
	 * @param array<int,array<string,mixed>> $rows   nf_str rows in position order.
	 * @return array<int,array<string,mixed>>
	 */
	private function withSpill( FieldDef $def, ObjectType $type, int $id, int $row_id, array $rows ): array {
		$long = false;
		foreach ( $rows as $r ) {
			if ( mb_strlen( (string) $r['value'] ) >= self::STR_MAX ) {
				$long = true;
				break;
			}
		}
		if ( ! $long ) {
			return $rows;
		}
		$full = $this->valueRows( 'nf_text', $type, $def->id, array( $id ), $row_id );
		$by   = array();
		foreach ( $full as $f ) {
			$by[ (int) $f['position'] ] = $f['value'];
		}
		foreach ( $rows as $i => $r ) {
			if ( isset( $by[ $i ] ) ) {
				$rows[ $i ]['value'] = $by[ $i ];
			}
		}
		return $rows;
	}

	/**
	 * Replace values for (object, field, row).
	 *
	 * @param FieldDef   $def    Field.
	 * @param ObjectType $type   Object type.
	 * @param int        $id     Object ID.
	 * @param int        $row_id Row ID.
	 * @param mixed      $value  Scalar or list.
	 * @return void
	 */
	private function writeValues( FieldDef $def, ObjectType $type, int $id, int $row_id, mixed $value ): void {
		$this->deleteValues( $def, $type, $id, $row_id );
		unset( $this->savedEmpty[ self::memoKey( $type, $id, $def ) ] );
		if ( self::isOffType( $def, $value ) ) {
			$this->markOffType( $def, true );
			$this->db->execute(
				'INSERT INTO ' . $this->db->table( 'nf_json' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, ?, 0, ?)',
				array( $type->value, $id, $def->id, $row_id, DataTable::Json->toDb( $value ) )
			);
			return;
		}
		$list = $def->multi ? ( is_array( $value ) ? array_values( $value ) : ( null === $value ? array() : array( $value ) ) ) : ( null === $value ? array() : array( $value ) );
		$t    = $this->db->table( $def->table->table() );
		foreach ( $list as $pos => $v ) {
			$db_value = $def->table->toDb( $v, true );
			if ( DataTable::Str === $def->table && mb_strlen( (string) $db_value ) > self::STR_MAX ) {
				$this->db->execute(
					'INSERT INTO ' . $this->db->table( 'nf_text' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, ?, ?, ?)',
					array( $type->value, $id, $def->id, $row_id, $pos, (string) $db_value )
				);
				$db_value = mb_substr( (string) $db_value, 0, self::STR_MAX );
			}
			$this->db->execute(
				'INSERT INTO ' . $t . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, ?, ?, ?)',
				array( $type->value, $id, $def->id, $row_id, $pos, $db_value )
			);
		}
	}

	/**
	 * Delete values for (object, field, row).
	 *
	 * @param FieldDef   $def    Field.
	 * @param ObjectType $type   Object type.
	 * @param int        $id     Object ID.
	 * @param int        $row_id Row ID.
	 * @return void
	 */
	private function deleteValues( FieldDef $def, ObjectType $type, int $id, int $row_id ): void {
		unset( $this->savedEmpty[ self::memoKey( $type, $id, $def ) ] );
		$this->db->execute(
			'DELETE FROM ' . $this->db->table( $def->table->table() ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND row_id = ?',
			array( $type->value, $id, $def->id, $row_id )
		);
		if ( DataTable::Str === $def->table ) {
			$this->db->execute(
				'DELETE FROM ' . $this->db->table( 'nf_text' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND row_id = ?',
				array( $type->value, $id, $def->id, $row_id )
			);
		}
		if ( $this->hasOffType( $def ) ) {
			$this->db->execute(
				'DELETE FROM ' . $this->db->table( 'nf_json' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND row_id = ?',
				array( $type->value, $id, $def->id, $row_id )
			);
		}
	}

	/**
	 * Delete all rows of a Series and their values.
	 *
	 * @param FieldDef   $def  Series field.
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return void
	 */
	private function deleteRows( FieldDef $def, ObjectType $type, int $id ): void {
		if ( isset( $this->emptyRowIds()[ $def->id ] ) ) {
			$this->db->execute(
				'DELETE FROM ' . $this->db->table( 'nf_json' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND row_id = 0',
				array( $type->value, $id, $def->id )
			);
		}
		unset( $this->savedEmpty[ self::memoKey( $type, $id, $def ) ] );
		$rows = $this->db->select(
			'SELECT row_id FROM ' . $this->db->table( 'nf_rows' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ?',
			array( $type->value, $id, $def->id )
		);
		if ( array() === $rows ) {
			return;
		}
		$ids   = array_map( static fn( array $r ): int => (int) $r['row_id'], $rows );
		$marks = implode( ', ', array_fill( 0, count( $ids ), '?' ) );
		$seen  = array();
		foreach ( $this->fields->children( $def->id ) as $sub ) {
			if ( $sub->table->hasValues() && ! isset( $seen[ $sub->table->value ] ) ) {
				$seen[ $sub->table->value ] = true;
				$this->db->execute(
					'DELETE FROM ' . $this->db->table( $sub->table->table() ) . ' WHERE object_type = ? AND object_id = ? AND row_id IN (' . $marks . ')',
					array_merge( array( $type->value, $id ), $ids )
				);
				if ( DataTable::Str === $sub->table && ! isset( $seen['text'] ) ) {
					$seen['text'] = true;
					$this->db->execute(
						'DELETE FROM ' . $this->db->table( 'nf_text' ) . ' WHERE object_type = ? AND object_id = ? AND row_id IN (' . $marks . ')',
						array_merge( array( $type->value, $id ), $ids )
					);
				}
			}
		}
		foreach ( $this->fields->children( $def->id ) as $sub ) {
			if ( $this->hasOffType( $sub ) && ! isset( $seen['json'] ) ) {
				$seen['json'] = true;
				$this->db->execute(
					'DELETE FROM ' . $this->db->table( 'nf_json' ) . ' WHERE object_type = ? AND object_id = ? AND row_id IN (' . $marks . ')',
					array_merge( array( $type->value, $id ), $ids )
				);
			}
		}
		$this->db->execute(
			'DELETE FROM ' . $this->db->table( 'nf_rows' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ?',
			array( $type->value, $id, $def->id )
		);
	}
}

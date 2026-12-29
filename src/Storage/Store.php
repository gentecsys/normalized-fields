<?php
/**
 * Read/write store for scalar, multi-valued and Series fields.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Storage;

use NFields\Backend\BackendInterface;
use NFields\Backend\Pgsql\PgsqlUnavailableException;
use NFields\Outbox\OutboxStore;

defined( 'ABSPATH' ) || exit;

/**
 * Typed-table store (design: "Storage by field type"). Pivot sync is added by the pivot WPs.
 * Series rows are one level deep here; nested Series are a later WP.
 */
final class Store {

	/**
	 * Longest value kept whole in nfields_str; longer values keep this prefix there and the full value in nfields_text.
	 */
	private const STR_MAX = 191;

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db     Backend.
	 * @param FieldMap         $fields Field map.
	 * @param RowSorter|null   $sorter Series row sorter.
	 * @param OutboxStore|null $outbox Outbox for PostgreSQL outages; created on first use when null.
	 */
	public function __construct( private BackendInterface $db, private FieldMap $fields, private ?RowSorter $sorter = null, private ?OutboxStore $outbox = null ) {}

	/**
	 * Option listing the field IDs that have held an off-type value (see offTypeIds()).
	 */
	public const OFF_TYPE_OPTION = 'nfields_offtype_fields';

	/**
	 * Memo of the option, keyed by field ID.
	 *
	 * @var array<int,true>|null
	 */
	private ?array $offType = null;

	/**
	 * Option listing the fields of OFF_TYPE_OPTION that have held an array, not only `''` (see holdsArrays()).
	 */
	public const ARRAYS_OPTION = 'nfields_array_fields';

	/**
	 * Option listing the Series field IDs that have been saved with no rows (see hasEmptyRows()).
	 */
	public const EMPTY_ROWS_OPTION = 'nfields_empty_series_fields';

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
		if ( 1 === count( $ids ) && DataTable::None !== $def->table && isset( $this->primed[ $this->objectKey( $type, $ids[0] ) ] ) ) {
			$found = false;
			$value = $this->held( $def, $type, $ids[0], $found );
			if ( $found ) {
				return array( $ids[0] => $value );
			}
		}
		return $this->readMany( $def, $type, $ids );
	}

	/**
	 * A top-level value of one object primeMany() holds: the short way for a page of a single post.
	 *
	 * @param FieldDef   $def   Value field.
	 * @param ObjectType $type  Object type.
	 * @param int        $id    Object ID.
	 * @param bool       $found Set to true when the value is settled here; long text and values kept in nfields_json are not.
	 * @return mixed
	 */
	private function held( FieldDef $def, ObjectType $type, int $id, bool &$found ): mixed {
		$out  = array();
		$text = DataTable::Str === $def->table;
		foreach ( $this->raw[ $def->table->table() ][ $this->objectKey( $type, $id ) ][ $def->id ] ?? array() as $r ) {
			if ( 0 !== $r['row_id'] ) {
				continue;
			}
			if ( $text && mb_strlen( (string) $r['value'] ) >= self::STR_MAX ) {
				return null;
			}
			$out[] = $def->table->fromDb( $r['value'] );
		}
		$found = array() !== $out || ! $this->hasOffType( $def );
		return $def->multi ? $out : ( $out[0] ?? null );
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
				$json = $this->valueRows( 'nfields_json', $type, $def->id, $missing, 0, 0 );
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
	 * Replace 191-char prefixes with the full value from nfields_text, for many objects at once.
	 *
	 * @param FieldDef                       $def  Field.
	 * @param ObjectType                     $type Object type.
	 * @param array<int,array<string,mixed>> $rows nfields_str rows ordered by object and position.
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
		$full = $this->valueRows( 'nfields_text', $type, $def->id, array_keys( $long ), 0 );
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
		$this->write(
			$type,
			$id,
			function () use ( $def, $type, $id, $value ): void {
				if ( DataTable::None === $def->table ) {
					$this->writeComposite( $def, $type, $id, $value );
					return;
				}
				$this->writeValues( $def, $type, $id, $value );
			}
		);
	}

	/**
	 * Record that a field was saved empty (ACF keeps `''` or `array()` and its reference): no typed value, but the
	 * field counts as saved. The marker is a JSON `null` (or `[]` for `array()`) row in nfields_json, so it needs no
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
		$this->write(
			$type,
			$id,
			function () use ( $def, $type, $id, $asArray ): void {
				$this->markOffType( $def, $asArray && ! $def->multi );
				$marker = array( DataTable::Json->toDb( $asArray ? array() : null ) );
				if ( DataTable::None === $def->table ) {
					$this->writeComposite( $def, $type, $id, null, $marker );
				} else {
					$this->replaceValues( $def, $type, $id, array(), $marker );
				}
			}
		);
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
				$this->savedEmpty[ $memo ] = array() !== $this->valueRows( 'nfields_json', $type, $def->id, array( $id ), 0 );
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
			$this->savedEmpty[ $memo ] = array() !== $this->valueRows( 'nfields_json', $type, $def->id, array( $id ), 0 );
		}
		return false !== $this->savedEmpty[ $memo ];
	}

	/**
	 * Forget the saved-empty memo (switch_blog, or a flush).
	 *
	 * @return void
	 */
	public function forgetSavedEmpty(): void {
		$this->sendPostponed();
		$this->savedEmpty = array();
		$this->present    = array();
		$this->primed     = array();
		$this->kept       = array();
		$this->raw        = array();
		$this->offType    = null;
		$this->emptyRows  = null;
		ValueCache::forget();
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
		if ( DataTable::Rows === $def->table ) {
			$this->db->transaction( fn() => $this->deleteRows( $def, $type, $id ) );
			$this->changed( $type, $id );
			return;
		}
		$this->write(
			$type,
			$id,
			function () use ( $def, $type, $id ): void {
				if ( DataTable::None === $def->table ) {
					$this->writeComposite( $def, $type, $id, null );
				} else {
					$this->replaceValues( $def, $type, $id, array(), array() );
				}
			}
		);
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
		$subs  = $this->fields->children( $def->id );
		if ( array() !== $owner ) {
			foreach ( $subs as $sub ) {
				foreach ( $this->readSubValuesMany( $sub, $type, $ids, $owner ) as $row_id => $vals ) {
					$cells[ $row_id ][ $sub->name ] = $vals;
				}
			}
		}
		$rule = $this->sorter?->rule( $key );
		foreach ( $rowRows as $r ) {
			$row_id = (int) $r['row_id'];
			$row    = array();
			foreach ( $subs as $sub ) {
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
				foreach ( $this->valueRows( 'nfields_text', $type, $sub->id, $ids ) as $f ) {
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
			foreach ( $this->valueRows( 'nfields_json', $type, $sub->id, $ids, null, 0 ) as $j ) {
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
		$this->trust( $type, $id );
		$def    = $this->rowsField( $key );
		$ids    = $this->db->select(
			'SELECT row_id FROM ' . $this->db->table( 'nfields_rows' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND parent_row_id = 0 ORDER BY row_order',
			array( $type->value, $id, $def->id )
		);
		$rows   = $this->readRows( $type, $id, $key );
		$rowIds = array_map( static fn( array $r ): int => (int) $r['row_id'], $ids );
		$tagged = array();
		foreach ( $rows as $i => $row ) {
			$row['__nfields_row_id'] = $rowIds[ $i ];
			$tagged[]                = $row;
		}
		$sorted = $this->sorter->sort( $tagged, $rule->withMode( RowSortRule::MANUAL ), $key, $id );
		$order  = array();
		foreach ( $sorted as $row ) {
			if ( isset( $row['__nfields_row_id'] ) ) {
				$order[] = (int) $row['__nfields_row_id'];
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
			'UPDATE ' . $this->db->table( 'nfields_rows' ) . ' SET row_order = ' . $case . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND parent_row_id = 0 AND row_id IN (' . $marks . ')',
			array_merge( $args, array( $type->value, $id, $def->id ), $order )
		);
		/**
		 * Fires after rows were re-sorted and stored.
		 *
		 * @param array{key:string} $field Field info.
		 * @param int               $id    Object ID.
		 * @param int[]             $order New row_id order.
		 */
		do_action( 'nfields/repeater/sorted', array( 'key' => $key ), $id, $order ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
		$values = array();
		foreach ( array_values( $rows ) as $order => $row ) {
			$values[ $order ] = array();
			foreach ( $row as $name => $value ) {
				if ( ! isset( $byName[ $name ] ) ) {
					throw new \InvalidArgumentException( 'Unknown Series sub-field: ' . sanitize_key( (string) $name ) );
				}
				if ( self::isOffType( $byName[ $name ], $value ) ) {
					$this->markOffType( $byName[ $name ], true );
				}
				unset( $this->savedEmpty[ self::memoKey( $type, $id, $byName[ $name ] ) ] );
				foreach ( self::stored( $byName[ $name ], $value ) as $table => $list ) {
					foreach ( $list as $position => $db_value ) {
						$values[ $order ][ $table ][] = array( $byName[ $name ]->id, $position, $db_value );
					}
				}
			}
		}
		if ( $this->holdsRows( $def, $type, $id, $values ) ) {
			return; // Nothing changed.
		}
		$row_ids = array();
		$earlier = $this->grouped( $type, $id ) ? $this->postponed : array();
		$this->db->transaction(
			function () use ( $def, $type, $id, $values, $earlier, &$row_ids ): void {
				foreach ( $this->merged( $type, $id, $earlier ) as $statement ) {
					$this->db->execute( ...$statement );
				}
				$this->deleteRows( $def, $type, $id );
				if ( array() === $values ) {
					// Saved with no rows: a marker, so reads tell it from a Series never saved.
					$this->markEmptyRows( $def );
					$this->insert( 'nfields_json', self::VALUE_COLUMNS, array( array( $type->value, $id, $def->id, 0, 0, DataTable::Json->toDb( null ) ) ) );
					$this->savedEmpty[ self::memoKey( $type, $id, $def ) ] = true;
					return;
				}
				$list = array();
				foreach ( array_keys( $values ) as $order ) {
					$list[] = array( $type->value, $id, $def->id, 0, $order );
				}
				$this->insert( 'nfields_rows', array( 'object_type', 'object_id', 'field_id', 'parent_row_id', 'row_order' ), $list );
				$row_ids = $this->db->select(
					'SELECT row_id FROM ' . $this->db->table( 'nfields_rows' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND parent_row_id = 0 ORDER BY row_order, row_id',
					array( $type->value, $id, $def->id )
				);
				$row_ids = array_map( static fn( array $r ): int => (int) $r['row_id'], $row_ids );
				if ( count( $row_ids ) !== count( $values ) ) {
					throw new \RuntimeException( 'Another request saved the same Series.' );
				}
				$inserts = array();
				foreach ( $values as $order => $tables ) {
					foreach ( $tables as $table => $cells ) {
						foreach ( $cells as list( $field_id, $position, $db_value ) ) {
							$inserts[ $table ][] = array( $type->value, $id, $field_id, $row_ids[ $order ], $position, $db_value );
						}
					}
				}
				foreach ( $inserts as $table => $cells ) {
					$this->insert( $table, self::VALUE_COLUMNS, $cells );
				}
			}
		);
		$this->postponed = array_diff_key( $this->postponed, $earlier );
		$this->changed( $type, $id, $this->holdRows( $def, $type, $id, $values, $row_ids ) );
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
		$statements       = array();
		foreach ( DataTable::cases() as $t ) {
			if ( $t->hasValues() ) {
				$statements[] = array( 'DELETE FROM ' . $this->db->table( $t->table() ) . ' WHERE object_type = ? AND object_id = ?', array( $type->value, $id ) );
			}
		}
		$statements[] = array( 'DELETE FROM ' . $this->db->table( 'nfields_rows' ) . ' WHERE object_type = ? AND object_id = ?', array( $type->value, $id ) );
		if ( ! $this->apply( $type, $id, $statements ) ) {
			$this->forgetObject( $type, $id );
			return;
		}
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
		$memo = $this->db->table( 'nfields_fields' ) . '|' . $type->value . '|' . $id;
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
		$tables[] = 'nfields_rows';
		foreach ( $tables as $table ) {
			$parts[] = 'SELECT object_id, field_id FROM ' . $this->db->table( $table ) . ' WHERE object_type = ? AND object_id IN (' . $in . ')';
			array_push( $params, $type->value, ...$ids );
		}
		$this->sendPostponed();
		$out = array_fill_keys( $ids, array() );
		foreach ( $this->db->select( implode( ' UNION ', $parts ), $params ) as $row ) {
			$out[ (int) $row['object_id'] ][ $this->topLevelOf( (int) $row['field_id'] ) ] = true;
		}
		$prefix = $this->db->table( 'nfields_fields' ) . '|' . $type->value . '|';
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
	 * Primed objects that came from the persistent object cache.
	 *
	 * @var array<string,true>
	 */
	private array $kept = array();

	/**
	 * Objects whose stored values primeMany() holds, by "table prefix|type|id".
	 *
	 * @var array<string,true>
	 */
	private array $primed = array();

	/**
	 * Stored rows held by primeMany(): logical table, then "table prefix|type|id", then field ID, rows in
	 * (row_id, position) order. For `nfields_rows`, each entry is array( row_id, row_order ) in row order, parent 0 only.
	 *
	 * @var array<string,array<string,array<int,array<int,array<string,int|string>>>>>
	 */
	private array $raw = array();

	/**
	 * Load every stored value, Series row and saved-empty marker of many objects in one query (one UNION ALL over
	 * the typed tables and `nfields_rows`). Later reads of those objects through get(), getMany(), getRows() and
	 * getRowsMany() answer from memory, with the same values as before. A write to an object drops it again.
	 *
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @param bool       $cached Take what the persistent object cache has; false to read the database.
	 * @return void
	 */
	public function primeMany( ObjectType $type, array $ids, bool $cached = true ): void {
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
			$this->sendPostponed();
			$this->primed = array();
			$this->raw    = array();
			$this->kept   = array();
		}
		if ( $cached ) {
			$todo = $this->primeFromCache( $type, $todo );
			if ( array() === $todo ) {
				return;
			}
		}
		$in      = implode( ', ', array_fill( 0, count( $todo ), '?' ) );
		$parts   = array();
		$params  = array();
		$dialect = $this->db->dialect();
		// One text column for every branch, cast explicitly (portable; the strings match what each table returns).
		$used = $this->usedTables();
		foreach ( DataTable::cases() as $t ) {
			if ( $t->hasValues() && isset( $used[ $t->value ] ) ) {
				$value   = DataTable::Text === $t ? 'value' : $dialect->cast( 'value', 'str' );
				$parts[] = 'SELECT \'' . $t->table() . '\' AS t, object_id, field_id, row_id, position, ' . $value . ' AS value FROM ' . $this->db->table( $t->table() ) . ' WHERE object_type = ? AND object_id IN (' . $in . ')';
				array_push( $params, $type->value, ...$todo );
			}
		}
		if ( isset( $used[ DataTable::Rows->value ] ) ) {
			$parts[] = 'SELECT \'nfields_rows\' AS t, object_id, field_id, row_id, parent_row_id AS position, ' . $dialect->cast( 'row_order', 'str' ) . ' AS value FROM ' . $this->db->table( 'nfields_rows' ) . ' WHERE object_type = ? AND object_id IN (' . $in . ')';
			array_push( $params, $type->value, ...$todo );
		}
		$rows = array() === $parts ? array() : $this->db->select( implode( ' UNION ALL ', $parts ), $params );
		if ( ! isset( $used[ DataTable::Text->value ] ) ) {
			array_push( $rows, ...$this->longText( $type, $rows ) );
		}
		$prefix = $this->objectPrefix( $type );
		$new    = array();
		foreach ( $rows as $r ) {
			$okey  = $prefix . (int) $r['object_id'];
			$table = (string) $r['t'];
			if ( 'nfields_rows' === $table ) {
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
					if ( 1 === count( $list ) ) {
						$this->raw[ $table ][ $okey ][ $field_id ] = $list;
						continue;
					}
					if ( 'nfields_rows' === $table ) {
						usort( $list, static fn( array $a, array $b ): int => array( $a['row_order'], $a['row_id'] ) <=> array( $b['row_order'], $b['row_id'] ) );
					} else {
						usort( $list, static fn( array $a, array $b ): int => array( $a['row_id'], $a['position'] ) <=> array( $b['row_id'], $b['position'] ) );
					}
					$this->raw[ $table ][ $okey ][ $field_id ] = $list;
				}
			}
		}
		foreach ( $todo as $id ) {
			$okey                   = $prefix . $id;
			$this->primed[ $okey ]  = true;
			$this->present[ $okey ] = $this->heldFields( $okey );
			$held                   = array();
			foreach ( $new as $table => $by_object ) {
				if ( isset( $by_object[ $okey ] ) ) {
					$held[ $table ] = $this->raw[ $table ][ $okey ];
				}
			}
			ValueCache::keepValues( $this->db, $type, $id, $held );
		}
	}

	/**
	 * Hold the objects the persistent object cache has.
	 *
	 * @param ObjectType $type Object type.
	 * @param int[]      $ids  Object IDs.
	 * @return int[] The other objects.
	 */
	private function primeFromCache( ObjectType $type, array $ids ): array {
		$found  = ValueCache::values( $this->db, $type, $ids );
		$prefix = $this->objectPrefix( $type );
		foreach ( $found as $id => $tables ) {
			$okey = $prefix . $id;
			foreach ( $tables as $table => $by_field ) {
				$this->raw[ $table ][ $okey ] = $by_field;
			}
			$this->primed[ $okey ]  = true;
			$this->kept[ $okey ]    = true;
			$this->present[ $okey ] = $this->heldFields( $okey );
		}
		return array_values( array_filter( $ids, static fn( int $id ): bool => ! isset( $found[ $id ] ) ) );
	}

	/**
	 * Before a write compares with what an object holds: read it from the database when it came from the cache.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return void
	 */
	private function trust( ObjectType $type, int $id ): void {
		if ( isset( $this->kept[ $this->objectKey( $type, $id ) ] ) ) {
			$this->refresh( $type, $id );
		}
	}

	/**
	 * The tables a registered field may have rows in, by table value. nfields_text is not listed for the long strings of
	 * nfields_str: longText() reads those when there are any.
	 *
	 * @return array<string,true>
	 */
	private function usedTables(): array {
		$used = array();
		foreach ( FieldMap::rows( $this->db ) as $row ) {
			$used[ (string) $row['data_table'] ] = true;
		}
		if ( ! isset( $used[ DataTable::Json->value ] ) && ( array() !== $this->offTypeIds() || ( isset( $used[ DataTable::Rows->value ] ) && array() !== $this->emptyRowIds() ) ) ) {
			$used[ DataTable::Json->value ] = true;
		}
		return $used;
	}

	/**
	 * The nfields_text rows of the objects with a string too long for nfields_str, shaped as primeMany() reads them.
	 *
	 * @param ObjectType                     $type Object type.
	 * @param array<int,array<string,mixed>> $rows Rows read from the other tables.
	 * @return array<int,array<string,mixed>>
	 */
	private function longText( ObjectType $type, array $rows ): array {
		$ids = array();
		foreach ( $rows as $r ) {
			if ( 'nfields_str' === $r['t'] && mb_strlen( (string) $r['value'] ) >= self::STR_MAX ) {
				$ids[ (int) $r['object_id'] ] = (int) $r['object_id'];
			}
		}
		if ( array() === $ids ) {
			return array();
		}
		return $this->db->select(
			'SELECT \'nfields_text\' AS t, object_id, field_id, row_id, position, value FROM ' . $this->db->table( 'nfields_text' ) . ' WHERE object_type = ? AND object_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '?' ) ) . ')',
			array( $type->value, ...array_values( $ids ) )
		);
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
	 * Forget what one object holds.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return void
	 */
	private function forgetObject( ObjectType $type, int $id ): void {
		if ( $this->grouped( $type, $id ) ) {
			$this->sendPostponed();
		}
		unset( $this->present[ $this->objectKey( $type, $id ) ] );
		$this->unprime( $type, $id );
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
		unset( $this->primed[ $okey ], $this->kept[ $okey ] );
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
		return $this->objectPrefix( $type ) . $id;
	}

	/**
	 * What the keys of a type's objects start with.
	 *
	 * @param ObjectType $type Object type.
	 * @return string
	 */
	private function objectPrefix( ObjectType $type ): string {
		return $this->db->table( 'nfields_fields' ) . '|' . $type->value . '|';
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
		$prefix = $this->objectPrefix( $type );
		foreach ( $ids as $id ) {
			if ( ! isset( $this->primed[ $prefix . (int) $id ] ) ) {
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
			$prefix = $this->objectPrefix( $type );
			$ids    = array_map( 'intval', $ids );
			$sorted = true;
			sort( $ids );
			foreach ( $ids as $id ) {
				$row = 0;
				$pos = -1;
				foreach ( $this->raw[ $table ][ $prefix . $id ][ $field_id ] ?? array() as $r ) {
					if ( ( null === $row_id || $r['row_id'] === $row_id ) && ( null === $position || $r['position'] === $position ) ) {
						$out[]  = array(
							'object_id' => $id,
							'row_id'    => $r['row_id'],
							'position'  => $r['position'],
							'value'     => $r['value'],
						);
						$sorted = $sorted && ( $r['row_id'] > $row || ( $r['row_id'] === $row && $r['position'] > $pos ) );
						$row    = $r['row_id'];
						$pos    = $r['position'];
					}
				}
			}
			if ( ! $sorted ) {
				usort( $out, static fn( array $a, array $b ): int => array( $a['object_id'], $a['row_id'], $a['position'] ) <=> array( $b['object_id'], $b['row_id'], $b['position'] ) );
			}
			return $out;
		}
		$this->sendPostponed();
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
			$out    = array();
			$prefix = $this->objectPrefix( $type );
			foreach ( $ids as $id ) {
				foreach ( $this->raw['nfields_rows'][ $prefix . (int) $id ][ $field_id ] ?? array() as $r ) {
					$out[] = array(
						'object_id' => (int) $id,
						'row_id'    => $r['row_id'],
					);
				}
			}
			return $out;
		}
		$this->sendPostponed();
		return $this->db->select(
			'SELECT object_id, row_id FROM ' . $this->db->table( 'nfields_rows' ) . ' WHERE object_type = ? AND field_id = ? AND parent_row_id = 0 AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '?' ) ) . ') ORDER BY object_id, row_order',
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
	 * @param int                                 $fieldId Field ID.
	 * @param array<int,array<string,mixed>>|null $rows    Rows of `nfields_fields`, when the caller asks for many fields.
	 * @return int
	 */
	private function topLevelOf( int $fieldId, ?array $rows = null ): int {
		$rows ??= FieldMap::rows( $this->db );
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
	 * @param bool       $known Whether the primed rows are right already.
	 * @return void
	 */
	private function changed( ObjectType $type, int $id, bool $known = false ): void {
		if ( ! $known ) {
			$this->forgetObject( $type, $id );
		}
		ValueCache::changed( $this->db, $type, $id );
		do_action( 'nfields/store/changed', $type->value, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
	 * @param string[]   $marker The saved-empty marker to leave, or nothing.
	 * @return void
	 */
	private function writeComposite( FieldDef $def, ObjectType $type, int $id, mixed $value, array $marker = array() ): void {
		unset( $this->savedEmpty[ self::memoKey( $type, $id, $def ) ] );
		if ( $this->hasOffType( $def ) ) {
			$this->replaceRows( 'nfields_json', $def, $type, $id, $marker );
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
				$this->writeValues( $child, $type, $id, $part );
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
			$json = $this->valueRows( 'nfields_json', $type, $def->id, array( $id ), $row_id, 0 );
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
	 * into an ACF text field). Only these fields pay for the nfields_json lookup on an empty read.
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
	 * Whether a scalar field may have values in nfields_json.
	 *
	 * @param FieldDef $def Field.
	 * @return bool
	 */
	private function hasOffType( FieldDef $def ): bool {
		return DataTable::Json !== $def->table && isset( $this->offTypeIds()[ $def->id ] );
	}

	/**
	 * Whether a value cannot go into the field's typed table and is kept in nfields_json instead, as ACF returns it.
	 *
	 * @param FieldDef $def   Field.
	 * @param mixed    $value Value.
	 * @return bool
	 */
	private static function isOffType( FieldDef $def, mixed $value ): bool {
		return ! $def->multi && DataTable::Json !== $def->table && $def->table->hasValues() && ( is_array( $value ) || is_object( $value ) );
	}

	/**
	 * Whether a single-valued field may hold an array somewhere. Otherwise its rows in nfields_json all stand for `''`, so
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
					'SELECT value FROM ' . $db->table( 'nfields_json' ) . ' WHERE field_id = ? AND row_id = 0 AND value <> ? LIMIT 1',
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
	 * Replace 191-char prefixes with the full value from nfields_text.
	 *
	 * @param FieldDef                       $def    Field.
	 * @param ObjectType                     $type   Object type.
	 * @param int                            $id     Object ID.
	 * @param int                            $row_id Row ID.
	 * @param array<int,array<string,mixed>> $rows   nfields_str rows in position order.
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
		$full = $this->valueRows( 'nfields_text', $type, $def->id, array( $id ), $row_id );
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
	 * Replace the values of a field outside a Series.
	 *
	 * @param FieldDef   $def   Field.
	 * @param ObjectType $type  Object type.
	 * @param int        $id    Object ID.
	 * @param mixed      $value Scalar or list.
	 * @return void
	 */
	private function writeValues( FieldDef $def, ObjectType $type, int $id, mixed $value ): void {
		if ( self::isOffType( $def, $value ) ) {
			$this->markOffType( $def, true );
		}
		$stored = self::stored( $def, $value );
		$this->replaceValues( $def, $type, $id, $stored, DataTable::Json === $def->table ? array() : ( $stored['nfields_json'] ?? array() ) );
	}

	/**
	 * A value as it is stored: logical table => position => database value. Text over 191 characters has its start in
	 * nfields_str and all of it in nfields_text; an array in a scalar field is in nfields_json.
	 *
	 * @param FieldDef $def   Field.
	 * @param mixed    $value Scalar or list.
	 * @return array<string,array<int,int|string>>
	 */
	private static function stored( FieldDef $def, mixed $value ): array {
		if ( self::isOffType( $def, $value ) ) {
			return array( 'nfields_json' => array( DataTable::Json->toDb( $value ) ) );
		}
		$list = null === $value ? array() : ( $def->multi && is_array( $value ) ? array_values( $value ) : array( $value ) );
		$out  = array();
		foreach ( $list as $position => $v ) {
			$db_value = $def->table->toDb( $v, true );
			if ( DataTable::Str === $def->table && mb_strlen( (string) $db_value ) > self::STR_MAX ) {
				$out['nfields_text'][ $position ] = (string) $db_value;
				$db_value                         = mb_substr( (string) $db_value, 0, self::STR_MAX );
			}
			$out[ $def->table->table() ][ $position ] = $db_value;
		}
		return $out;
	}

	/**
	 * Replace what a field outside a Series stores, in every table it may use.
	 *
	 * @param FieldDef                            $def    Field.
	 * @param ObjectType                          $type   Object type.
	 * @param int                                 $id     Object ID.
	 * @param array<string,array<int,int|string>> $stored Values as stored() gives them.
	 * @param array<int,int|string>               $json   Off-type value or saved-empty marker.
	 * @return void
	 */
	private function replaceValues( FieldDef $def, ObjectType $type, int $id, array $stored, array $json ): void {
		unset( $this->savedEmpty[ self::memoKey( $type, $id, $def ) ] );
		$table = $def->table->table();
		$this->replaceRows( $table, $def, $type, $id, $stored[ $table ] ?? array() );
		if ( DataTable::Str === $def->table ) {
			$this->replaceRows( 'nfields_text', $def, $type, $id, $stored['nfields_text'] ?? array() );
		}
		if ( $this->hasOffType( $def ) ) {
			$this->replaceRows( 'nfields_json', $def, $type, $id, $json );
		}
	}

	/**
	 * Columns of a value table.
	 */
	private const VALUE_COLUMNS = array( 'object_type', 'object_id', 'field_id', 'row_id', 'position', 'value' );

	/**
	 * Most rows in one INSERT.
	 */
	private const INSERT_ROWS = 200;

	/**
	 * Statements write() is collecting: SQL and values.
	 *
	 * @var array<int,array{0:string,1:array<int,int|string>}>
	 */
	private array $statements = array();

	/**
	 * Rows write() is storing: table, its name, field ID, database values by position, and whether the field's rows have to
	 * go first.
	 *
	 * @var array<int,array{0:DataTable,1:string,2:int,3:array<int,int|string>,4:bool}>
	 */
	private array $writes = array();

	/**
	 * The object whose writes together() holds back.
	 *
	 * @var array{0:ObjectType,1:int,2:string}|null Object type, ID and its key, which names the site.
	 */
	private ?array $group = null;

	/**
	 * What together() holds back: "table|field ID" => table name in the database, field ID, values by position, and whether the
	 * field's rows have to go first.
	 *
	 * @var array<string,array{0:string,1:int,2:array<int,int|string>,3:bool}>
	 */
	private array $postponed = array();

	/**
	 * Save many fields of one object with a few statements in one transaction. The writes made inside are kept in memory,
	 * where reads through this store see them, and sent at the end; or before, when something reads the object from the
	 * database, a query runs or the request ends early. On PostgreSQL each write is sent as it is made.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @param \Closure   $work Saves the fields.
	 * @return mixed What it returns.
	 */
	public function together( ObjectType $type, int $id, \Closure $work ): mixed {
		if ( null !== $this->group || 'mysql' !== $this->db->name() ) {
			return $work();
		}
		$send = function (): void {
			$this->sendPostponed();
		};
		add_action( 'nfields/query/before', $send, 1, 0 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'switch_blog', $send, 1, 0 );
		add_action( 'shutdown', $send, 0, 0 );
		$this->group = array( $type, $id, $this->objectKey( $type, $id ) );
		try {
			return $work();
		} finally {
			try {
				$this->sendPostponed();
			} finally {
				if ( $this->grouped( $type, $id ) ) {
					ValueCache::changed( $this->db, $type, $id ); // The marker of a long save may have run out before its values were sent.
				}
				$this->group = null;
				remove_action( 'nfields/query/before', $send, 1 );
				remove_action( 'switch_blog', $send, 1 );
				remove_action( 'shutdown', $send, 0 );
			}
		}
	}

	/**
	 * Whether together() holds back this object's writes.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return bool
	 */
	private function grouped( ObjectType $type, int $id ): bool {
		return null !== $this->group && $id === $this->group[1] && $this->objectKey( $type, $id ) === $this->group[2];
	}

	/**
	 * Hold back the writes just collected. A field written twice keeps its last values.
	 *
	 * @return void
	 */
	private function postpone(): void {
		foreach ( $this->writes as list( , $table, $field_id, $values, $replace ) ) {
			$key                     = $table . '|' . $field_id;
			$replace                 = $replace || ( $this->postponed[ $key ][3] ?? false );
			$this->postponed[ $key ] = array( $this->db->table( $table ), $field_id, $values, $replace );
		}
	}

	/**
	 * Send what together() holds back. When the statements fail as a whole, each field is written on its own, so one
	 * value the database refuses doesn't take the others with it.
	 *
	 * @return void
	 */
	private function sendPostponed(): void {
		if ( array() === $this->postponed || null === $this->group ) {
			return;
		}
		list( $type, $id ) = $this->group;
		$postponed         = $this->postponed;
		$this->postponed   = array();
		try {
			$this->run( $this->merged( $type, $id, $postponed ) );
		} catch ( \Throwable ) {
			foreach ( $postponed as $key => $write ) {
				try {
					$this->run( $this->merged( $type, $id, array( $key => $write ) ) );
				} catch ( \Throwable $e ) {
					do_action( 'nfields/meta/error', $e, $this->nameOf( $write[1] ), $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				}
			}
			$this->changed( $type, $id );
		}
	}

	/**
	 * Run statements, in a transaction when there are several.
	 *
	 * @param array<int,array{0:string,1:array<int,int|string>}> $statements Statements.
	 * @return void
	 */
	private function run( array $statements ): void {
		if ( 1 === count( $statements ) ) {
			$this->db->execute( ...$statements[0] );
			return;
		}
		$this->db->transaction(
			function () use ( $statements ): void {
				foreach ( $statements as $statement ) {
					$this->db->execute( ...$statement );
				}
			}
		);
	}

	/**
	 * Name of a field, for an error.
	 *
	 * @param int $fieldId Field ID.
	 * @return string
	 */
	private function nameOf( int $fieldId ): string {
		return (string) ( FieldMap::rows( $this->db )[ $fieldId ]['field_name'] ?? '' );
	}

	/**
	 * Statements for writes held back: per table one delete, when a field had other rows, and the new rows.
	 *
	 * @param ObjectType                                                         $type   Object type.
	 * @param int                                                                $id     Object ID.
	 * @param array<string,array{0:string,1:int,2:array<int,int|string>,3:bool}> $writes Writes.
	 * @return array<int,array{0:string,1:array<int,int|string>}>
	 */
	private function merged( ObjectType $type, int $id, array $writes ): array {
		$gone = array();
		$rows = array();
		foreach ( $writes as list( $table, $field_id, $values, $replace ) ) {
			if ( $replace ) {
				$gone[ $table ][] = $field_id;
			}
			foreach ( $values as $position => $value ) {
				$rows[ $table ][] = array( $type->value, $id, $field_id, 0, $position, $value );
			}
		}
		$out = array();
		foreach ( $gone as $table => $ids ) {
			$out[] = array(
				'DELETE FROM ' . $table . ' WHERE object_type = ? AND object_id = ? AND field_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '?' ) ) . ') AND row_id = 0',
				array( $type->value, $id, ...$ids ),
			);
		}
		$marks = '(' . implode( ', ', array_fill( 0, count( self::VALUE_COLUMNS ), '?' ) ) . ')';
		foreach ( $rows as $table => $list ) {
			$sql = $this->db->dialect()->upsert( $table, array_slice( self::VALUE_COLUMNS, 0, 5 ), array( 'value' ) );
			foreach ( array_chunk( $list, self::INSERT_ROWS ) as $chunk ) {
				$out[] = array( str_replace( $marks, implode( ', ', array_fill( 0, count( $chunk ), $marks ) ), $sql ), array_merge( ...$chunk ) );
			}
		}
		return $out;
	}

	/**
	 * Run a write: collect its statements, run them (in a transaction when there are several), and keep the object's
	 * primed rows right, so the next read of it needs no query.
	 *
	 * @param ObjectType $type    Object type.
	 * @param int        $id      Object ID.
	 * @param \Closure   $collect Queues statements with statement() and replaceRows().
	 * @return void
	 * @throws \Throwable When the write fails.
	 */
	private function write( ObjectType $type, int $id, \Closure $collect ): void {
		$this->trust( $type, $id );
		$grouped = $this->grouped( $type, $id );
		if ( $grouped && ! $this->isPrimed( $type, $id ) ) {
			$this->primeMany( $type, array( $id ), false );
		}
		$outer            = array( $this->statements, $this->writes );
		$this->statements = array();
		$this->writes     = array();
		$known            = false;
		try {
			$collect();
			$statements = $this->collected();
			if ( array() === $statements ) {
				$known = true;
				return; // Nothing changed.
			}
			if ( $grouped && $this->isPrimed( $type, $id ) && $this->hold( $type, $id ) ) {
				$this->postpone();
				$known = true;
			} else {
				if ( ! $this->apply( $type, $id, $statements ) ) {
					return; // Queued in the outbox: the pivot and listeners wait for the replay.
				}
				$known = ! $grouped && $this->isPrimed( $type, $id ) && $this->hold( $type, $id );
			}
		} finally {
			list( $this->statements, $this->writes ) = $outer;
			if ( ! $known ) {
				$this->forgetObject( $type, $id );
			}
		}
		$this->changed( $type, $id, true );
	}

	/**
	 * Run an object's statements. On a PostgreSQL backend a write that cannot reach the database, or that would
	 * overtake an entry already waiting for the same object, goes to the MySQL outbox instead (contracts/backend.md,
	 * "Writes across two databases"); the save does not fail. On MySQL a failure is thrown as before.
	 *
	 * @param ObjectType                                         $type       Object type.
	 * @param int                                                $id         Object ID.
	 * @param array<int,array{0:string,1:array<int,int|string>}> $statements Statements, in order.
	 * @return bool True when the statements ran, false when they were queued.
	 * @throws \Throwable When the write fails and cannot be queued.
	 * @throws \NFields\Outbox\OutboxUnavailableException When an entry for the object waits and this write cannot join it.
	 */
	private function apply( ObjectType $type, int $id, array $statements ): bool {
		if ( $this->grouped( $type, $id ) ) {
			$this->sendPostponed();
		}
		$outbox = $this->outbox();
		if ( null !== $outbox && $outbox->hasPending( $type->value, $id ) ) {
			if ( $this->queue( $outbox, $type, $id, $statements, 'Waiting behind an earlier queued write.', true ) ) {
				return false;
			}
			// Writing now would overtake the waiting entry, whose replay would then restore the older value.
			throw new \NFields\Outbox\OutboxUnavailableException( 'NF could not queue this write behind an earlier one that is waiting for PostgreSQL.' );
		}
		try {
			if ( 1 === count( $statements ) ) {
				$this->db->execute( ...$statements[0] );
			} else {
				$this->db->transaction(
					function () use ( $statements ): void {
						foreach ( $statements as $statement ) {
							$this->db->execute( ...$statement );
						}
					}
				);
			}
		} catch ( \Throwable $e ) {
			// Only an outage is queued; a rejected statement would fail on every replay, so it is thrown.
			if ( null === $outbox || ! $e instanceof PgsqlUnavailableException || ! $this->queue( $outbox, $type, $id, $statements, $e->getMessage(), false ) ) {
				throw $e;
			}
			return false;
		}
		return true;
	}

	/**
	 * Put statements in the outbox.
	 *
	 * @param OutboxStore                                        $outbox     Outbox.
	 * @param ObjectType                                         $type       Object type.
	 * @param int                                                $id         Object ID.
	 * @param array<int,array{0:string,1:array<int,int|string>}> $statements Statements.
	 * @param string                                             $reason     Why (kept as the entry's error unless waiting only).
	 * @param bool                                               $ordered    True when queued only to keep the order.
	 * @return bool Whether an entry was written.
	 */
	private function queue( OutboxStore $outbox, ObjectType $type, int $id, array $statements, string $reason, bool $ordered ): bool {
		$entry = $outbox->enqueue(
			array(
				'v'          => 1,
				'kind'       => 'sql',
				'blog'       => get_current_blog_id(),
				'statements' => $statements,
			),
			$type->value,
			$id
		);
		if ( $entry <= 0 ) {
			return false;
		}
		if ( ! $ordered ) {
			$outbox->recordFailure( $entry, $reason );
			update_option( OutboxStore::QUEUED_OPTION, 1, false );
		}
		\NFields\Outbox\OutboxCron::schedule( \NFields\Outbox\OutboxReplayer::delay( 1 ) );
		do_action( 'nfields/outbox/queued', $entry, $type->value, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return true;
	}

	/**
	 * The outbox, only when NF data is on PostgreSQL.
	 *
	 * @return OutboxStore|null
	 */
	private function outbox(): ?OutboxStore {
		if ( null === $this->outbox && 'pgsql' === $this->db->name() ) {
			$this->outbox = new OutboxStore();
		}
		return $this->outbox;
	}

	/**
	 * What write() has collected.
	 *
	 * @return array<int,array{0:string,1:array<int,int|string>}>
	 */
	private function collected(): array {
		return $this->statements;
	}

	/**
	 * Queue a statement of write().
	 *
	 * @param string                $sql    SQL with ? placeholders.
	 * @param array<int,int|string> $params Values.
	 * @return void
	 */
	private function statement( string $sql, array $params ): void {
		$this->statements[] = array( $sql, $params );
	}

	/**
	 * Queue the replacement of a field's rows in one table, outside a Series. What the object is known to hold already
	 * is not written again.
	 *
	 * @param string                $table  Logical table.
	 * @param FieldDef              $def    Field.
	 * @param ObjectType            $type   Object type.
	 * @param int                   $id     Object ID.
	 * @param array<int,int|string> $values Database values by position.
	 * @return void
	 */
	private function replaceRows( string $table, FieldDef $def, ObjectType $type, int $id, array $values ): void {
		$data = DataTable::from( substr( $table, strlen( 'nfields_' ) ) );
		$keys = array( $type->value, $id, $def->id, 0 );
		$held = null;
		if ( $this->isPrimed( $type, $id ) ) {
			$held = array();
			foreach ( $this->raw[ $table ][ $this->objectKey( $type, $id ) ][ $def->id ] ?? array() as $r ) {
				if ( 0 === $r['row_id'] ) {
					$held[ (int) $r['position'] ] = (string) $r['value'];
				}
			}
			$same = array_keys( $held ) === array_keys( $values );
			foreach ( $values as $position => $value ) {
				$same = $same && self::canonical( $data, $value ) === $held[ $position ];
			}
			if ( $same ) {
				return;
			}
			$one            = array( 0 ) === array_keys( $values ) && array() === array_diff( array_keys( $held ), array( 0 ) );
			$this->writes[] = array( $data, $table, $def->id, $values, ! $one );
		}
		if ( null !== $held && $one ) {
			$this->statement(
				$this->db->dialect()->upsert( $this->db->table( $table ), array_slice( self::VALUE_COLUMNS, 0, 5 ), array( 'value' ) ),
				array( ...$keys, 0, $values[0] )
			);
			return;
		}
		$this->statement( 'DELETE FROM ' . $this->db->table( $table ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND row_id = ?', $keys );
		$rows = array();
		foreach ( $values as $position => $value ) {
			$rows[] = array( ...$keys, $position, $value );
		}
		foreach ( $this->inserts( $table, self::VALUE_COLUMNS, $rows ) as $statement ) {
			$this->statement( ...$statement );
		}
	}

	/**
	 * INSERT statements for a list of rows.
	 *
	 * @param string                           $table   Logical table.
	 * @param string[]                         $columns Columns.
	 * @param array<int,array<int,int|string>> $rows    Values in column order.
	 * @return array<int,array{0:string,1:array<int,int|string>}>
	 */
	private function inserts( string $table, array $columns, array $rows ): array {
		$out   = array();
		$marks = '(' . implode( ', ', array_fill( 0, count( $columns ), '?' ) ) . ')';
		foreach ( array_chunk( $rows, self::INSERT_ROWS ) as $chunk ) {
			$out[] = array(
				'INSERT INTO ' . $this->db->table( $table ) . ' (' . implode( ', ', $columns ) . ') VALUES ' . implode( ', ', array_fill( 0, count( $chunk ), $marks ) ),
				array_merge( ...$chunk ),
			);
		}
		return $out;
	}

	/**
	 * Insert a list of rows.
	 *
	 * @param string                           $table   Logical table.
	 * @param string[]                         $columns Columns.
	 * @param array<int,array<int,int|string>> $rows    Values in column order.
	 * @return void
	 */
	private function insert( string $table, array $columns, array $rows ): void {
		foreach ( $this->inserts( $table, $columns, $rows ) as $statement ) {
			$this->db->execute( ...$statement );
		}
	}

	/**
	 * A database value as a read returns it, or null when that can't be told without reading it.
	 *
	 * @param DataTable  $table Table.
	 * @param int|string $value Value sent.
	 * @return string|null
	 */
	private static function canonical( DataTable $table, int|string $value ): ?string {
		$text = (string) $value;
		if ( DataTable::Dec === $table ) {
			if ( 1 !== preg_match( '/^(-?)0*(\d{1,14})(?:\.(\d{1,10}))?$/', $text, $m ) ) {
				return null;
			}
			$fraction = str_pad( $m[3] ?? '', 10, '0' );
			$zero     = '' === trim( $m[2] . $fraction, '0' );
			return ( $zero ? '' : $m[1] ) . $m[2] . '.' . $fraction;
		}
		if ( DataTable::Date === $table ) {
			return 1 === preg_match( '/^[12]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d$/', $text ) && gmdate( 'Y-m-d H:i:s', (int) strtotime( $text . ' UTC' ) ) === $text ? $text : null;
		}
		return DataTable::Int === $table || mb_check_encoding( $text, 'UTF-8' ) ? $text : null;
	}

	/**
	 * Put what write() stored in the object's primed rows.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return bool False when a value isn't known as it will be read.
	 */
	private function hold( ObjectType $type, int $id ): bool {
		$okey = $this->objectKey( $type, $id );
		foreach ( $this->writes as list( $data, $table, $field_id, $values, ) ) {
			$rows = array();
			foreach ( $values as $position => $value ) {
				$text = self::canonical( $data, $value );
				if ( null === $text ) {
					return false;
				}
				$rows[] = array(
					'row_id'   => 0,
					'position' => $position,
					'value'    => $text,
				);
			}
			foreach ( $this->raw[ $table ][ $okey ][ $field_id ] ?? array() as $r ) {
				if ( 0 !== $r['row_id'] ) {
					$rows[] = $r;
				}
			}
			if ( array() === $rows ) {
				unset( $this->raw[ $table ][ $okey ][ $field_id ] );
			} else {
				$this->raw[ $table ][ $okey ][ $field_id ] = $rows;
			}
		}
		$this->present[ $okey ] = $this->heldFields( $okey );
		return true;
	}

	/**
	 * Whether a Series is known to hold exactly these rows.
	 *
	 * @param FieldDef                                                            $def    Series field.
	 * @param ObjectType                                                          $type   Object type.
	 * @param int                                                                 $id     Object ID.
	 * @param array<int,array<string,array<int,array{0:int,1:int,2:int|string}>>> $values Per row: table => field ID, position and database value.
	 * @return bool
	 */
	private function holdsRows( FieldDef $def, ObjectType $type, int $id, array $values ): bool {
		$this->trust( $type, $id );
		if ( array() === $values || ! $this->isPrimed( $type, $id ) ) {
			return false;
		}
		$okey    = $this->objectKey( $type, $id );
		$row_ids = array_column( $this->raw['nfields_rows'][ $okey ][ $def->id ] ?? array(), 'row_id' );
		if ( count( $row_ids ) !== count( $values ) ) {
			return false;
		}
		$order = array_flip( $row_ids );
		$held  = array();
		foreach ( $this->fields->children( $def->id ) as $sub ) {
			foreach ( array_keys( $this->raw ) as $table ) {
				foreach ( 'nfields_rows' === $table ? array() : ( $this->raw[ $table ][ $okey ][ $sub->id ] ?? array() ) as $r ) {
					if ( isset( $order[ $r['row_id'] ] ) ) {
						$held[ "{$table}|{$order[ $r['row_id'] ]}|{$sub->id}|{$r['position']}" ] = (string) $r['value'];
					}
				}
			}
		}
		$cells = 0;
		foreach ( $values as $row => $tables ) {
			foreach ( $tables as $table => $list ) {
				$data = DataTable::from( substr( $table, strlen( 'nfields_' ) ) );
				foreach ( $list as list( $field_id, $position, $value ) ) {
					++$cells;
					$text = self::canonical( $data, $value );
					if ( null === $text || ( $held[ "{$table}|{$row}|{$field_id}|{$position}" ] ?? null ) !== $text ) {
						return false;
					}
				}
			}
		}
		return count( $held ) === $cells;
	}

	/**
	 * Put the rows just stored in a Series in the object's primed rows.
	 *
	 * @param FieldDef                                                            $def     Series field.
	 * @param ObjectType                                                          $type    Object type.
	 * @param int                                                                 $id      Object ID.
	 * @param array<int,array<string,array<int,array{0:int,1:int,2:int|string}>>> $values  Per row: table => field ID, position and database value.
	 * @param int[]                                                               $row_ids Row IDs in order.
	 * @return bool False when the object isn't primed, or a value isn't known as it will be read.
	 */
	private function holdRows( FieldDef $def, ObjectType $type, int $id, array $values, array $row_ids ): bool {
		if ( array() === $values || count( $row_ids ) !== count( $values ) || ! $this->isPrimed( $type, $id ) ) {
			return false;
		}
		$okey = $this->objectKey( $type, $id );
		$new  = array();
		foreach ( $values as $order => $tables ) {
			$new['nfields_rows'][ $def->id ][] = array(
				'row_id'    => $row_ids[ $order ],
				'row_order' => $order,
			);
			foreach ( $tables as $table => $list ) {
				$data = DataTable::from( substr( $table, strlen( 'nfields_' ) ) );
				foreach ( $list as list( $field_id, $position, $value ) ) {
					$text = self::canonical( $data, $value );
					if ( null === $text ) {
						return false;
					}
					$new[ $table ][ $field_id ][] = array(
						'row_id'   => $row_ids[ $order ],
						'position' => $position,
						'value'    => $text,
					);
				}
			}
		}
		$ids = array( $def->id );
		foreach ( $this->fields->children( $def->id ) as $sub ) {
			$ids[] = $sub->id;
		}
		foreach ( array_keys( $this->raw ) as $table ) {
			foreach ( $ids as $field_id ) {
				unset( $this->raw[ $table ][ $okey ][ $field_id ] );
			}
		}
		foreach ( $new as $table => $by_field ) {
			foreach ( $by_field as $field_id => $list ) {
				$this->raw[ $table ][ $okey ][ $field_id ] = $list;
			}
		}
		$this->present[ $okey ] = $this->heldFields( $okey );
		return true;
	}

	/**
	 * Read what an object holds again, when it is in memory: another request may have changed it since.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object ID.
	 * @return void
	 */
	public function refresh( ObjectType $type, int $id ): void {
		if ( $this->isPrimed( $type, $id ) ) {
			$this->forgetObject( $type, $id );
			$this->primeMany( $type, array( $id ), false );
		}
	}

	/**
	 * Top-level fields an object's primed rows hold anything for.
	 *
	 * @param string $okey Object key.
	 * @return array<int,true>
	 */
	private function heldFields( string $okey ): array {
		$fields = array();
		$rows   = null;
		foreach ( $this->raw as $by_object ) {
			foreach ( array_keys( $by_object[ $okey ] ?? array() ) as $field_id ) {
				$rows ??= FieldMap::rows( $this->db );
				$fields[ $this->topLevelOf( (int) $field_id, $rows ) ] = true;
			}
		}
		return $fields;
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
				'DELETE FROM ' . $this->db->table( 'nfields_json' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND row_id = 0',
				array( $type->value, $id, $def->id )
			);
		}
		unset( $this->savedEmpty[ self::memoKey( $type, $id, $def ) ] );
		$rows = $this->db->select(
			'SELECT row_id FROM ' . $this->db->table( 'nfields_rows' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ?',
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
						'DELETE FROM ' . $this->db->table( 'nfields_text' ) . ' WHERE object_type = ? AND object_id = ? AND row_id IN (' . $marks . ')',
						array_merge( array( $type->value, $id ), $ids )
					);
				}
			}
		}
		foreach ( $this->fields->children( $def->id ) as $sub ) {
			if ( $this->hasOffType( $sub ) && ! isset( $seen['json'] ) ) {
				$seen['json'] = true;
				$this->db->execute(
					'DELETE FROM ' . $this->db->table( 'nfields_json' ) . ' WHERE object_type = ? AND object_id = ? AND row_id IN (' . $marks . ')',
					array_merge( array( $type->value, $id ), $ids )
				);
			}
		}
		$this->db->execute(
			'DELETE FROM ' . $this->db->table( 'nfields_rows' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ?',
			array( $type->value, $id, $def->id )
		);
	}
}

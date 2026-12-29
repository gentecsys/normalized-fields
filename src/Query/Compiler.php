<?php
/**
 * Query compiler, pivot tier (WP 3.1a).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Query;

use NFields\Backend\BackendInterface;
use NFields\Install\Upgrader;
use NFields\Pivot\Dictionary;
use NFields\Storage\DataTable;
use NFields\Storage\FieldDef;
use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

/**
 * Compiles a QuerySpec to one statement on nfields_pivot. Handles conditions and sorting on slotted single-valued
 * fields and the mirrored core columns. Anything else throws UnsupportedQueryException (typed-table probes
 * are WP 3.1b, rows and bitmasks 3.1c). SQL comes only from the dialect; values are always bound.
 */
final class Compiler {

	/**
	 * Core columns mirrored on the pivot: query name => column and kind.
	 */
	private const CORE = array(
		'date'       => array( 'published', 'date' ),
		'modified'   => array( 'modified', 'date' ),
		'author'     => array( 'author_id', 'int' ),
		'parent'     => array( 'parent_id', 'int' ),
		'menu_order' => array( 'menu_order', 'int' ),
		'ID'         => array( 'object_id', 'int' ),
	);

	/**
	 * Names that stand for a post column, not for a field.
	 */
	private const COLUMNS = array( 'date', 'modified', 'author', 'parent', 'menu_order', 'ID', 'title', 'post_title' );

	private const MAX_LIST = 1000;

	/**
	 * Offset above which the page is read by a deferred join (design doc, "Deep pages stay cheap").
	 */
	public const DEFER_OFFSET = 1000;

	/**
	 * A condition this selective (share of the pivot set) may drive the scan through its slot index.
	 */
	private const DRIVER_SHARE = 0.05;

	/**
	 * Index per core sort column.
	 */
	private const CORE_INDEX = array(
		'published' => 'by_published',
		'modified'  => 'by_modified',
		'author_id' => 'by_author',
		'title'     => 'by_title',
	);

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db          Backend.
	 * @param Dictionary|null  $dictionary  Dictionary, for bitmask bits and row-slot strings (read only).
	 * @param int              $deferOffset Offset above which a deferred join reads the page.
	 */
	public function __construct( private BackendInterface $db, private ?Dictionary $dictionary = null, private int $deferOffset = self::DEFER_OFFSET ) {}

	/**
	 * Compile.
	 *
	 * @param QuerySpec                                                                                 $spec     Query.
	 * @param int                                                                                       $pivotId  Pivot set of the spec's type.
	 * @param array<string,array{name:string,table:DataTable,id?:int}>                                  $slots    Pivot::slots() of that set (`id` is needed for bitmask slots).
	 * @param array<string,FieldDef>                                                                    $fields   Top-level fields by name, for conditions the pivot cannot answer (typed-table probes).
	 * @param array<string,array{id:int,slots:array<string,array{name:string,table:DataTable,id:int}>}> $rowSlots Row-pivot slots per Series name (series field id and its slots).
	 * @param array<string,array{rows:int,distinct:int}>                                                $stats    Field statistics by field name (nfields_fields row_count, distinct_count); `*` holds the pivot set's object count.
	 * @return CompiledQuery
	 * @throws UnsupportedQueryException When the pivot cannot answer the query alone.
	 */
	public function compile( QuerySpec $spec, int $pivotId, array $slots, array $fields = array(), array $rowSlots = array(), array $stats = array() ): CompiledQuery {
		$d = $this->db->dialect();

		$byName = array();
		$masked = array();
		foreach ( $slots as $slot => $f ) {
			$byName[ $f['name'] ] = array( $slot, $f['table'] );
			if ( str_starts_with( $slot, 'm' ) ) {
				$masked[ $f['name'] ] = array( $slot, (int) ( $f['id'] ?? 0 ) );
				unset( $byName[ $f['name'] ] );
			}
		}

		$statuses = array() === $spec->statuses ? array( \NFields\Storage\Status::Publish ) : $spec->statuses;
		$base     = $d->quoteIdentifier( 'pivot_id' ) . ' = ? AND ' . $d->quoteIdentifier( 'status' ) . ' IN (' . implode( ', ', array_fill( 0, count( $statuses ), '?' ) ) . ')';
		$baseP    = array( $pivotId );
		foreach ( $statuses as $st ) {
			$baseP[] = $st->value;
		}

		$byName = self::named( $byName );
		$masked = self::named( $masked );
		$fields = self::named( $fields );
		$stats  = self::named( $stats );
		$text   = $this->textField( $spec, $fields );

		// Each clause carries its own parameters and an estimated share of the set, so they can be reordered.
		$clauses    = array();
		$conditions = array();
		$probes     = array();
		$in         = array(
			'slots'  => $byName,
			'masked' => $masked,
			'fields' => $fields,
			'stats'  => $stats,
			'type'   => $spec->type,
		);
		$from       = $this->db->table( 'nfields_pivot' );
		foreach ( array_merge( $spec->conditions, $spec->masks, $spec->groups ) as $part ) {
			$names      = $part instanceof ConditionGroup ? $part->fields() : array( $part->field );
			$conditions = array_merge( $conditions, $names );
			$one        = $this->part( $part, $in, $probes );
			if ( null !== $one ) {
				$one[]     = implode( '|', $names );
				$one[]     = null !== $text && self::onlyHolds( $part, $spec->orders[0][0] );
				$clauses[] = $one;
			}
		}
		foreach ( $spec->rows as $r ) {
			$conditions[] = $r->series;
			$p            = array();
			$clauses[]    = array( $this->rowExists( $r, $rowSlots, $pivotId, $from, $p ), $p, 0.2, null, $r->series, false );
		}

		foreach ( $spec->within as $select ) {
			if ( 'mysql' !== $this->db->name() ) {
				throw new UnsupportedQueryException( 'whereIdsSql() needs the field tables in MySQL.' );
			}
			$conditions[] = 'ID';
			$clauses[]    = array( $d->quoteIdentifier( 'object_id' ) . " IN ({$select})", array(), 0.05, null, 'ID', false );
		}

		// With statistics: most selective clause first; ties keep the caller's order. Without: caller's order.
		$indexed = array_keys( $clauses );
		if ( array() !== $stats ) {
			usort( $indexed, static fn( int $a, int $b ): int => array( $clauses[ $a ][2], $a ) <=> array( $clauses[ $b ][2], $b ) );
		}
		$where  = array( $base );
		$params = $baseP;
		$share  = 1.0;
		foreach ( $indexed as $i ) {
			$where[] = $clauses[ $i ][0];
			$params  = array_merge( $params, $clauses[ $i ][1] );
			$share  *= $clauses[ $i ][2];
		}
		if ( null !== $text ) {
			$left  = array( $base );
			$leftP = $baseP;
			foreach ( $indexed as $i ) {
				if ( ! $clauses[ $i ][5] ) {
					$left[] = $clauses[ $i ][0];
					$leftP  = array_merge( $leftP, $clauses[ $i ][1] );
				}
			}
			$every = 1 === count( $left ) && array() === $spec->groups;
			return $this->byText( $spec, $text, array( $left, $leftP ), array( $where, $params ), $probes, $every );
		}

		if ( $spec->offset > 0 && $spec->limit <= 0 ) {
			throw new UnsupportedQueryException( 'An offset needs a limit.' );
		}
		$plan   = $this->sortPlan( $spec, $byName );
		$orders = array() === $spec->orders ? array( array( 'date', 'DESC' ) ) : $spec->orders;
		$parts  = array();
		$names  = array();
		foreach ( $plan as [ $column, $dir, , $name ] ) {
			if ( '' !== $name ) {
				$names[] = $name;
			}
			$parts[] = 'object_id' === $column ? $d->quoteIdentifier( $column ) . " {$dir}" : $d->nullsOrder( $column, $dir, 'ASC' === $dir ? 'FIRST' : 'LAST' );
		}
		if ( null !== $spec->after ) {
			// Seek pagination: rows strictly after the cursor row in sort order (keyset, no offset).
			if ( count( $spec->after ) !== count( $plan ) || $spec->offset > 0 ) {
				throw new UnsupportedQueryException( 'The cursor does not match this query\'s sort order, or an offset was also given.' );
			}
			$ors = array();
			foreach ( $plan as $i => [ $column, $dir, $kind ] ) {
				$q  = $d->quoteIdentifier( $column );
				$v  = $spec->after[ $i ];
				$eq = array();
				$ap = array();
				foreach ( $plan as $j => [ $pc, , $pk ] ) {
					if ( $j >= $i ) {
						break;
					}
					$pq = $d->quoteIdentifier( $pc );
					if ( null === $spec->after[ $j ] ) {
						$eq[] = $pq . ' IS NULL';
					} else {
						$eq[] = $pq . ' = ?';
						$ap[] = $this->value( $pk, $spec->after[ $j ] );
					}
				}
				// NULLs sort first ascending and last descending, as in ORDER BY.
				if ( null === $v ) {
					if ( 'DESC' === $dir ) {
						continue;
					}
					$eq[] = $q . ' IS NOT NULL';
				} elseif ( 'ASC' === $dir ) {
					$eq[] = $q . ' > ?';
					$ap[] = $this->value( $kind, $v );
				} else {
					$eq[] = '(' . $q . ' < ? OR ' . $q . ' IS NULL)';
					$ap[] = $this->value( $kind, $v );
				}
				$ors[]  = '(' . implode( ' AND ', $eq ) . ')';
				$params = array_merge( $params, $ap );
			}
			if ( array() === $ors ) {
				$ors[] = '1 = 0';
			}
			$where[] = '(' . implode( ' OR ', $ors ) . ')';
		}
		$whereS = implode( ' AND ', $where );
		$order  = implode( ', ', $parts );

		// Driver: a selective slot condition, else the sort column's index (the scan stops at the LIMIT).
		$driver = 'pivot index range (pivot_id, status, ...)';
		$hint   = '';
		$total  = isset( $stats['*'] ) ? max( 0, $stats['*']['rows'] ) : null;
		foreach ( $indexed as $i ) {
			[ , , $frac, $col, $name ] = $clauses[ $i ];
			if ( null !== $col && $frac <= self::DRIVER_SHARE && 1 === preg_match( '/^[intsn]\d$/', $col ) ) {
				$hint   = $d->indexHint( $from, $col );
				$driver = $col . ' (' . $name . ')';
				break;
			}
		}
		if ( '' === $hint && $spec->limit > 0 && ( 1 === count( $orders ) || ( 2 === count( $orders ) && 'ID' === $orders[1][0] && strtoupper( $orders[0][1] ) === strtoupper( $orders[1][1] ) ) ) ) {
			$sortCol = self::isTitle( $orders[0][0], $byName ) ? 'title' : $this->resolve( $orders[0][0], $byName )[0];
			$index   = self::CORE_INDEX[ $sortCol ] ?? ( 1 === preg_match( '/^[intsn]\d$/', $sortCol ) ? $sortCol : null );
			if ( null !== $index && $share > self::DRIVER_SHARE ) {
				$hint   = $d->indexHint( $from, $index );
				$driver = $index . ' (sort: ' . $orders[0][0] . ')';
			}
		}
		$fromH = trim( $from . ' ' . $hint );

		$deferred = $spec->limit > 0 && $spec->offset > $this->deferOffset;
		$oid      = $d->quoteIdentifier( 'object_id' );
		$pid      = $d->quoteIdentifier( 'pivot_id' );
		if ( $deferred ) {
			// Read the page's keys from the index alone, then fetch in the same order.
			$inner = "SELECT {$pid} AS kp, {$oid} AS ko FROM {$fromH} WHERE {$whereS} ORDER BY {$order} " . $d->limit( $spec->limit, $spec->offset );
			$sql   = "SELECT {$oid} FROM {$from} INNER JOIN ({$inner}) AS x ON {$pid} = x.kp AND {$oid} = x.ko ORDER BY {$order}";
		} else {
			$sql = "SELECT {$oid} FROM {$fromH} WHERE {$whereS} ORDER BY {$order}";
			if ( $spec->limit > 0 ) {
				$sql .= ' ' . $d->limit( $spec->limit, $spec->offset );
			}
		}

		return new CompiledQuery(
			$sql,
			$params,
			"SELECT COUNT(*) AS c FROM {$from} WHERE {$whereS}",
			$params,
			array(
				'mode'           => array() === $probes ? 'pivot' : 'pivot+probe',
				'rows'           => array_map( static fn( RowCondition $r ): string => $r->series, $spec->rows ),
				'probes'         => $probes,
				'pivot_id'       => $pivotId,
				'conditions'     => $conditions,
				'order'          => $names,
				'driver'         => $driver,
				'clause_order'   => array_map( static fn( int $i ): string => $clauses[ $i ][4], $indexed ),
				'share'          => $share,
				'estimated_rows' => null === $total ? null : (int) round( $total * $share ),
				'deferred_join'  => $deferred,
				'joins'          => $deferred ? 1 : 0,
			),
			array_map( static fn( array $k ): array => array( $k[0], $k[1] ), $plan )
		);
	}

	/**
	 * How a query names a field, whatever the field is called: `field:date` for a field named as a post column is.
	 *
	 * @param string $name Field name.
	 * @return string
	 */
	public static function field( string $name ): string {
		return in_array( $name, self::COLUMNS, true ) ? 'field:' . $name : $name;
	}

	/**
	 * Entries by field name, also under the names of field().
	 *
	 * @template T
	 * @param array<string,T> $byName Entries.
	 * @return array<string,T>
	 */
	private static function named( array $byName ): array {
		foreach ( array_intersect( self::COLUMNS, array_keys( $byName ) ) as $name ) {
			$byName[ self::field( $name ) ] = $byName[ $name ];
		}
		return $byName;
	}

	/**
	 * Whether a sort key is the post title and not a field of that name.
	 *
	 * @param string                                    $field  Sort key.
	 * @param array<string,array{0:string,1:DataTable}> $byName Slotted fields.
	 * @return bool
	 */
	private static function isTitle( string $field, array $byName ): bool {
		return 'post_title' === $field || ( 'title' === $field && ! isset( $byName['title'] ) );
	}

	/**
	 * The text field a query sorts by, when every match holds a value of it or has it saved empty.
	 *
	 * @param QuerySpec              $spec   Query.
	 * @param array<string,FieldDef> $fields Fields by name.
	 * @return FieldDef|null
	 */
	private function textField( QuerySpec $spec, array $fields ): ?FieldDef {
		list( $name, $dir ) = $spec->orders[0] ?? array( '', '' );
		$f                  = isset( self::CORE[ $name ] ) || in_array( $name, array( 'title', 'post_title' ), true ) ? null : ( $fields[ $name ] ?? null );
		if ( null === $f || DataTable::Str !== $f->table || $f->multi || 0 !== $f->parentId ) {
			return null;
		}
		$rest = array_slice( $spec->orders, 1 );
		if ( array() !== $rest && ( 1 !== count( $rest ) || 'ID' !== $rest[0][0] || strtoupper( $rest[0][1] ) !== strtoupper( $dir ) ) ) {
			return null;
		}
		foreach ( array_merge( $spec->conditions, $spec->groups ) as $part ) {
			if ( self::holds( $part, $name ) ) {
				return $f;
			}
		}
		return null;
	}

	/**
	 * Whether a part only lets through objects that hold a value of a field or have it saved empty.
	 *
	 * @param Condition|MaskCondition|ConditionGroup $part Part.
	 * @param string                                 $name Field.
	 * @return bool
	 */
	private static function holds( Condition|MaskCondition|ConditionGroup $part, string $name ): bool {
		if ( $part instanceof ConditionGroup ) {
			$n = count( array_filter( $part->parts, static fn( $one ): bool => self::holds( $one, $name ) ) );
			return 'OR' === $part->relation ? count( $part->parts ) === $n : $n > 0;
		}
		return $part instanceof Condition && $part->field === $name && ! in_array( $part->op, array( 'null', 'not_empty' ), true )
			&& ! ( 'not_in' === $part->op && array() === $part->value );
	}

	/**
	 * Whether a part says no more than holds(): true of every row a sort by the field reads.
	 *
	 * @param Condition|MaskCondition|ConditionGroup $part Part.
	 * @param string                                 $name Field.
	 * @return bool
	 */
	private static function onlyHolds( Condition|MaskCondition|ConditionGroup $part, string $name ): bool {
		if ( $part instanceof ConditionGroup ) {
			return 'OR' === $part->relation && array() !== array_filter( $part->parts, static fn( $one ): bool => self::onlyHolds( $one, $name ) );
		}
		return $part instanceof Condition && $part->field === $name && 'not_null' === $part->op;
	}

	/**
	 * Statement sorted by a text field: its values in index order, each looked up in the pivot, until the page is full.
	 *
	 * @param QuerySpec                             $spec   Query.
	 * @param FieldDef                              $f      Field.
	 * @param array{0:string[],1:array<int,scalar>} $left   What to test per value: SQL and parameters.
	 * @param array{0:string[],1:array<int,scalar>} $all    Every condition of the query.
	 * @param string[]                              $probes Fields read from their typed tables.
	 * @param bool                                  $every  Whether the query is for every object with a value.
	 * @return CompiledQuery
	 * @throws UnsupportedQueryException When the cursor does not fit.
	 */
	private function byText( QuerySpec $spec, FieldDef $f, array $left, array $all, array $probes, bool $every ): CompiledQuery {
		if ( $spec->offset > 0 && $spec->limit <= 0 ) {
			throw new UnsupportedQueryException( 'An offset needs a limit.' );
		}
		$d      = $this->db->dialect();
		$dir    = 'DESC' === strtoupper( $spec->orders[0][1] ) ? 'DESC' : 'ASC';
		$pivot  = $this->db->table( 'nfields_pivot' );
		$oid    = $d->quoteIdentifier( 'object_id' );
		$value  = $d->quoteIdentifier( 'value' );
		$from   = $this->db->table( 'nfields_str' ) . ' AS s ' . $d->indexHint( 's', 'by_value' );
		$where  = 's.field_id = ? AND s.object_type = ? AND s.row_id = 0 AND s.position = 0';
		$params = array( $f->id, $spec->type->value );
		$whole  = array( $where, $params );
		if ( null !== $spec->after ) {
			if ( 2 !== count( $spec->after ) || null === $spec->after[0] || $spec->offset > 0 ) {
				throw new UnsupportedQueryException( 'The cursor does not match this query\'s sort order, or an offset was also given.' );
			}
			$op     = 'ASC' === $dir ? '>' : '<';
			$where .= " AND (s.{$value} {$op} ? OR (s.{$value} = ? AND s.{$oid} {$op} ?))";
			array_push( $params, (string) $spec->after[0], (string) $spec->after[0], (int) $spec->after[1] );
		}
		// Compared with 1 rather than EXISTS, which the database may turn round and read the whole pivot set for.
		$in  = '(SELECT 1 FROM ' . $pivot . ' WHERE ' . implode( ' AND ', $left[0] ) . " AND {$oid} = s.{$oid}) = 1";
		$sql = "SELECT s.{$oid} FROM {$from} WHERE {$where} AND {$in} ORDER BY s.{$value} {$dir}, s.{$oid} {$dir}";
		if ( $spec->limit > 0 ) {
			$sql .= ' ' . $d->limit( $spec->limit, $spec->offset );
		}
		return new CompiledQuery(
			$sql,
			array_merge( $params, $left[1] ),
			// The index holds the field's values together; reading the pivot would look for one per object.
			$every ? "SELECT COUNT(*) AS c FROM {$from} WHERE {$whole[0]} AND {$in}" : "SELECT COUNT(*) AS c FROM {$pivot} WHERE " . implode( ' AND ', $all[0] ),
			$every ? array_merge( $whole[1], $left[1] ) : $all[1],
			array(
				'mode'     => 'text sort',
				'probes'   => $probes,
				'order'    => array( $f->name ),
				'driver'   => 'by_value (sort: ' . $f->name . ')',
				'narrowed' => count( $left[0] ) > 1,
				'joins'    => 0,
			),
			array(),
			$f
		);
	}

	/**
	 * Effective sort: the requested orders plus the object id tie-break (as core does with ID).
	 *
	 * @param QuerySpec                                 $spec   Query.
	 * @param array<string,array{0:string,1:DataTable}> $byName Slotted fields.
	 * @return array<int,array{0:string,1:string,2:string,3:string}> Column, direction, kind, requested field ('' for the tie-break).
	 * @throws UnsupportedQueryException When a sort field has no slot.
	 */
	private function sortPlan( QuerySpec $spec, array $byName ): array {
		$orders = array() === $spec->orders ? array( array( 'date', 'DESC' ) ) : $spec->orders;
		$plan   = array();
		$last   = 'ASC';
		$names  = array();
		foreach ( $orders as [ $field, $dir ] ) {
			if ( self::isTitle( $field, $byName ) ) {
				// Post title mirrored on the pivot (schema 9); callers check the schema version first.
				if ( function_exists( 'get_option' ) && ! Upgrader::isCurrent() ) {
					throw new UnsupportedQueryException( 'Sorting by title needs the NF database update.' );
				}
				[ $column, $kind ] = array( 'title', 'str' );
			} else {
				[ $column, $kind ] = $this->resolve( $field, $byName );
			}
			$dir     = 'DESC' === strtoupper( $dir ) ? 'DESC' : 'ASC';
			$last    = $dir;
			$names[] = $field;
			$plan[]  = array( $column, $dir, $kind, $field );
		}
		if ( ! in_array( 'ID', $names, true ) ) {
			$plan[] = array( 'object_id', $last, 'int', '' );
		}
		return $plan;
	}

	/**
	 * Pivot columns that make up a cursor for this query, in sort order (the last is the object id).
	 *
	 * @param QuerySpec                                                $spec  Query.
	 * @param array<string,array{name:string,table:DataTable,id?:int}> $slots Pivot slots.
	 * @return string[]
	 * @throws UnsupportedQueryException When a sort field has no slot.
	 */
	public function cursorColumns( QuerySpec $spec, array $slots ): array {
		return array_keys( $this->cursorKinds( $spec, $slots ) );
	}

	/**
	 * Cursor columns with their value kind ('int', 'str', 'dec' or 'date'), in sort order.
	 *
	 * @param QuerySpec                                                $spec  Query.
	 * @param array<string,array{name:string,table:DataTable,id?:int}> $slots Pivot slots.
	 * @return array<string,string>
	 * @throws UnsupportedQueryException When a sort field has no slot.
	 */
	public function cursorKinds( QuerySpec $spec, array $slots ): array {
		$byName = array();
		foreach ( $slots as $slot => $f ) {
			if ( ! str_starts_with( $slot, 'm' ) ) {
				$byName[ $f['name'] ] = array( $slot, $f['table'] );
			}
		}
		$out = array();
		foreach ( $this->sortPlan( $spec, self::named( $byName ) ) as $p ) {
			$out[ $p[0] ] = $p[2];
		}
		return $out;
	}

	/**
	 * One condition, mask or group, with its estimated share of the set and the pivot column it tests.
	 *
	 * @param Condition|MaskCondition|ConditionGroup                                                                                                                                                           $part   Part.
	 * @param array{slots:array<string,array{0:string,1:DataTable}>,masked:array<string,array{0:string,1:int}>,fields:array<string,FieldDef>,stats:array<string,array{rows:int,distinct:int}>,type:ObjectType} $in     What the parts resolve against.
	 * @param string[]                                                                                                                                                                                         $probes Fields read from their typed tables, appended to.
	 * @return array{0:string,1:array<int,scalar>,2:float,3:string|null}|null SQL, parameters, share and column; null when the part restricts nothing.
	 * @throws UnsupportedQueryException When it cannot be answered.
	 */
	private function part( Condition|MaskCondition|ConditionGroup $part, array $in, array &$probes ): ?array {
		$p = array();
		if ( $part instanceof ConditionGroup ) {
			$or    = 'OR' === $part->relation;
			$sql   = array();
			$share = $or ? 0.0 : 1.0;
			foreach ( $part->parts as $one ) {
				$one = $this->part( $one, $in, $probes );
				if ( null === $one ) {
					if ( $or ) {
						return null; // One part matches everything.
					}
					continue;
				}
				$sql[] = $one[0];
				$p     = array_merge( $p, $one[1] );
				$share = $or ? $share + $one[2] : $share * $one[2];
			}
			return array() === $sql ? null : array( '(' . implode( $or ? ' OR ' : ' AND ', $sql ) . ')', $p, min( 1.0, $share ), null );
		}
		$name = $part->field;
		if ( $part instanceof MaskCondition ) {
			if ( ! isset( $in['masked'][ $name ] ) ) {
				$probes[] = $name;
			}
			$sql = $this->mask( $part, $in['masked'], $in['fields'], $in['type'], $p );
			return null === $sql ? null : array( $sql, $p, 0.2, null );
		}
		$share = $this->share( $part->op, $part->value, $in['stats'][ $name ] ?? null );
		if ( in_array( $part->op, array( 'empty', 'not_empty' ), true ) ) {
			$probes[] = $name;
			return array( $this->savedEmpty( $part, $in['fields'], $in['type'], $p ), $p, $share, null );
		}
		if ( ! isset( self::CORE[ $name ] ) && ( ! isset( $in['slots'][ $name ] ) || DataTable::Str === $in['slots'][ $name ][1] ) && isset( $in['fields'][ $name ] ) ) {
			$probes[] = $name;
			return array( $this->probe( $part, $in['fields'][ $name ], $in['type'], $p ), $p, $share, null );
		}
		[ $column, $kind ] = $this->resolve( $name, $in['slots'] );
		$sql               = $this->chunked( $this->db->dialect()->quoteIdentifier( $column ), $part, $kind, $p );
		return null === $sql ? null : array( $sql, $p, $share, $column );
	}

	/**
	 * Whether an object holds a field saved empty: a marker in nfields_json.
	 *
	 * @param Condition              $c      Condition.
	 * @param array<string,FieldDef> $fields Fields by name.
	 * @param ObjectType             $type   Object type.
	 * @param array<int,scalar>      $params Parameters, appended to.
	 * @return string
	 * @throws UnsupportedQueryException For an unknown field.
	 */
	private function savedEmpty( Condition $c, array $fields, ObjectType $type, array &$params ): string {
		if ( ! isset( $fields[ $c->field ] ) || DataTable::Json === $fields[ $c->field ]->table ) {
			throw new UnsupportedQueryException( 'Field ' . esc_html( $c->field ) . ' has no empty marker.' );
		}
		$params = array_merge( $params, array( $type->value, $fields[ $c->field ]->id ) );
		$d      = $this->db->dialect();
		$oid    = $d->quoteIdentifier( 'object_id' );
		return $oid . ( 'empty' === $c->op ? ' IN' : ' NOT IN' ) . " (SELECT {$oid} FROM " . $this->db->table( 'nfields_json' ) . ' WHERE ' . $d->quoteIdentifier( 'object_type' ) . ' = ? AND ' . $d->quoteIdentifier( 'field_id' ) . ' = ? AND ' . $d->quoteIdentifier( 'row_id' ) . ' = 0)';
	}

	/**
	 * Estimated share of the pivot set a condition keeps (0-1), from the field's statistics.
	 *
	 * @param string                            $op    Operator.
	 * @param mixed                             $value Value.
	 * @param array{rows:int,distinct:int}|null $stat  Statistics or null.
	 * @return float
	 */
	private function share( string $op, mixed $value, ?array $stat ): float {
		$distinct = null !== $stat && $stat['distinct'] > 0 ? (float) $stat['distinct'] : 10.0;
		$count    = is_array( $value ) ? max( 1, count( $value ) ) : 1;
		return match ( $op ) {
			'='        => min( 1.0, 1.0 / $distinct ),
			'in'       => min( 1.0, $count / $distinct ),
			'between'  => 0.25,
			'<', '<=', '>', '>=' => 0.33,
			'null', 'empty' => 0.1,
			'prefix'   => 0.2,
			'not_in', '!=', 'not_null', 'not_empty' => 0.9,
			default    => 0.5,
		};
	}

	/**
	 * Any-of / all-of / none-of on a multi-valued field: one bitwise test on a bitmask slot, else typed-table probes.
	 *
	 * @param MaskCondition                       $m      Condition.
	 * @param array<string,array{0:string,1:int}> $masked Bitmask slots by field name: slot and field id.
	 * @param array<string,FieldDef>              $fields Fields by name.
	 * @param ObjectType                          $type   Object type.
	 * @param array<int,scalar>                   $params Parameters, appended to.
	 * @return string|null SQL, or null when the condition restricts nothing.
	 * @throws UnsupportedQueryException When the field cannot be tested.
	 */
	private function mask( MaskCondition $m, array $masked, array $fields, ObjectType $type, array &$params ): ?string {
		$values = array_values( array_unique( array_map( 'strval', $m->values ) ) );
		if ( count( $values ) > self::MAX_LIST ) {
			throw new UnsupportedQueryException( 'List too long.' );
		}
		if ( array() === $values ) {
			// Any of nothing matches nothing; all of / none of nothing restrict nothing.
			return 'any' === $m->mode ? '1 = 0' : null;
		}
		if ( isset( $masked[ $m->field ] ) ) {
			[ $slot, $fieldId ] = $masked[ $m->field ];
			if ( null === $this->dictionary || $fieldId <= 0 ) {
				throw new UnsupportedQueryException( 'Bitmask conditions need the dictionary and the field id.' );
			}
			$bits     = array();
			$fallback = false;
			foreach ( $values as $v ) {
				$bit = $this->dictionary->findBit( $fieldId, $v );
				if ( null === $bit ) {
					if ( $this->dictionary->overflowPossible( $fieldId, $v ) ) {
						// The value may live only in the typed table (over 64 values, or over 191 chars): probe it.
						$fallback = true;
						break;
					}
					if ( 'all' === $m->mode ) {
						return '1 = 0'; // A value that has no bit is on no object.
					}
					continue;
				}
				$bits[ $bit ] = true;
			}
			if ( ! $fallback && array() === $bits ) {
				return 'any' === $m->mode ? '1 = 0' : null;
			}
			if ( isset( $bits[ Dictionary::MAX_BIT ] ) && 'all' === $m->mode && ! $fallback ) {
				throw new UnsupportedQueryException( 'An all-of test on bit 63 is not supported.' );
			}
			if ( ! $fallback ) {
				$mask = 0;
				foreach ( array_keys( $bits ) as $bit ) {
					$mask |= 1 << $bit;
				}
				return $this->db->dialect()->mask( $slot, $mask, $m->mode );
			}
		}
		if ( ! isset( $fields[ $m->field ] ) || ! $fields[ $m->field ]->multi ) {
			throw new UnsupportedQueryException( 'Field ' . esc_html( $m->field ) . ' is not a multi-valued field.' );
		}
		$f = $fields[ $m->field ];
		if ( 'all' === $m->mode ) {
			$parts = array();
			foreach ( $values as $v ) {
				$parts[] = $this->probe( new Condition( $m->field, '=', $v ), $f, $type, $params );
			}
			return implode( ' AND ', $parts );
		}
		return $this->probe( new Condition( $m->field, 'any' === $m->mode ? 'in' : 'not_in', $values ), $f, $type, $params );
	}

	/**
	 * `EXISTS` on nfields_row_pivot for one Series: every condition holds on the same row.
	 *
	 * @param RowCondition                                                                              $r        Condition.
	 * @param array<string,array{id:int,slots:array<string,array{name:string,table:DataTable,id:int}>}> $rowSlots Row slots per Series name.
	 * @param int                                                                                       $pivotId  Pivot set.
	 * @param string                                                                                    $outer    Outer (object pivot) table name.
	 * @param array<int,scalar>                                                                         $params   Parameters, appended to.
	 * @return string
	 * @throws UnsupportedQueryException When a sub-field has no row slot.
	 */
	private function rowExists( RowCondition $r, array $rowSlots, int $pivotId, string $outer, array &$params ): string {
		if ( ! isset( $rowSlots[ $r->series ] ) ) {
			throw new UnsupportedQueryException( 'Series ' . esc_html( $r->series ) . ' has no row-pivot slots.' );
		}
		$d      = $this->db->dialect();
		$series = $rowSlots[ $r->series ];
		$byName = array();
		foreach ( $series['slots'] as $slot => $f ) {
			$byName[ $f['name'] ] = array( $slot, $f['table'], $f['id'] );
		}
		$oid   = $d->quoteIdentifier( 'object_id' );
		$inner = array( $pivotId, $series['id'] );
		$parts = array( $d->quoteIdentifier( 'pivot_id' ) . ' = ?', $d->quoteIdentifier( 'field_id' ) . ' = ?', "{$oid} = {$outer}.{$oid}" );
		foreach ( $r->conditions as $c ) {
			if ( ! isset( $byName[ $c->field ] ) ) {
				throw new UnsupportedQueryException( 'Sub-field ' . esc_html( $c->field ) . ' has no row slot.' );
			}
			[ $slot, $table, $fieldId ] = $byName[ $c->field ];
			$col                        = $d->quoteIdentifier( $slot );
			$kind                       = match ( $table ) {
				DataTable::Int  => 'int',
				DataTable::Dec  => 'dec',
				DataTable::Date => 'date',
				DataTable::Str  => 'dict',
				default         => throw new UnsupportedQueryException( 'Sub-field ' . esc_html( $c->field ) . ' cannot be filtered.' ),
			};
			$sql = 'dict' === $kind ? $this->dictPredicate( $col, $c, $fieldId, $inner ) : $this->predicate( $col, $c, $kind, $inner );
			if ( null !== $sql ) {
				$parts[] = $sql;
			}
		}
		$params = array_merge( $params, $inner );
		return 'EXISTS (SELECT 1 FROM ' . $this->db->table( 'nfields_row_pivot' ) . ' WHERE ' . implode( ' AND ', $parts ) . ')';
	}

	/**
	 * Equality-style predicate on a dictionary slot: values become dictionary ids (read only).
	 *
	 * @param string            $col     Quoted column.
	 * @param Condition         $c       Condition.
	 * @param int               $fieldId Field id (dictionary scope).
	 * @param array<int,scalar> $params  Parameters, appended to.
	 * @return string|null
	 * @throws UnsupportedQueryException When the operator is not an equality test.
	 */
	private function dictPredicate( string $col, Condition $c, int $fieldId, array &$params ): ?string {
		if ( ! in_array( $c->op, array( '=', '!=', 'in', 'not_in', 'null', 'not_null' ), true ) ) {
			throw new UnsupportedQueryException( 'Only equality is supported on string sub-fields.' );
		}
		if ( 'null' === $c->op || 'not_null' === $c->op ) {
			return $this->predicate( $col, $c, 'int', $params );
		}
		if ( null === $this->dictionary ) {
			throw new UnsupportedQueryException( 'String conditions need the dictionary.' );
		}
		$list = is_array( $c->value ) ? array_values( $c->value ) : array( $c->value );
		if ( count( $list ) > self::MAX_LIST ) {
			throw new UnsupportedQueryException( 'List too long.' );
		}
		$ids = array();
		foreach ( $list as $v ) {
			if ( ! is_scalar( $v ) ) {
				throw new UnsupportedQueryException( 'Value must be scalar.' );
			}
			$id = Dictionary::fits( (string) $v ) ? $this->dictionary->find( $fieldId, (string) $v ) : null;
			if ( null !== $id ) {
				$ids[] = $id;
			}
		}
		$positive = in_array( $c->op, array( '=', 'in' ), true );
		if ( array() === $ids ) {
			// Unknown values match no row; "not" them and every row that has a value matches.
			return $positive ? '1 = 0' : "{$col} IS NOT NULL";
		}
		return $this->predicate( $col, new Condition( $c->field, $positive ? 'in' : 'not_in', $ids ), 'int', $params );
	}

	/**
	 * Like predicate(), but an ID list longer than MAX_LIST is split into chunks: OR of IN lists, AND of NOT IN lists.
	 *
	 * Lists of core object IDs come from the core side (search, taxonomy) and can be long.
	 *
	 * @param string            $expr   Quoted column.
	 * @param Condition         $c      Condition.
	 * @param string            $kind   int|dec|date|str.
	 * @param array<int,scalar> $params Parameters, appended to.
	 * @return string|null SQL, or null when the condition restricts nothing.
	 */
	private function chunked( string $expr, Condition $c, string $kind, array &$params ): ?string {
		if ( 'ID' !== $c->field || ! in_array( $c->op, array( 'in', 'not_in' ), true ) || ! is_array( $c->value ) || count( $c->value ) <= self::MAX_LIST ) {
			return $this->predicate( $expr, $c, $kind, $params );
		}
		$parts = array();
		foreach ( array_chunk( array_values( $c->value ), self::MAX_LIST ) as $chunk ) {
			$parts[] = $this->predicate( $expr, new Condition( $c->field, $c->op, $chunk ), $kind, $params );
		}
		return '(' . implode( 'in' === $c->op ? ' OR ' : ' AND ', $parts ) . ')';
	}

	/**
	 * Predicate on one value expression, binding values in order.
	 *
	 * @param string            $expr   Quoted column.
	 * @param Condition         $c      Condition (null / not_null are handled by the caller for probes).
	 * @param string            $kind   int|dec|date|str.
	 * @param array<int,scalar> $params Parameters, appended to.
	 * @return string|null SQL, or null when the condition restricts nothing.
	 * @throws UnsupportedQueryException When the value does not fit.
	 */
	private function predicate( string $expr, Condition $c, string $kind, array &$params ): ?string {
		switch ( $c->op ) {
			case 'null':
				return "{$expr} IS NULL";
			case 'not_null':
				return "{$expr} IS NOT NULL";
			case 'prefix':
				if ( 'str' !== $kind || ! is_string( $c->value ) || '' === $c->value || mb_strlen( $c->value ) > 191 ) {
					throw new UnsupportedQueryException( 'prefix needs a string field and a value of 1 to 191 characters.' );
				}
				return $this->db->dialect()->prefixMatch( $expr, $c->value, $params );
			case 'between':
				$pair = is_array( $c->value ) ? array_values( $c->value ) : array();
				if ( 2 !== count( $pair ) ) {
					throw new UnsupportedQueryException( 'between needs two values.' );
				}
				$params[] = $this->value( $kind, $pair[0] );
				$params[] = $this->value( $kind, $pair[1] );
				return "{$expr} BETWEEN ? AND ?";
			case 'in':
			case 'not_in':
				$list = is_array( $c->value ) ? array_values( $c->value ) : array();
				if ( count( $list ) > self::MAX_LIST ) {
					throw new UnsupportedQueryException( 'List too long.' );
				}
				if ( array() === $list ) {
					// Empty IN matches nothing; empty NOT IN matches everything.
					return 'in' === $c->op ? '1 = 0' : null;
				}
				foreach ( $list as $v ) {
					$params[] = $this->value( $kind, $v );
				}
				return $expr . ( 'in' === $c->op ? ' IN (' : ' NOT IN (' ) . implode( ', ', array_fill( 0, count( $list ), '?' ) ) . ')';
			default:
				if ( is_array( $c->value ) || null === $c->value ) {
					throw new UnsupportedQueryException( 'Comparison needs a scalar value.' );
				}
				$params[] = $this->value( $kind, $c->value );
				return "{$expr} {$c->op} ?";
		}
	}

	/**
	 * Semi-join probe of a field's typed table, by primary key, for a field with no pivot slot.
	 *
	 * Single-valued: the object must hold a row that satisfies the predicate (so `!=` needs the field to exist,
	 * as WP_Query does). Multi-valued: `any` semantics for = in < <= > >= between; `!=` and `not_in` mean
	 * "no value matches" (NOT IN). `null` means the field has no row; `not_null` that it has one.
	 *
	 * @param Condition         $c      Condition.
	 * @param FieldDef          $f      Field.
	 * @param ObjectType        $type   Object type.
	 * @param array<int,scalar> $params Parameters, appended to.
	 * @return string
	 * @throws UnsupportedQueryException When the field's table cannot be probed.
	 */
	private function probe( Condition $c, FieldDef $f, ObjectType $type, array &$params ): string {
		if ( 0 !== $f->parentId ) {
			throw new UnsupportedQueryException( 'Sub-fields are queried with whereRow (WP 3.1c).' );
		}
		$d    = $this->db->dialect();
		$kind = match ( $f->table ) {
			DataTable::Int  => 'int',
			DataTable::Dec  => 'dec',
			DataTable::Date => 'date',
			DataTable::Str  => 'str',
			default         => throw new UnsupportedQueryException( 'Field ' . esc_html( $f->name ) . ' cannot be filtered.' ),
		};
		$oid  = $d->quoteIdentifier( 'object_id' );
		$val  = $d->quoteIdentifier( 'value' );
		$base = $d->quoteIdentifier( 'object_type' ) . ' = ? AND ' . $d->quoteIdentifier( 'field_id' ) . ' = ?';
		$tbl  = $this->db->table( 'nfields_' . $f->table->value );

		$negate = false;
		if ( 'null' === $c->op || 'not_null' === $c->op ) {
			$negate = 'null' === $c->op;
			$params = array_merge( $params, array( $type->value, $f->id ) );
			return "{$oid} " . ( $negate ? 'NOT IN' : 'IN' ) . " (SELECT {$oid} FROM {$tbl} WHERE {$base})";
		}

		$cond = $c;
		if ( $f->multi && ( '!=' === $c->op || 'not_in' === $c->op ) ) {
			// None of the values may match: negate the positive form.
			$negate = true;
			$cond   = new Condition( $c->field, '!=' === $c->op ? '=' : 'in', $c->value );
		}
		$inner = array( $type->value, $f->id );
		$sql   = $this->predicate( $val, $cond, $kind, $inner );
		if ( null === $sql ) {
			// Empty NOT IN: restricts nothing.
			return '1 = 1';
		}
		if ( 'str' === $kind ) {
			if ( ! in_array( $cond->op, array( '=', '!=', 'in', 'not_in', 'prefix' ), true ) ) {
				throw new UnsupportedQueryException( 'Only equality and prefix are supported on string fields.' );
			}
			foreach ( is_array( $cond->value ) ? $cond->value : array( $cond->value ) as $v ) {
				if ( is_scalar( $v ) && mb_strlen( (string) $v ) > 191 ) {
					throw new UnsupportedQueryException( 'String longer than the 191-character index prefix.' );
				}
			}
		}
		$params = array_merge( $params, $inner );
		return "{$oid} " . ( $negate ? 'NOT IN' : 'IN' ) . " (SELECT {$oid} FROM {$tbl} WHERE {$base} AND {$sql})";
	}

	/**
	 * Column and value kind for a field name.
	 *
	 * @param string                                    $field  Field or core column name.
	 * @param array<string,array{0:string,1:DataTable}> $byName Slotted fields.
	 * @return array{0:string,1:string} Column, kind (int|dec|date).
	 * @throws UnsupportedQueryException When the field is not in the pivot.
	 */
	private function resolve( string $field, array $byName ): array {
		if ( isset( self::CORE[ $field ] ) ) {
			return self::CORE[ $field ];
		}
		if ( ! isset( $byName[ $field ] ) ) {
			throw new UnsupportedQueryException( 'Field ' . esc_html( $field ) . ' has no pivot slot.' );
		}
		[ $slot, $table ] = $byName[ $field ];
		$kind             = match ( $table ) {
			DataTable::Int  => 'int',
			DataTable::Dec  => 'dec',
			DataTable::Date => 'date',
			default         => throw new UnsupportedQueryException( 'Field ' . esc_html( $field ) . ' is not a numeric or date slot.' ),
		};
		return array( $slot, $kind );
	}

	/**
	 * Bound value in the column's type, converted explicitly (never relying on implicit casts).
	 *
	 * @param string $kind  int|dec|date|str.
	 * @param mixed  $value Raw value.
	 * @return int|string
	 * @throws UnsupportedQueryException When the value does not fit the type.
	 */
	private function value( string $kind, mixed $value ): int|string {
		if ( is_bool( $value ) ) {
			$value = (int) $value;
		}
		if ( ! is_scalar( $value ) ) {
			throw new UnsupportedQueryException( 'Value must be scalar.' );
		}
		$raw = trim( (string) $value );
		switch ( $kind ) {
			case 'int':
				if ( 1 !== preg_match( '/^-?\d+$/', $raw ) ) {
					throw new UnsupportedQueryException( 'Not an integer.' );
				}
				if ( strlen( ltrim( $raw, '-' ) ) > 18 ) {
					throw new UnsupportedQueryException( 'Integer out of range.' );
				}
				return (int) $raw;
			case 'str':
				return (string) $value;
			case 'dec':
				if ( 1 !== preg_match( '/^-?\d+(\.\d+)?$/', $raw ) ) {
					throw new UnsupportedQueryException( 'Not a number.' );
				}
				return $raw;
			default:
				// Date: Y-m-d, Y-m-d H:i[:s], or ACF's Ymd.
				if ( 1 === preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $raw, $m ) ) {
					return "{$m[1]}-{$m[2]}-{$m[3]} 00:00:00";
				}
				if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
					return $raw . ' 00:00:00';
				}
				if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $raw ) ) {
					$raw = str_replace( 'T', ' ', $raw );
					return strlen( $raw ) === 16 ? $raw . ':00' : $raw;
				}
				throw new UnsupportedQueryException( 'Not a date.' );
		}
	}
}

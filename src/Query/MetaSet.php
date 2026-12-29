<?php
/**
 * Exact answers to any meta_query on NF fields, as sets of object IDs (WP 3.24).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Query;

use NFields\Backend\BackendInterface;
use NFields\Storage\DataTable;
use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.SlowDBQuery -- core clauses are passed on to core; nothing here reads wp_postmeta for an NF field.

/**
 * The compiler answers the shapes the pivot is built for. This class answers the rest: OR and nested groups, named
 * clauses, LIKE and REGEXP, text ranges, casts, several post types, and fields saved empty (ACF keeps a `''` meta row,
 * which `!=`, EXISTS and sorting see). Each clause becomes a set of IDs, read from NF's value tables for an NF field and
 * from core for any other key; AND, OR and NOT EXISTS combine the sets.
 */
final class MetaSet {

	/**
	 * IDs per statement.
	 */
	private const CHUNK = 1000;

	/**
	 * Length at which an nfields_str value is a prefix of the full text in nfields_text (mirrors Store).
	 */
	private const STR_MAX = 191;

	/**
	 * Comparisons the database answers on a text value (its collation decides, as in core).
	 */
	private const SQL_OPS = array( '=', '!=', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN' );

	/**
	 * Values read for this evaluation: `name|types` => ID => meta string, in value order.
	 *
	 * @var array<string,array<int,string>>
	 */
	private array $values = array();

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db      Backend.
	 * @param QueryContext     $context Field lookups and reads.
	 * @param \Closure|null    $meta    Raw meta strings of a field: fn( int[] $ids, string $name ): array<int,string>; default the meta API.
	 */
	public function __construct( private BackendInterface $db, private QueryContext $context, private ?\Closure $meta = null ) {}

	/**
	 * Forget the values read so far (they are only valid within one query).
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->values = array();
	}

	/**
	 * Evaluate a sanitized meta_query tree (WP_Meta_Query::$queries).
	 *
	 * @param array<mixed> $tree  Tree.
	 * @param string[]     $types Post types the query can reach.
	 * @return array{ids:array<int,true>,not:bool} The IDs, or with `not` every object except them.
	 * @throws UnsupportedQueryException When a clause cannot be answered exactly.
	 */
	public function evaluate( array $tree, array $types ): array {
		$or  = 'OR' === strtoupper( (string) ( $tree['relation'] ?? 'AND' ) );
		$set = null;
		foreach ( $tree as $k => $part ) {
			if ( 'relation' === $k || ! is_array( $part ) ) {
				continue;
			}
			$one = isset( $part['key'] ) || isset( $part['value'] ) ? $this->clause( $part, $types ) : $this->evaluate( $part, $types );
			$set = null === $set ? $one : ( $or ? self::either( $set, $one ) : self::both( $set, $one ) );
		}
		return $set ?? array(
			'ids' => array(),
			'not' => true,
		);
	}

	/**
	 * Intersection of two sets.
	 *
	 * @param array{ids:array<int,true>,not:bool} $a Set.
	 * @param array{ids:array<int,true>,not:bool} $b Set.
	 * @return array{ids:array<int,true>,not:bool}
	 */
	private static function both( array $a, array $b ): array {
		if ( $a['not'] && $b['not'] ) {
			$ids = $a['ids'] + $b['ids'];
		} elseif ( $a['not'] ) {
			$ids = array_diff_key( $b['ids'], $a['ids'] );
		} elseif ( $b['not'] ) {
			$ids = array_diff_key( $a['ids'], $b['ids'] );
		} else {
			$ids = array_intersect_key( $a['ids'], $b['ids'] );
		}
		return array(
			'ids' => $ids,
			'not' => $a['not'] && $b['not'],
		);
	}

	/**
	 * Union of two sets (by De Morgan).
	 *
	 * @param array{ids:array<int,true>,not:bool} $a Set.
	 * @param array{ids:array<int,true>,not:bool} $b Set.
	 * @return array{ids:array<int,true>,not:bool}
	 */
	private static function either( array $a, array $b ): array {
		$a['not']   = ! $a['not'];
		$b['not']   = ! $b['not'];
		$out        = self::both( $a, $b );
		$out['not'] = ! $out['not'];
		return $out;
	}

	/**
	 * Evaluate one clause.
	 *
	 * @param array<string,mixed> $clause Clause.
	 * @param string[]            $types  Post types.
	 * @return array{ids:array<int,true>,not:bool}
	 * @throws UnsupportedQueryException When it cannot be answered exactly.
	 */
	private function clause( array $clause, array $types ): array {
		$key         = $clause['key'] ?? null;
		$compare_key = strtoupper( (string) ( $clause['compare_key'] ?? ( is_array( $key ) ? 'IN' : '=' ) ) );
		if ( ! is_string( $key ) || ! in_array( $compare_key, array( '=', 'IN' ), true ) ) {
			if ( is_array( $key ) && array() === array_filter( $key, fn( $k ): bool => is_string( $k ) && array() !== $this->owners( $k, $types ) ) ) {
				return self::set( $this->coreIds( $clause, $types ) );
			}
			throw new UnsupportedQueryException( 'A meta_query clause on several keys.' );
		}
		$c = self::normalise( $clause );
		if ( 'NOT EXISTS' === $c['compare'] ) {
			$exists     = array(
				'key'     => $key,
				'compare' => 'EXISTS',
			);
			$set        = $this->clause( $exists, $types );
			$set['not'] = true;
			return $set;
		}
		$groups = $this->owners( $key, $types );
		$rest   = array_values( array_diff( $types, array_merge( array(), ...array_column( $groups, 'types' ) ) ) );
		$ids    = array() === $rest ? array() : $this->coreIds( $clause, $rest );
		foreach ( $groups as $g ) {
			$found = array();
			$held  = array();
			foreach ( $g['fields'] as $i => $field ) {
				// An object's value is the first field's it holds.
				$found += array_diff_key( $this->fieldIds( $field, $c ), $held );
				if ( isset( $g['fields'][ $i + 1 ] ) ) {
					$held += $this->holders( $field );
				}
			}
			// With several types in the query, a field answers for its own types only: an object of another type may hold a value too.
			$ids += count( $types ) > count( $g['types'] ) ? $this->ofTypes( $found, $g['types'] ) : $found;
		}
		return self::set( $ids );
	}

	/**
	 * A plain set.
	 *
	 * @param array<int,true> $ids IDs.
	 * @return array{ids:array<int,true>,not:bool}
	 */
	private static function set( array $ids ): array {
		return array(
			'ids' => $ids,
			'not' => false,
		);
	}

	/**
	 * The NF fields a key stands for, with the post types each answers for.
	 *
	 * @param string   $key   Meta key.
	 * @param string[] $types Post types.
	 * @return array<string,array{types:string[],fields:array<int,array<string,mixed>>}>
	 */
	private function owners( string $key, array $types ): array {
		$out = array();
		foreach ( $types as $type ) {
			$fields = $this->context->fieldsNamed( $key, $type );
			if ( array() === $fields ) {
				continue;
			}
			$id                    = implode( ',', array_column( $fields, 'field_id' ) );
			$out[ $id ]['fields']  = $fields;
			$out[ $id ]['types'][] = $type;
		}
		return $out;
	}

	/**
	 * Whether `''` matches a clause.
	 *
	 * @param array<string,mixed> $clause Clause.
	 * @return bool|null Null when the clause cannot be compared.
	 */
	public function matchesEmpty( array $clause ): ?bool {
		$c = self::normalise( $clause );
		if ( in_array( $c['compare'], array( 'EXISTS', 'NOT EXISTS' ), true ) ) {
			return 'EXISTS' === $c['compare'];
		}
		if ( is_array( $c['value'] ) && count( $c['value'] ) < ( in_array( $c['compare'], array( 'BETWEEN', 'NOT BETWEEN' ), true ) ? 2 : 1 ) ) {
			return null;
		}
		return $this->matches( '', $c );
	}

	/**
	 * Comparison of a clause, as WP_Meta_Query reads it.
	 *
	 * @param array<string,mixed> $clause Clause.
	 * @return array{compare:string,cast:string,value:mixed}
	 */
	private static function normalise( array $clause ): array {
		$has     = array_key_exists( 'value', $clause );
		$value   = $clause['value'] ?? null;
		$compare = isset( $clause['compare'] ) ? strtoupper( (string) $clause['compare'] ) : ( is_array( $value ) ? 'IN' : '=' );
		if ( ! in_array( $compare, array_merge( self::SQL_OPS, array( 'EXISTS', 'NOT EXISTS', 'REGEXP', 'NOT REGEXP', 'RLIKE' ) ), true ) ) {
			$compare = '=';
		}
		if ( 'NOT EXISTS' !== $compare ) {
			if ( ! $has || null === $value ) {
				$compare = 'EXISTS';
			} elseif ( 'EXISTS' === $compare ) {
				$compare = '=';
			}
		}
		if ( in_array( $compare, array( 'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN' ), true ) ) {
			if ( ! is_array( $value ) ) {
				$value = preg_split( '/[,\s]+/', (string) $value );
			}
			$value = array_values( array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) ) );
		} elseif ( is_array( $value ) ) {
			$value = '';
		} else {
			$value = trim( (string) $value );
		}
		return array(
			'compare' => $compare,
			'cast'    => ( new \WP_Meta_Query() )->get_cast_for_type( (string) ( $clause['type'] ?? '' ) ),
			'value'   => $value,
		);
	}

	/**
	 * Objects whose value of a field matches.
	 *
	 * @param array<string,mixed>                           $field Field row.
	 * @param array{compare:string,cast:string,value:mixed} $c     Comparison.
	 * @return array<int,true>
	 * @throws UnsupportedQueryException When the field cannot be compared.
	 */
	private function fieldIds( array $field, array $c ): array {
		if ( 'EXISTS' === $c['compare'] ) {
			return $this->holders( $field );
		}
		if ( in_array( $c['compare'], array( 'BETWEEN', 'NOT BETWEEN' ), true ) && count( $c['value'] ) < 2 ) {
			throw new UnsupportedQueryException( 'BETWEEN needs two values.' );
		}
		if ( in_array( $c['compare'], array( 'IN', 'NOT IN' ), true ) && array() === $c['value'] ) {
			throw new UnsupportedQueryException( 'An empty IN list.' );
		}
		$expr = $this->textOf( $field );
		// LIKE is refused on PostgreSQL's nondeterministic collation, so there the contains test runs in PHP (fold() matches the collation).
		$like = in_array( $c['compare'], array( 'LIKE', 'NOT LIKE' ), true ) && 'mysql' !== $this->db->name();
		if ( null === $expr || $like || 'CHAR' !== $c['cast'] || ! in_array( $c['compare'], self::SQL_OPS, true ) ) {
			$out = array();
			foreach ( $this->fieldValues( $field ) as $id => $v ) {
				if ( $this->matches( $v, $c ) ) {
					$out[ $id ] = true;
				}
			}
			return $out;
		}
		list( $cond, $params ) = self::condition( $expr, $c );
		$table                 = (string) $field['data_table'];
		$out                   = $this->idsWhere( 'nfields_' . $table, $field, $cond, $params );
		if ( 'str' === $table ) {
			// Long text: nfields_str holds a prefix, so nfields_text decides.
			$long = $this->idsWhere( 'nfields_text', $field );
			if ( array() !== $long ) {
				$out = array_diff_key( $out, $long ) + $this->idsWhere( 'nfields_text', $field, $cond, $params );
			}
		}
		foreach ( $this->untyped( $field ) as $id => $v ) {
			unset( $out[ $id ] );
			if ( $this->matches( $v, $c ) ) {
				$out[ $id ] = true;
			}
		}
		return $out;
	}

	/**
	 * SQL for a comparison of a text expression.
	 *
	 * @param string                                        $expr Expression.
	 * @param array{compare:string,cast:string,value:mixed} $c    Comparison.
	 * @return array{0:string,1:array<int,string>}
	 */
	private static function condition( string $expr, array $c ): array {
		global $wpdb;
		switch ( $c['compare'] ) {
			case 'LIKE':
			case 'NOT LIKE':
				return array( "{$expr} {$c['compare']} ?", array( '%' . $wpdb->esc_like( $c['value'] ) . '%' ) );
			case 'IN':
			case 'NOT IN':
				return array( "{$expr} {$c['compare']} (" . implode( ', ', array_fill( 0, count( $c['value'] ), '?' ) ) . ')', $c['value'] );
			case 'BETWEEN':
			case 'NOT BETWEEN':
				return array( "{$expr} {$c['compare']} ? AND ?", array( $c['value'][0], $c['value'][1] ) );
			case '!=':
				return array( "{$expr} <> ?", array( $c['value'] ) );
			default:
				return array( "{$expr} {$c['compare']} ?", array( $c['value'] ) );
		}
	}

	/**
	 * The SQL text of a field's value as its meta string, or null when only PHP can build it.
	 *
	 * @param array<string,mixed> $field Field row.
	 * @return string|null
	 */
	private function textOf( array $field ): ?string {
		if ( 1 === (int) $field['multi'] ) {
			return null;
		}
		$text = $this->db->dialect()->cast( 'value', 'str' );
		return match ( $this->context->kindOf( $field ) ) {
			'text'     => 'value',
			'number', 'datetime' => $text,
			'decimal'  => "TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM {$text}))", // The column pads to its scale.
			'date'     => "REPLACE(SUBSTR({$text}, 1, 10), '-', '')",
			default    => null,
		};
	}

	/**
	 * Objects with a top-level row of a field in a value table.
	 *
	 * @param string              $table  Logical table.
	 * @param array<string,mixed> $field  Field row.
	 * @param string              $cond   Extra condition.
	 * @param array<int,string>   $params Its values.
	 * @return array<int,true>
	 */
	private function idsWhere( string $table, array $field, string $cond = '', array $params = array() ): array {
		$sql  = 'SELECT DISTINCT object_id FROM ' . $this->db->table( $table ) . ' WHERE object_type = ? AND field_id = ?';
		$sql .= 'nfields_rows' === $table ? ' AND parent_row_id = 0' : ' AND row_id = 0';
		if ( '' !== $cond ) {
			$sql .= ' AND ' . $cond;
		}
		$rows = $this->context->read( $sql, array_merge( array( ObjectType::Post->value, (int) $field['field_id'] ), $params ) );
		return array_fill_keys( array_map( 'intval', array_column( $rows, 'object_id' ) ), true );
	}

	/**
	 * Objects that hold a field, saved empty included (ACF keeps a meta row for it).
	 *
	 * @param array<string,mixed> $field Field row.
	 * @return array<int,true>
	 * @throws UnsupportedQueryException For a group, which has no value of its own.
	 */
	private function holders( array $field ): array {
		$table = DataTable::from( (string) $field['data_table'] );
		if ( DataTable::None === $table ) {
			throw new UnsupportedQueryException( 'A group field has no value of its own.' );
		}
		$out = $this->idsWhere( $table->table(), $field );
		return DataTable::Json === $table ? $out : $out + $this->idsWhere( 'nfields_json', $field );
	}

	/**
	 * Values of a scalar field kept outside its typed table: `''` where it was saved empty, or an array as core stores it.
	 *
	 * @param array<string,mixed> $field Field row.
	 * @return array<int,string>
	 */
	private function untyped( array $field ): array {
		if ( 'json' === $field['data_table'] || ! QueryContext::hasUntyped( (int) $field['field_id'] ) ) {
			return array();
		}
		$out  = array();
		$rows = $this->context->read(
			'SELECT object_id, value FROM ' . $this->db->table( 'nfields_json' ) . ' WHERE object_type = ? AND field_id = ? AND row_id = 0 AND position = 0',
			array( ObjectType::Post->value, (int) $field['field_id'] )
		);
		foreach ( $rows as $r ) {
			$out[ (int) $r['object_id'] ] = self::text( DataTable::Json->fromDb( (string) $r['value'] ) );
		}
		return $out;
	}

	/**
	 * A meta value as the string core keeps.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) || null === $value ? (string) $value : (string) maybe_serialize( $value );
	}

	/**
	 * Every object's meta string of a field, in value order as the database sorts text.
	 *
	 * @param array<string,mixed> $field Field row.
	 * @return array<int,string>
	 * @throws UnsupportedQueryException For a group.
	 */
	private function fieldValues( array $field ): array {
		$memo = get_current_blog_id() . '|' . $field['field_id'];
		if ( isset( $this->values[ $memo ] ) ) {
			return $this->values[ $memo ];
		}
		$expr = $this->textOf( $field );
		$out  = array();
		if ( null === $expr ) {
			foreach ( array_chunk( array_keys( $this->holders( $field ) ), self::CHUNK ) as $ids ) {
				$out += $this->metaOf( $ids, $field );
			}
			uasort( $out, self::order( ... ) );
		} else {
			$params = array( ObjectType::Post->value, (int) $field['field_id'] );
			$where  = ' WHERE object_type = ? AND field_id = ? AND row_id = 0 AND position = 0';
			$long   = false;
			foreach ( $this->context->read( 'SELECT object_id, ' . $expr . ' AS v FROM ' . $this->db->table( 'nfields_' . $field['data_table'] ) . $where . ' ORDER BY v, object_id', $params ) as $r ) {
				$out[ (int) $r['object_id'] ] = (string) $r['v'];
				$long                         = $long || ( 'str' === $field['data_table'] && mb_strlen( (string) $r['v'] ) >= self::STR_MAX );
			}
			if ( $long ) {
				$prefix = $out;
				foreach ( $this->context->read( 'SELECT object_id, value AS v FROM ' . $this->db->table( 'nfields_text' ) . $where, $params ) as $r ) {
					if ( isset( $out[ (int) $r['object_id'] ] ) ) {
						$out[ (int) $r['object_id'] ] = (string) $r['v'];
					}
				}
				// Sorted by the 191-character prefix so far: sort each run of one prefix by the full text.
				$sorted = array();
				$run    = array();
				$last   = null;
				foreach ( $out as $id => $v ) {
					if ( null !== $last && $prefix[ $id ] !== $last ) {
						uasort( $run, self::order( ... ) );
						$sorted += $run;
						$run     = array();
					}
					$run[ $id ] = $v;
					$last       = $prefix[ $id ];
				}
				uasort( $run, self::order( ... ) );
				$out = $sorted + $run;
			}
			$empty  = array();
			$arrays = array();
			foreach ( $this->untyped( $field ) as $id => $v ) {
				if ( '' === $v ) {
					$empty[ $id ] = $v;
				} else {
					$arrays[ $id ] = $v;
				}
			}
			if ( array() !== $arrays ) {
				// Serialized arrays go where their text sorts among the rest.
				uasort( $arrays, self::order( ... ) );
				$merged = array();
				foreach ( $out as $id => $v ) {
					while ( array() !== $arrays && self::order( (string) reset( $arrays ), $v ) < 0 ) {
						$at            = (int) key( $arrays );
						$merged[ $at ] = $arrays[ $at ];
						unset( $arrays[ $at ] );
					}
					$merged[ $id ] = $v;
				}
				$out = $merged + $arrays;
			}
			$out = $empty + $out; // '' sorts first.
		}
		$this->values[ $memo ] = $out;
		return $out;
	}

	/**
	 * Meta strings of a field, read in one go where it has a value table, else through the meta API.
	 *
	 * @param int[]               $ids   Object IDs.
	 * @param array<string,mixed> $field Field row.
	 * @return array<int,string>
	 */
	private function metaOf( array $ids, array $field ): array {
		$name = (string) $field['field_name'];
		if ( null !== $this->meta ) {
			return ( $this->meta )( $ids, $name );
		}
		if ( ! in_array( $field['data_table'], array( 'rows', 'json' ), true ) ) {
			return $this->context->metaStrings( $ids, $field );
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = self::text( get_post_meta( $id, $name, true ) );
		}
		return $out;
	}

	/**
	 * Objects of some post types among a set.
	 *
	 * @param array<int,true> $ids   IDs.
	 * @param string[]        $types Post types.
	 * @return array<int,true>
	 */
	private function ofTypes( array $ids, array $types ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( array_keys( $ids ), self::CHUNK ) as $chunk ) {
			$sql  = "SELECT ID FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			$rows = $wpdb->get_col( $wpdb->prepare( $sql, array_merge( $chunk, array_values( $types ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$out += array_fill_keys( array_map( 'intval', $rows ), true );
		}
		return $out;
	}

	/**
	 * Objects matching a clause on a key NF does not own, asked of core.
	 *
	 * @param array<string,mixed> $clause Clause.
	 * @param string[]            $types  Post types.
	 * @return array<int,true>
	 */
	private function coreIds( array $clause, array $types ): array {
		$query = new \WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => array_values( get_post_stati() ),
				'meta_query'             => array( $clause ),
				'fields'                 => 'ids',
				'orderby'                => 'none',
				'nopaging'               => true,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- NF's own lookup inside a query: filters of the outer query must not change it.
				'nfields_mode'           => 'core-side',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return array_fill_keys( array_map( 'intval', $query->posts ), true );
	}

	/**
	 * Sort IDs as core sorts by meta values.
	 *
	 * @param int[]                                                           $ids    IDs.
	 * @param array<int,array{kind:string,key:string,cast:string,dir:string}> $orders Sort keys: `kind` is `meta` (`cast` a MySQL type or `+0`) or `post` (`key` a wp_posts column).
	 * @param string[]                                                        $types  Post types.
	 * @return int[]
	 */
	public function sort( array $ids, array $orders, array $types ): array {
		$keys = array();
		foreach ( $orders as $i => $o ) {
			$keys[ $i ] = 'meta' === $o['kind'] ? $this->metaKeys( $ids, $o['key'], $o['cast'], $types ) : $this->postKeys( $ids, $o['key'] );
		}
		usort(
			$ids,
			static function ( int $a, int $b ) use ( $keys, $orders ): int {
				foreach ( $orders as $i => $o ) {
					$x   = $keys[ $i ][ $a ] ?? null;
					$y   = $keys[ $i ][ $b ] ?? null;
					$cmp = null === $x || null === $y ? ( null === $x ? 0 : 1 ) - ( null === $y ? 0 : 1 ) : $x <=> $y; // NULL sorts first.
					if ( 0 !== $cmp ) {
						return 'DESC' === $o['dir'] ? -$cmp : $cmp;
					}
				}
				return $a <=> $b;
			}
		);
		return $ids;
	}

	/**
	 * Sort key of each ID for a meta key.
	 *
	 * @param int[]    $ids   IDs.
	 * @param string   $key   Meta key.
	 * @param string   $cast  MySQL type, or `+0`.
	 * @param string[] $types Post types.
	 * @return array<int,int|float|string|null>
	 */
	private function metaKeys( array $ids, string $key, string $cast, array $types ): array {
		$values = array();
		$groups = $this->owners( $key, $types );
		foreach ( $groups as $g ) {
			foreach ( $g['fields'] as $field ) {
				$values += $this->fieldValues( $field );
			}
		}
		if ( count( array_merge( array(), ...array_column( $groups, 'types' ) ) ) < count( $types ) ) {
			$rest = array_values( array_diff( $ids, array_keys( $values ) ) );
			update_meta_cache( 'post', $rest );
			foreach ( $rest as $id ) {
				if ( metadata_exists( 'post', $id, $key ) ) {
					$values[ $id ] = self::text( get_post_meta( $id, $key, true ) );
				}
			}
			uasort( $values, self::order( ... ) );
		}
		$out = array();
		if ( 'CHAR' !== $cast ) {
			foreach ( $ids as $id ) {
				$out[ $id ] = isset( $values[ $id ] ) ? self::castTo( $values[ $id ], $cast ) : null;
			}
			return $out;
		}
		// Text: the rank in value order; values the collation calls equal share one.
		$rank = 0;
		$last = null;
		foreach ( $values as $id => $v ) {
			$f = self::fold( $v );
			if ( $f !== $last ) {
				++$rank;
				$last = $f;
			}
			$out[ $id ] = $rank;
		}
		return $out;
	}

	/**
	 * Sort key of each ID for a wp_posts column.
	 *
	 * @param int[]  $ids    IDs.
	 * @param string $column Column name (from a fixed list).
	 * @return array<int,int|string>
	 */
	private function postKeys( array $ids, string $column ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$sql = "SELECT ID, {$column} AS v FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')';
			foreach ( $wpdb->get_results( $wpdb->prepare( $sql, $chunk ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$out[ (int) $r->ID ] = in_array( $column, array( 'post_title', 'post_name' ), true ) ? self::fold( (string) $r->v ) : ( is_numeric( $r->v ) ? (int) $r->v : (string) $r->v );
			}
		}
		return $out;
	}

	/**
	 * Whether a meta string matches a comparison, as MySQL compares it.
	 *
	 * @param string                                        $v Meta string.
	 * @param array{compare:string,cast:string,value:mixed} $c Comparison.
	 * @return bool
	 */
	private function matches( string $v, array $c ): bool {
		$op = $c['compare'];
		if ( in_array( $op, array( 'REGEXP', 'RLIKE', 'NOT REGEXP' ), true ) ) {
			$hit = 1 === @preg_match( '/' . str_replace( '/', '\\/', $c['value'] ) . '/iu', $v ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an invalid pattern matches nothing.
			return 'NOT REGEXP' === $op ? ! $hit : $hit;
		}
		if ( in_array( $op, array( 'LIKE', 'NOT LIKE' ), true ) ) {
			$hit = '' === $c['value'] || str_contains( self::fold( $v, false ), self::fold( $c['value'], false ) );
			return 'NOT LIKE' === $op ? ! $hit : $hit;
		}
		$x = self::castTo( $v, $c['cast'] );
		if ( null === $x && $this->db->dialect()->zeroDates() ) {
			$x = 'TIME' === $c['cast'] ? '000:00:00' : '0000-00-00 00:00:00';
		}
		if ( null === $x ) {
			return false;
		}
		$y = array_map( static fn( string $one ) => self::castTo( $one, $c['cast'], true ), (array) $c['value'] );
		if ( in_array( null, $y, true ) ) {
			return false;
		}
		if ( 'CHAR' === $c['cast'] && ! in_array( $op, array( '=', '!=', 'IN', 'NOT IN' ), true ) ) {
			// Text ranges: compare each value with the text, 0 being the text itself.
			$y = array_map( static fn( string $one ): float => (float) self::order( $one, $v ), (array) $c['value'] );
			$x = 0.0;
		}
		return match ( $op ) {
			'='           => 0 === ( $x <=> $y[0] ),
			'!='          => 0 !== ( $x <=> $y[0] ),
			'<'           => $x < $y[0],
			'<='          => $x <= $y[0],
			'>'           => $x > $y[0],
			'>='          => $x >= $y[0],
			'IN'          => in_array( $x, $y, true ),
			'NOT IN'      => ! in_array( $x, $y, true ),
			'BETWEEN'     => $x >= $y[0] && $x <= $y[1],
			'NOT BETWEEN' => $x < $y[0] || $x > $y[1],
			default       => false,
		};
	}

	/**
	 * A meta string cast as MySQL casts it, in a form PHP compares the same way.
	 *
	 * @param string $v       Value.
	 * @param string $cast    MySQL type, or `+0`.
	 * @param bool   $literal Whether it is the query's own value, which MySQL does not cast to the column's type.
	 * @return float|string|null Null for NULL.
	 */
	private static function castTo( string $v, string $cast, bool $literal = false ): float|string|null {
		$base = strtoupper( (string) preg_replace( '/\(.*$/', '', $cast ) );
		switch ( $base ) {
			case 'SIGNED':
			case 'UNSIGNED':
			case 'DECIMAL':
			case 'NUMERIC':
			case '+0':
				$whole = ! $literal && in_array( $base, array( 'SIGNED', 'UNSIGNED' ), true );
				$n     = 1 === preg_match( $whole ? '/^\s*[+-]?\d+/' : '/^\s*[+-]?(\d+(\.\d*)?|\.\d+)(e[+-]?\d+)?/i', $v, $m ) ? (float) $m[0] : 0.0;
				if ( ! $literal && in_array( $base, array( 'DECIMAL', 'NUMERIC' ), true ) ) {
					$n = round( $n, ( 1 === preg_match( '/,\s?(\d+)\)/', $cast, $p ) ? (int) $p[1] : 0 ) );
				}
				return $n;
			case 'DATE':
			case 'DATETIME':
				return self::instant( $v, 'DATE' === $base && ! $literal );
			case 'TIME':
				return 1 === preg_match( '/(\d{1,3}):(\d{2})(?::(\d{2}))?$/', $v, $m ) ? sprintf( '%03d:%02d:%02d', $m[1], $m[2], $m[3] ?? 0 ) : null;
			case 'BINARY':
				return 'b' . $v;
			default:
				return 's' . self::fold( $v ); // The prefix keeps PHP from comparing numeric strings as numbers.
		}
	}

	/**
	 * A date as MySQL reads it from text, as `Y-m-d H:i:s`.
	 *
	 * @param string $v   Value.
	 * @param bool   $day Drop the time.
	 * @return string|null
	 */
	private static function instant( string $v, bool $day ): ?string {
		if ( 1 !== preg_match( '/^\s*(\d{4})-?(\d{1,2})-?(\d{1,2})(?:[ T]?(\d{2}):?(\d{2})(?::?(\d{2}))?)?/', $v, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d ', $m[1], $m[2], $m[3] ) . ( $day ? '00:00:00' : sprintf( '%02d:%02d:%02d', $m[4] ?? 0, $m[5] ?? 0, $m[6] ?? 0 ) );
	}

	/**
	 * Order of two texts as a case- and accent-insensitive Unicode collation sees it.
	 *
	 * @param string $a Text.
	 * @param string $b Text.
	 * @return int
	 */
	private static function order( string $a, string $b ): int {
		static $collator = false;
		if ( false === $collator ) {
			$collator = class_exists( \Collator::class ) ? new \Collator( 'root' ) : null;
			$collator?->setStrength( \Collator::PRIMARY );
		}
		$a = rtrim( $a, ' ' );
		$b = rtrim( $b, ' ' );
		return null === $collator ? strcmp( self::fold( $a ), self::fold( $b ) ) : (int) $collator->compare( $a, $b );
	}

	/**
	 * Text as a case- and accent-insensitive collation sees it.
	 *
	 * @param string $v   Text.
	 * @param bool   $pad Ignore trailing spaces (comparison, not LIKE).
	 * @return string
	 */
	private static function fold( string $v, bool $pad = true ): string {
		$v = mb_strtolower( remove_accents( $v ) );
		return $pad ? rtrim( $v, ' ' ) : $v;
	}
}

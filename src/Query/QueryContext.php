<?php
/**
 * Query context: resolves a spec's pivot set, slots, fields, row slots and statistics (WP 3.2b).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Query;

use NFields\Acf\TypeMap;
use NFields\Backend\BackendInterface;
use NFields\Pivot\Dictionary;
use NFields\Pivot\FieldScope;
use NFields\Pivot\Pivot;
use NFields\Pivot\RowPivot;
use NFields\Pivot\SlotAssigner;
use NFields\Rest\ColdSlots;
use NFields\Storage\DataTable;
use NFields\Storage\FieldDef;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Status;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Reads NF's own tables through the backend only (no core tables, ADR-0009) and runs compiled queries.
 * Read only: it never writes, so it is safe on anonymous requests. Slots, stats and the site prefix are read on every call:
 * they can change within a request (switch_blog, writes). Only field rows by name and ACF types are kept, per blog and
 * FieldMap generation (field definitions).
 */
final class QueryContext {

	/**
	 * Length at which an nfields_str value is a prefix of the full text in nfields_text (mirrors Store).
	 */
	private const STR_MAX = 191;

	/**
	 * Most matches of a query sorted by a text field that are read whole and sorted; tests lower it.
	 *
	 * @internal
	 * @var int
	 */
	public static int $few = 1000;

	/**
	 * Most ids named in one statement.
	 */
	private const NAMED = 1000;

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db         Backend.
	 * @param Pivot            $pivot      Pivot service (set ids and slots).
	 * @param Dictionary|null  $dictionary Dictionary for bitmask bits and row-slot strings.
	 * @param \Closure|null    $typeOf     ACF type of a field key (empty when unknown); default `acf_get_field()`.
	 */
	public function __construct( private BackendInterface $db, private Pivot $pivot, private ?Dictionary $dictionary = null, private ?\Closure $typeOf = null ) {}

	/**
	 * Field keys the WP_Query layer may answer (null: all); set by scoped().
	 *
	 * @var \Closure(string):bool|null
	 */
	private ?\Closure $owns = null;

	/**
	 * ACF types by field key (memo of acfType()).
	 *
	 * @var array<string,string>
	 */
	private array $acfTypes = array();

	/**
	 * Top-level nfields_fields rows of a name, read once per request until field definitions change or the blog switches.
	 *
	 * @param string $name Field name.
	 * @return array<int,array<string,mixed>>
	 */
	private function topRows( string $name ): array {
		return FieldMap::topRows( $this->db )[ $name ] ?? array();
	}

	/**
	 * A copy whose fieldKind() and ownsField() only see the fields `$owns` accepts (bridge sites: NF-owned collections).
	 *
	 * @param \Closure $owns Whether NF owns a field key: `fn( string $key ): bool`.
	 * @return self
	 */
	public function scoped( \Closure $owns ): self {
		$copy       = clone $this;
		$copy->owns = $owns;
		return $copy;
	}

	/**
	 * ACF type of a field key, empty when unknown.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	public function acfType( string $key ): string {
		if ( ! isset( $this->acfTypes[ $key ] ) ) {
			if ( null !== $this->typeOf ) {
				$type = (string) ( $this->typeOf )( $key );
			} else {
				$f    = \NFields\Plugin::registeredField( $key );
				$type = is_array( $f ) ? (string) ( $f['type'] ?? '' ) : '';
			}
			$this->acfTypes[ $key ] = $type;
		}
		return $this->acfTypes[ $key ];
	}

	/**
	 * Compile a spec against the stored pivot set.
	 *
	 * @param QuerySpec $spec Query.
	 * @return CompiledQuery|null Null when the type has no pivot set (nothing was ever stored for it).
	 * @throws UnsupportedQueryException When the pivot and probes cannot answer the query.
	 */
	public function compile( QuerySpec $spec ): ?CompiledQuery {
		/**
		 * Fires before NF answers a query from the pivot (pending pivot write-through runs here).
		 *
		 * @param QuerySpec $spec Query.
		 */
		do_action( 'nfields/query/before', $spec ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$in = $this->resolve( $spec );
		if ( null === $in ) {
			return null;
		}
		return ( new Compiler( $this->db, $this->dictionary ) )->compile( $spec, $in['pivot'], $in['slots'], $in['fields'], $in['rowSlots'], $in['stats'] );
	}

	/**
	 * A spec as parts of core's query on wp_posts: the rows that match, and NF's order.
	 *
	 * @param QuerySpec $spec Query (limit, offset and cursor are core's).
	 * @return array{join:string,where:string,orderby:string}|null Null when the type has no pivot set, or NF's tables are in another database.
	 * @throws UnsupportedQueryException When the pivot and probes cannot answer the query.
	 */
	public function clauses( QuerySpec $spec ): ?array {
		global $wpdb;
		if ( 'mysql' !== $this->db->name() ) {
			return null;
		}
		$c       = $this->compile( $spec );
		$pivotId = $this->setId( $spec );
		if ( null === $c || null === $pivotId ) {
			return null;
		}
		if ( null !== $c->text ) {
			throw new UnsupportedQueryException( 'A sort by a text field.' );
		}
		$d     = $this->db->dialect();
		$pivot = $this->db->table( 'nfields_pivot' );
		$rows  = $this->db->prepare( self::countedRows( $c->count_sql ), $c->count_params );
		$sort  = array();
		foreach ( $c->sort as list( $column, $dir ) ) {
			$sort[] = 'nfields_sort.' . $d->quoteIdentifier( $column ) . ' ' . $dir;
		}
		return array(
			'join'    => " INNER JOIN {$pivot} AS nfields_sort ON nfields_sort.pivot_id = {$pivotId} AND nfields_sort.object_id = {$wpdb->posts}.ID",
			// Core caches a query's result by its SQL, which must therefore change when values do.
			'where'   => " AND {$wpdb->posts}.ID IN ({$rows}) /* nfields {$pivotId}:" . $this->pivot->writeVersion( $pivotId ) . ' */',
			'orderby' => implode( ', ', $sort ),
		);
	}

	/**
	 * Matching object ids in query order.
	 *
	 * @param QuerySpec $spec Query.
	 * @return int[]
	 * @throws QueryTimeoutException Inside a caller-held slot (REST), so the route can degrade.
	 */
	public function ids( QuerySpec $spec ): array {
		try {
			return $this->idsStrict( $spec );
		} catch ( QueryTimeoutException $e ) {
			if ( ColdWork::held() ) {
				throw $e;
			}
			/**
			 * An anonymous front-end list ran past the statement timeout and returned no rows.
			 *
			 * @param QuerySpec $spec Query.
			 * @param string    $kind `list` or `count`.
			 */
			do_action( 'nfields/query/timeout', $spec, 'list' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return array();
		}
	}

	/**
	 * Matching object ids in query order; a statement timeout always throws, so callers that cache the result never store a short list.
	 *
	 * @param QuerySpec $spec Query.
	 * @param bool      $wait True for a WP_Query: a visitor's list is never cut short, only work in a caller-held slot (REST).
	 * @return int[]
	 * @throws QueryTimeoutException When the statement timeout fired.
	 */
	public function idsStrict( QuerySpec $spec, bool $wait = false ): array {
		return $this->idsOrNull( $spec, $wait ) ?? array();
	}

	/**
	 * Like idsStrict(), but null when the type has no pivot set: one compile for callers that must tell the two apart.
	 *
	 * @param QuerySpec $spec Query.
	 * @param bool      $wait See idsStrict().
	 * @return int[]|null
	 * @throws QueryTimeoutException When the statement timeout fired.
	 */
	public function idsOrNull( QuerySpec $spec, bool $wait = false ): ?array {
		$c = $this->compile( $spec );
		if ( null === $c ) {
			return null;
		}
		if ( in_array( 'post_title', array_column( $spec->orders, 0 ), true ) ) {
			return $this->byTitle( $spec, $c, $wait );
		}
		return null === $c->text ? $this->column( $c->sql, $c->params, $wait ) : $this->byText( $spec, $c->text, ! empty( $c->plan['narrowed'] ), $wait );
	}

	/**
	 * Object ids of a statement.
	 *
	 * @param string                  $sql    SQL.
	 * @param array<int|string,mixed> $params Params.
	 * @param bool                    $wait   See idsStrict().
	 * @return int[]
	 */
	private function column( string $sql, array $params, bool $wait ): array {
		return array_map( static fn( array $r ): int => (int) $r['object_id'], $wait && ! ColdWork::held() ? $this->db->select( $sql, $params ) : $this->cold( $sql, $params ) );
	}

	/**
	 * Copy of a spec with other orders, limit, offset and one more condition, and no cursor.
	 *
	 * @param QuerySpec                           $s      Spec.
	 * @param array<int,array{0:string,1:string}> $orders Orders.
	 * @param int                                 $limit  Limit.
	 * @param int                                 $offset Offset.
	 * @param Condition|null                      $more   Condition.
	 * @return QuerySpec
	 */
	private static function again( QuerySpec $s, array $orders, int $limit, int $offset, ?Condition $more = null ): QuerySpec {
		return new QuerySpec( $s->type, $s->subtype, $s->statuses, null === $more ? $s->conditions : array_merge( $s->conditions, array( $more ) ), $orders, $limit, $offset, $s->masks, $s->rows, null, $s->groups, $s->within );
	}

	/**
	 * Matching ids of a WP_Query sorted by post title: the pivot's copy is of the first 191 characters, and empty for
	 * posts with a password.
	 *
	 * @param QuerySpec     $spec Query.
	 * @param CompiledQuery $c    Statement.
	 * @param bool          $wait See idsStrict().
	 * @return int[]
	 * @throws UnsupportedQueryException When core may sort them otherwise.
	 */
	private function byTitle( QuerySpec $spec, CompiledQuery $c, bool $wait ): array {
		$pivot    = $this->db->table( 'nfields_pivot' );
		$set      = (int) $this->setId( $spec );
		$statuses = array_map( static fn( Status $s ): int => $s->value, array() === $spec->statuses ? array( Status::Publish ) : $spec->statuses );
		$hidden   = $this->db->select( "SELECT 1 AS x FROM {$pivot} WHERE pivot_id = ? AND status IN (" . implode( ', ', array_fill( 0, count( $statuses ), '?' ) ) . ') AND title IS NULL LIMIT 1', array_merge( array( $set ), $statuses ) );
		if ( array() !== $hidden || ! $this->titlesCollateAlike() ) {
			throw new UnsupportedQueryException( 'The pivot does not hold every title as core sorts it.' );
		}
		$ids = $this->column( $c->sql, $c->params, $wait );
		foreach ( array_chunk( $ids, self::NAMED ) as $some ) {
			if ( array() !== $this->db->select( "SELECT 1 AS x FROM {$pivot} WHERE pivot_id = ? AND object_id IN (" . implode( ', ', array_fill( 0, count( $some ), '?' ) ) . ') AND CHAR_LENGTH(title) >= 191 LIMIT 1', array_merge( array( $set ), $some ) ) ) {
				throw new UnsupportedQueryException( 'A title is longer than the pivot holds.' );
			}
		}
		return $ids;
	}

	/**
	 * Whether the pivot's titles and core's are under one collation.
	 *
	 * @return bool
	 */
	private function titlesCollateAlike(): bool {
		$alike = wp_cache_get( 'titles_alike', 'nfields_query' );
		if ( false === $alike ) {
			$alike = 'mysql' === $this->db->name() && $this->coreTitleCollation() === $this->pivotTitleCollation() ? 1 : 0;
			wp_cache_set( 'titles_alike', $alike, 'nfields_query', DAY_IN_SECONDS );
		}
		return 1 === (int) $alike;
	}

	/**
	 * Collation of the core posts table's title column.
	 *
	 * @return string
	 */
	private function coreTitleCollation(): string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', $wpdb->posts, 'post_title' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		return (string) ( $row->Collation ?? '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Collation of the pivot table's title column, read through the backend adapter.
	 *
	 * @return string
	 */
	private function pivotTitleCollation(): string {
		$sql = $this->db->dialect()->columnCollationSql( $this->db->table( 'nfields_pivot' ), 'title' );
		if ( '' === $sql ) {
			return '';
		}
		$rows = $this->db->select( $sql );
		return (string) ( $rows[0]['Collation'] ?? '' );
	}

	/**
	 * Matching ids sorted by a text field: objects that have it saved empty sort as `''`, below every value.
	 *
	 * @param QuerySpec $spec Query.
	 * @param FieldDef  $f    Field.
	 * @param bool      $narrowed Whether the query asks for more than the field: it may then match few objects.
	 * @param bool      $wait See idsStrict().
	 * @return int[]
	 * @throws UnsupportedQueryException When core may sort them otherwise.
	 */
	private function byText( QuerySpec $spec, FieldDef $f, bool $narrowed, bool $wait ): array {
		$type = $spec->type->value;
		$asc  = 'DESC' !== strtoupper( $spec->orders[0][1] );
		$dir  = $asc ? 'ASC' : 'DESC';
		$str  = $this->db->table( 'nfields_str' );
		$ids  = $narrowed ? $this->idsStrict( self::again( $spec, array( array( 'ID', $dir ) ), self::$few + 1, 0 ), $wait ) : null;
		if ( array() === $ids ) {
			return array();
		}
		if ( null !== $ids && count( $ids ) <= self::$few ) {
			$sorted = $this->column( "SELECT object_id FROM {$str} WHERE object_type = ? AND object_id IN (" . implode( ', ', array_fill( 0, count( $ids ), '?' ) ) . ") AND field_id = ? AND row_id = 0 AND position = 0 ORDER BY value {$dir}, object_id {$dir}", array_merge( array( $type ), $ids, array( $f->id ) ), $wait );
			$empty  = array_values( array_diff( $ids, $sorted ) );
			$ids    = $asc ? array_merge( $empty, $sorted ) : array_merge( $sorted, $empty );
			if ( null !== $spec->after ) {
				$at = array_search( (int) $spec->after[ count( $spec->after ) - 1 ], $ids, true );
				if ( false === $at ) {
					throw new UnsupportedQueryException( 'The cursor is not in the list.' );
				}
				$ids = array_slice( $ids, $at + 1 );
			}
			$page = array_slice( $ids, $spec->offset, $spec->limit > 0 ? $spec->limit : null );
		} else {
			$page = $this->pageByText( $spec, $f, $asc, $wait );
		}
		foreach ( array_chunk( $page, self::NAMED ) as $some ) {
			// nfields_str holds the first 191 characters: texts that only differ later are not in order.
			$long = $this->db->select(
				'SELECT 1 AS x FROM ' . $this->db->table( 'nfields_text' ) . ' AS t WHERE t.object_type = ? AND t.object_id IN (' . implode( ', ', array_fill( 0, count( $some ), '?' ) ) . ") AND t.field_id = ? AND t.row_id = 0 AND t.position = 0
				AND (SELECT COUNT(*) FROM {$str} AS s WHERE s.field_id = t.field_id AND s.object_type = t.object_type AND s.row_id = 0 AND s.value = LEFT(t.value, 191)) > 1 LIMIT 1",
				array_merge( array( $type ), $some, array( $f->id ) )
			);
			if ( array() !== $long ) {
				throw new UnsupportedQueryException( 'Two long texts start alike.' );
			}
		}
		return $page;
	}

	/**
	 * Page of a long list sorted by a text field, read from the index of its values.
	 *
	 * @param QuerySpec $spec Query.
	 * @param FieldDef  $f    Field.
	 * @param bool      $asc  Ascending.
	 * @param bool      $wait See idsStrict().
	 * @return int[]
	 * @throws UnsupportedQueryException When it can't be read.
	 */
	private function pageByText( QuerySpec $spec, FieldDef $f, bool $asc, bool $wait ): array {
		$values = function ( QuerySpec $s ) use ( $wait ): array {
			$c = $this->compile( $s );
			return null === $c ? array() : $this->column( $c->sql, $c->params, $wait );
		};
		if ( ! self::hasUntyped( $f->id ) ) {
			return $values( $spec );
		}
		if ( null !== $spec->after ) {
			throw new UnsupportedQueryException( 'No cursor over empty values.' );
		}
		$by                     = array( array( 'ID', $asc ? 'ASC' : 'DESC' ) );
		$empty                  = new Condition( $spec->orders[0][0], 'empty' );
		$parts                  = array(
			fn( int $limit, int $offset ): QuerySpec => self::again( $spec, $by, $limit, $offset, $empty ),
			fn( int $limit, int $offset ): QuerySpec => self::again( $spec, $spec->orders, $limit, $offset ),
		);
		list( $first, $second ) = $asc ? $parts : array_reverse( $parts );
		$page                   = $values( $first( $spec->limit, $spec->offset ) );
		if ( $spec->limit > 0 && count( $page ) >= $spec->limit ) {
			return $page;
		}
		$skip = 0;
		if ( $spec->offset > 0 && array() === $page ) {
			// The page starts in the second part.
			$one  = self::again( $spec, $by, 0, 0, $asc ? $empty : new Condition( $spec->orders[0][0], 'not_null' ) );
			$hit  = $this->lookup( $one );
			$live = $hit[1];
			if ( null === $hit[0] && null !== $live ) {
				$hit[0] = (int) ( $wait && ! ColdWork::held() ? $this->db->select( $live['sql'], $live['params'] ) : $this->cold( $live['sql'], $live['params'] ) )[0]['c'];
			}
			$skip = $spec->offset - (int) $hit[0];
		}
		return array_merge( $page, $values( $second( $spec->limit > 0 ? $spec->limit - count( $page ) : 0, max( 0, $skip ) ) ) );
	}

	/**
	 * Take a non-blocking named lock on the backend.
	 *
	 * @param string $name Lock name.
	 * @return bool
	 */
	public function tryLock( string $name ): bool {
		return $this->db->tryLock( $name );
	}

	/**
	 * Release a named lock.
	 *
	 * @param string $name Lock name.
	 * @return void
	 */
	public function unlock( string $name ): void {
		$this->db->unlock( $name );
	}

	/**
	 * Write version of the pivot set a spec reads, or null when it has none.
	 *
	 * @param QuerySpec $spec Query.
	 * @return int|null
	 */
	public function version( QuerySpec $spec ): ?int {
		$pivotId = $this->setId( $spec );
		return null === $pivotId ? null : $this->pivot->writeVersion( $pivotId );
	}

	/**
	 * Cursor values (sort columns plus id) of one matching object, for seek pagination.
	 *
	 * @param QuerySpec $spec Query.
	 * @param int       $id   Object id.
	 * @return array<int,int|string|null>|null Null when the object is not in the pivot set; a null sort value stays null in the list.
	 * @throws UnsupportedQueryException When a sort field has no slot.
	 */
	public function cursor( QuerySpec $spec, int $id ): ?array {
		$in = $this->resolve( $spec );
		if ( null === $in ) {
			return null;
		}
		$text = $this->compile( $spec )?->text;
		if ( null !== $text ) {
			$rows = self::hasUntyped( $text->id ) ? array() : $this->db->select( 'SELECT value FROM ' . $this->db->table( 'nfields_str' ) . ' WHERE object_type = ? AND object_id = ? AND field_id = ? AND row_id = 0 AND position = 0', array( $spec->type->value, $id, $text->id ) );
			return array() === $rows ? null : array( (string) $rows[0]['value'], $id );
		}
		$kinds = ( new Compiler( $this->db, $this->dictionary ) )->cursorKinds( $spec, $in['slots'] );
		$cols  = array_keys( $kinds );
		$d     = $this->db->dialect();
		$list  = implode( ', ', array_map( static fn( string $c ): string => $d->quoteIdentifier( $c ), $cols ) );
		$rows  = $this->db->select( 'SELECT ' . $list . ' FROM ' . $this->db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ? AND object_id = ?', array( $in['pivot'], $id ) );
		if ( array() === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $cols as $c ) {
			$v = $rows[0][ $c ] ?? null;
			if ( null === $v ) {
				$out[] = null;
				continue;
			}
			// Only integer columns become ints: a string such as "007" must stay as stored.
			$out[] = 'int' === $kinds[ $c ] && 1 === preg_match( '/^-?\d+$/', (string) $v ) ? (int) $v : (string) $v;
		}
		return $out;
	}

	/**
	 * Count of matching objects, ignoring limit and offset; an estimate when an anonymous front-end request may not count.
	 *
	 * @param QuerySpec $spec  Query.
	 * @param bool      $warm  True from the recompute job: also store the total in the table tier.
	 * @param int       $shown Rows the query's own page returned, when known: the estimate is never below what is on screen.
	 * @return int
	 */
	public function count( QuerySpec $spec, bool $warm = false, int $shown = 0 ): int {
		return $this->countOrNull( $spec, $warm ) ?? $this->estimate( $spec, $shown );
	}

	/**
	 * Total without the full count: the last known one, else a count that stops early, else what the page itself proves.
	 * Never 0 under a page that has rows, which would hide the pagination.
	 *
	 * @param QuerySpec $spec  Query.
	 * @param int       $shown Rows on the query's page.
	 * @return int
	 */
	private function estimate( QuerySpec $spec, int $shown ): int {
		list( $hit, $live ) = $this->lookup( $spec );
		if ( null !== $hit || null === $live ) {
			return $hit ?? 0;
		}
		$least = $shown > 0 ? $spec->offset + $shown : 0;
		$last  = '' === $live['key'] ? null : CountCache::get( $live['last'] ) ?? ( new CountTable( $this->db ) )->last( $live['last'], $live['pivot'] );
		if ( null !== $last ) {
			return max( $least, $last );
		}
		$most = max( PreQuery::cap(), $spec->offset + $spec->limit + 1 );
		try {
			$rows = $this->cold( 'SELECT COUNT(*) AS c FROM (' . self::countedRows( $live['sql'] ) . ' LIMIT ' . $most . ') AS nfields_counted', $live['params'] );
			return max( $least, (int) ( $rows[0]['c'] ?? 0 ) );
		} catch ( QueryTimeoutException $e ) {
			return $shown > 0 && $shown >= $spec->limit ? $least + 1 : $least; // A full page: assume there is a next one.
		}
	}

	/**
	 * The rows a count statement counts.
	 *
	 * @param string $sql Count statement.
	 * @return string
	 */
	private static function countedRows( string $sql ): string {
		return (string) preg_replace( '/^SELECT COUNT\(\*\) AS c /', 'SELECT object_id ', $sql );
	}

	/**
	 * Count answered without running the live statement: the rollup, the object cache or the table tier.
	 *
	 * @param QuerySpec $spec Query.
	 * @return int|null Null when only the live statement can answer.
	 */
	public function warmCount( QuerySpec $spec ): ?int {
		if ( null === $this->setId( $spec ) ) {
			return null;
		}
		return $this->lookup( $spec )[0];
	}

	/**
	 * Whether the facets of a query come from the rollup (no live statement).
	 *
	 * @param QuerySpec $spec Query.
	 * @return bool
	 */
	public function facetsFromRollup( QuerySpec $spec ): bool {
		$pivotId = $this->setId( $spec );
		return null === $pivotId || ( $this->unfiltered( $spec ) && $this->pivot->countsReady( $pivotId ) );
	}

	/**
	 * Live count, or null when an anonymous front-end request got no count slot or hit the statement timeout.
	 *
	 * @param QuerySpec $spec Query.
	 * @param bool      $warm True from the recompute job: also store the total in the table tier.
	 * @return int|null
	 * @throws QueryTimeoutException Inside a caller-held slot (REST), so the route can degrade.
	 */
	public function countOrNull( QuerySpec $spec, bool $warm = false ): ?int {
		list( $hit, $live ) = $this->lookup( $spec );
		if ( null !== $hit ) {
			return $hit;
		}
		if ( null === $live ) {
			return 0;
		}
		$slot = null;
		if ( ! $warm && ! ColdWork::held() && ColdWork::anonymousWeb() ) {
			$slot = ( new ColdSlots( fn( string $n ): bool => $this->db->tryLock( $n ), fn( string $n ) => $this->db->unlock( $n ) ) )->take( ColdSlots::COUNT );
			if ( null === $slot ) {
				/**
				 * An anonymous front-end count found no free count slot and was skipped.
				 *
				 * @param QuerySpec $spec Query.
				 */
				do_action( 'nfields/query/count_degraded', $spec ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				return null;
			}
		}
		try {
			$rows = $this->cold( $live['sql'], $live['params'] );
		} catch ( QueryTimeoutException $e ) {
			if ( ColdWork::held() ) {
				throw $e;
			}
			do_action( 'nfields/query/timeout', $spec, 'count' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return null;
		} finally {
			if ( null !== $slot ) {
				$this->db->unlock( $slot );
			}
		}
		$total = (int) ( $rows[0]['c'] ?? 0 );
		if ( '' === $live['key'] ) {
			return $total;
		}
		CountCache::set( $live['key'], $total );
		CountCache::remember( $live['last'], $total );
		( new CountTable( $this->db ) )->put( $live['last'], $live['pivot'], $live['version'], $total, $warm );
		return $total;
	}

	/**
	 * Answer a count from the rollup, object cache or table tier when possible.
	 *
	 * @param QuerySpec $spec Query.
	 * @return array{0:int|null,1:array{sql:string,params:array<int,mixed>,key:string,last:string,pivot:int,version:int}|null} Total (or null) and the live statement when one is needed.
	 */
	private function lookup( QuerySpec $spec ): array {
		$c = $this->compile( $spec );
		if ( null === $c ) {
			return array( 0, null );
		}
		$pivotId = $this->setId( $spec );
		if ( null === $pivotId ) {
			return array( 0, null );
		}
		$statuses = array() === $spec->statuses ? array( Status::Publish ) : $spec->statuses;
		if ( $this->unfiltered( $spec ) && $this->pivot->countsReady( $pivotId ) ) {
			return array( $this->pivot->counts()->count( $pivotId, array_map( static fn ( Status $s ): int => $s->value, $statuses ) ), null );
		}
		if ( array() !== $spec->within ) {
			// Tables NF doesn't know decide the count, so it can't tell when a stored one is out of date.
			return array(
				null,
				array(
					'sql'     => $c->count_sql,
					'params'  => $c->count_params,
					'key'     => '',
					'last'    => '',
					'pivot'   => $pivotId,
					'version' => 0,
				),
			);
		}
		$version = $this->pivot->writeVersion( $pivotId );
		$key     = CountCache::key( $pivotId, $version, $c->count_sql, $c->count_params );
		$cached  = CountCache::get( $key );
		if ( null !== $cached ) {
			return array( $cached, null );
		}
		$last   = CountCache::lastKey( $pivotId, $c->count_sql, $c->count_params );
		$stored = ( new CountTable( $this->db ) )->get( $last, $pivotId, $version );
		if ( null !== $stored ) {
			CountCache::set( $key, $stored );
			return array( $stored, null );
		}
		return array(
			null,
			array(
				'sql'     => $c->count_sql,
				'params'  => $c->count_params,
				'key'     => $key,
				'last'    => $last,
				'pivot'   => $pivotId,
				'version' => $version,
			),
		);
	}

	/**
	 * Whether a spec has no conditions, masks or rows: add a check here whenever QuerySpec gains a filter.
	 *
	 * @param QuerySpec $spec Query.
	 * @return bool
	 */
	private function unfiltered( QuerySpec $spec ): bool {
		return array() === $spec->conditions && array() === $spec->masks && array() === $spec->rows && array() === $spec->groups && array() === $spec->within;
	}

	/**
	 * Run a cold SELECT, under the statement timeout when one applies to this request.
	 *
	 * @param string                  $sql    SQL.
	 * @param array<int|string,mixed> $params Params.
	 * @return array<int,array<string,mixed>>
	 * @throws QueryTimeoutException When the database cancelled the statement.
	 * @throws \RuntimeException On any other database error.
	 */
	private function cold( string $sql, array $params ): array {
		$ms = ColdWork::timeoutMs();
		if ( $ms > 0 ) {
			$sql = $this->db->dialect()->statementTimeout( $sql, $ms );
		}
		try {
			return $this->db->select( $sql, $params );
		} catch ( \RuntimeException $e ) {
			if ( $ms > 0 && ColdWork::isTimeout( $e->getMessage() ) ) {
				throw new QueryTimeoutException( 'NF query timed out.', 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			throw $e;
		}
	}

	/**
	 * Facet counts for dictionary (`select`-like) and bitmask (multi-valued) fields over the matching objects.
	 *
	 * An unfiltered query reads the `nfields_count` rollup; any filter groups the matching pivot rows live. Same counts either way.
	 *
	 * @param QuerySpec $spec   Query (limit, offset and cursor are ignored).
	 * @param string[]  $fields Field names.
	 * @return array<string,array<int,array{value:string,count:int}>> Field name => value rows, largest count first.
	 * @throws UnsupportedQueryException For a field without a dictionary or bitmask slot.
	 */
	public function facets( QuerySpec $spec, array $fields ): array {
		$in = $this->resolve( $spec );
		if ( null === $in ) {
			return array_fill_keys( $fields, array() );
		}
		$statuses = array() === $spec->statuses ? array( Status::Publish ) : $spec->statuses;
		$codes    = array_map( static fn ( Status $s ): int => $s->value, $statuses );
		$facets   = new Facets( $this->db );
		$ready    = $this->unfiltered( $spec ) && $this->pivot->countsReady( $in['pivot'] );
		$ids      = null;
		$c        = null;
		$out      = array();
		foreach ( $fields as $name ) {
			$slot = null;
			$fid  = 0;
			foreach ( $in['slots'] as $s => $def ) {
				if ( $def['name'] === $name && ( 's' === $s[0] || 'm' === $s[0] ) ) {
					$slot = (string) $s;
					$fid  = $def['id'];
					break;
				}
			}
			if ( null === $slot ) {
				throw new UnsupportedQueryException( sprintf( 'Field "%s" has no dictionary or bitmask slot to facet on.', $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			if ( $ready ) {
				$counts = $facets->fromRollup( $in['pivot'], $codes, $slot );
			} else {
				if ( array() !== $spec->within ) {
					// The matches are in the database already; counting there avoids sending every ID back and forth.
					$c          ??= $this->compile( new QuerySpec( $spec->type, $spec->subtype, $spec->statuses, $spec->conditions, array(), 0, 0, $spec->masks, $spec->rows, null, $spec->groups, $spec->within ) );
					$counts       = null === $c ? array() : $facets->fromRows( $this->counted( $spec, $c, $slot ), $slot );
					$out[ $name ] = $facets->decode( $fid, $slot, $counts );
					continue;
				}
				$ids  ??= $this->ids( new QuerySpec( $spec->type, $spec->subtype, $spec->statuses, $spec->conditions, array(), 0, 0, $spec->masks, $spec->rows, null, $spec->groups ) );
				$counts = $facets->fromIds( $in['pivot'], $ids, $slot );
			}
			$out[ $name ] = $facets->decode( $fid, $slot, $counts );
		}
		return $out;
	}

	/**
	 * Matches per slot value, counted in one statement.
	 *
	 * @param QuerySpec     $spec Query.
	 * @param CompiledQuery $c    The query compiled.
	 * @param string        $slot Pivot column.
	 * @return array<int,array<string,mixed>> Rows with `v` and `c`; none when it takes too long.
	 * @throws QueryTimeoutException When it takes too long inside a call that handles that itself.
	 */
	private function counted( QuerySpec $spec, CompiledQuery $c, string $slot ): array {
		$col = $this->db->dialect()->quoteIdentifier( $slot );
		$sql = (string) preg_replace( '/^SELECT COUNT\(\*\) AS c /', "SELECT {$col} AS v, COUNT(*) AS c ", $c->count_sql );
		try {
			return $this->cold( "{$sql} AND {$col} IS NOT NULL GROUP BY {$col}", $c->count_params );
		} catch ( QueryTimeoutException $e ) {
			if ( ColdWork::held() ) {
				throw $e;
			}
			do_action( 'nfields/query/timeout', $spec, 'count' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return array();
		}
	}

	/**
	 * The matching IDs as a SELECT without order or limit, for use inside another MySQL query.
	 *
	 * @param QuerySpec $spec Query.
	 * @return string|null Null when the field tables are not in MySQL or the type has no pivot set yet.
	 */
	public function idsSql( QuerySpec $spec ): ?string {
		if ( 'mysql' !== $this->db->name() ) {
			return null;
		}
		// Without the order: a sort can be answered from another table.
		$c = $this->compile( new QuerySpec( $spec->type, $spec->subtype, $spec->statuses, $spec->conditions, array(), 0, 0, $spec->masks, $spec->rows, null, $spec->groups, $spec->within ) );
		return null === $c ? null : $this->db->prepare( self::countedRows( $c->count_sql ), $c->count_params );
	}

	/**
	 * The compiler's plan plus the database's own EXPLAIN of the page statement.
	 *
	 * @param QuerySpec $spec Query.
	 * @return array<string,mixed>
	 */
	public function explain( QuerySpec $spec ): array {
		$c = $this->compile( $spec );
		if ( null === $c ) {
			return array(
				'plan' => array( 'empty' => true ),
				'sql'  => '',
				'db'   => array(),
			);
		}
		$plan = $c->plan;
		if ( isset( $plan['share'] ) ) {
			// Counted for explain() alone: a query must not count its whole set to describe itself.
			$count                  = $this->db->select( 'SELECT COUNT(*) AS c FROM ' . $this->db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ?', array( (int) $this->setId( $spec ) ) );
			$plan['estimated_rows'] = (int) round( (int) ( $count[0]['c'] ?? 0 ) * (float) $plan['share'] );
		}
		return array(
			'plan' => $plan,
			'sql'  => $c->toSql(),
			'db'   => $this->db->select( 'EXPLAIN ' . $c->sql, $c->params ),
		);
	}

	/**
	 * Typed projection for the objects a query matches: one read per field on its typed table, no object built.
	 *
	 * Each row has `id` plus the requested fields: scalars as `int` or `string` (decimals and dates stay strings),
	 * multi-valued fields as lists in stored order, missing values as null or an empty list.
	 *
	 * @param QuerySpec $spec   Query.
	 * @param string[]  $fields Top-level field names.
	 * @return array<int,array<string,mixed>>
	 * @throws \InvalidArgumentException For an unknown field or one without a typed value table (Series, groups).
	 */
	public function values( QuerySpec $spec, array $fields ): array {
		$in = $this->resolve( $spec );
		if ( null === $in ) {
			return array();
		}
		$defs = array();
		foreach ( $fields as $name ) {
			$name = (string) $name;
			if ( 'id' === $name ) {
				continue;
			}
			if ( ! isset( $in['fields'][ $name ] ) || ! $in['fields'][ $name ]->table->hasValues() ) {
				throw new \InvalidArgumentException( sprintf( 'values() cannot project the field "%s".', esc_html( $name ) ) );
			}
			$defs[ $name ] = $in['fields'][ $name ];
		}
		$ids = $this->ids( $spec );
		if ( array() === $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '?' ) );
		$data  = array();
		foreach ( $defs as $name => $def ) {
			$params = array_merge( array( $spec->type->value, $def->id ), $ids );
			$found  = $this->db->select(
				'SELECT object_id, position, value FROM ' . $this->db->table( $def->table->table() ) . ' WHERE object_type = ? AND field_id = ? AND row_id = 0 AND object_id IN (' . $marks . ') ORDER BY object_id, position',
				$params
			);
			if ( DataTable::Str === $def->table ) {
				$found = $this->spill( $found, $def->id, $spec->type->value, $ids, $marks );
			}
			foreach ( $found as $r ) {
				$data[ $name ][ (int) $r['object_id'] ][] = $def->table->fromDb( $r['value'] );
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$row = array( 'id' => $id );
			foreach ( $defs as $name => $def ) {
				$list         = $data[ $name ][ $id ] ?? array();
				$row[ $name ] = $def->multi ? $list : ( $list[0] ?? null );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Replace 191-char prefixes with the full text from nfields_text, as Store does for single reads.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows of nfields_str.
	 * @param int                            $field_id Field id.
	 * @param int                            $type     Object type value.
	 * @param int[]                          $ids      Object ids.
	 * @param string                         $marks    Placeholder list for $ids.
	 * @return array<int,array<string,mixed>>
	 */
	private function spill( array $rows, int $field_id, int $type, array $ids, string $marks ): array {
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
		$full = $this->db->select(
			'SELECT object_id, position, value FROM ' . $this->db->table( 'nfields_text' ) . ' WHERE object_type = ? AND field_id = ? AND row_id = 0 AND object_id IN (' . $marks . ')',
			array_merge( array( $type, $field_id ), $ids )
		);
		$by   = array();
		foreach ( $full as $f ) {
			$by[ (int) $f['object_id'] ][ (int) $f['position'] ] = $f['value'];
		}
		foreach ( $rows as $i => $r ) {
			$key = (int) $r['position'];
			$oid = (int) $r['object_id'];
			if ( isset( $by[ $oid ][ $key ] ) && mb_strlen( (string) $r['value'] ) >= self::STR_MAX ) {
				$rows[ $i ]['value'] = $by[ $oid ][ $key ];
			}
		}
		return $rows;
	}

	/**
	 * Kind of a managed single-valued scalar post field, for the WP_Query translator.
	 *
	 * @param string $key  Meta key (the field name).
	 * @param string $type Post type.
	 * @return string|null `text`, `number` (integer fields), `decimal`, `date` (date_picker: meta `Ymd`), `datetime` (date_time_picker:
	 *                     meta `Y-m-d H:i:s`), `datemixed` (other date fields: meta format varies by value), `related` (multi-valued
	 *                     integer ids) or `choices` (multi-valued strings); null for unmanaged, unowned or serialized fields and for time_picker (meta `H:i:s`).
	 */
	public function fieldKind( string $key, string $type ): ?string {
		$rows = $this->topRows( $key );
		try {
			$r = ( new FieldScope() )->choose( $rows, ObjectType::Post, $type, $key );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
		if ( null === $r || ( null !== $this->owns && ! ( $this->owns )( (string) $r['field_key'] ) ) ) {
			return null;
		}
		return $this->kindOf( $r );
	}

	/**
	 * Kind of a field row, as fieldKind().
	 *
	 * @param array<string,mixed> $r Field row.
	 * @return string|null
	 */
	public function kindOf( array $r ): ?string {
		if ( 1 === (int) $r['multi'] ) {
			return match ( (string) $r['data_table'] ) {
				'int'   => 'related', // Relationship-like: a set of ids.
				'str'   => 'choices', // Checkbox-like: a set of strings.
				default => null,
			};
		}
		return match ( (string) $r['data_table'] ) {
			'str', 'text' => 'text',
			'int'         => 'time_picker' === $this->acfType( (string) $r['field_key'] ) ? null : 'number', // time_picker meta is H:i:s.
			'dec'         => 'decimal',
			'date'        => match ( $this->acfType( (string) $r['field_key'] ) ) {
				'date_picker'      => 'date',
				'date_time_picker' => 'datetime',
				default            => 'datemixed',
			},
			default       => null,
		};
	}

	/**
	 * Rows of the NF-owned top-level fields a name stands for on a post type, the one an object's value is read from
	 * first: its collections' fields, last first, then same-name fields of other collections (ACF accepts a value
	 * written through their key, as the meta row is named after the field).
	 *
	 * @param string $key    Field name.
	 * @param string $type   Post type.
	 * @param bool   $others Include the fields of other collections.
	 * @return array<int,array<string,mixed>>
	 */
	public function fieldsNamed( string $key, string $type, bool $others = true ): array {
		$all  = $this->topRows( $key );
		$hits = ( new FieldScope() )->candidates( $all, ObjectType::Post, $type );
		if ( array() === $hits ) {
			return array();
		}
		$rows = array_merge( array_reverse( $hits ), $others ? FieldScope::others( $all, $hits ) : array() );
		return array_values( array_filter( $rows, fn( array $r ): bool => null === $this->owns || ( $this->owns )( (string) $r['field_key'] ) ) );
	}

	/**
	 * Whether a scalar field may have values outside its typed table (saved empty, or an array kept as is).
	 *
	 * @param int $fieldId Field ID.
	 * @return bool
	 */
	public static function hasUntyped( int $fieldId ): bool {
		$ids = get_option( Store::OFF_TYPE_OPTION, array() );
		return is_array( $ids ) && in_array( $fieldId, array_map( 'intval', $ids ), true );
	}

	/**
	 * Whether a field of this name on the post type may have values outside its typed table, which the pivot and the
	 * typed tables do not show (or in another collection's field): comparisons that match an empty string, existence and
	 * sorting then need MetaSet.
	 *
	 * @param string $key  Field name.
	 * @param string $type Post type.
	 * @return bool
	 */
	public function mayBeEmpty( string $key, string $type ): bool {
		if ( Pivot::isBorrowed( $type, $key ) ) {
			return true; // Some objects hold the value in another collection's field of the same name.
		}
		foreach ( $this->fieldsNamed( $key, $type, false ) as $r ) {
			if ( self::hasUntyped( (int) $r['field_id'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a field saved empty (`''` in core) matches a meta_query clause.
	 *
	 * @param string              $key    Field name.
	 * @param string              $type   Post type.
	 * @param array<string,mixed> $clause Clause.
	 * @return bool|null Null when the field may hold something else than `''` outside its typed table, so only MetaSet can tell.
	 */
	public function matchesEmpty( string $key, string $type, array $clause ): ?bool {
		if ( Pivot::isBorrowed( $type, $key ) ) {
			return null;
		}
		foreach ( $this->fieldsNamed( $key, $type, false ) as $r ) {
			if ( Store::holdsArrays( $this->db, (int) $r['field_id'] ) ) {
				return null;
			}
		}
		return $this->metaSet()->matchesEmpty( $clause );
	}

	/**
	 * Meta strings of a field for many objects, as the meta API returns them.
	 *
	 * @param int[]               $ids   Object IDs.
	 * @param array<string,mixed> $field Field row, with a value table.
	 * @return array<int,string>
	 */
	public function metaStrings( array $ids, array $field ): array {
		$store = $this->pivot->store();
		$key   = (string) $field['field_key'];
		$out   = array();
		foreach ( $store->getMany( ObjectType::Post, $ids, $key ) as $id => $v ) {
			if ( null === $v || array() === $v ) {
				$v = $store->isSavedEmptyList( ObjectType::Post, (int) $id, $key ) ? array() : '';
			} else {
				$v = TypeMap::fieldMeta( $v, $this->acfType( $key ), DataTable::from( (string) $field['data_table'] ), 1 === (int) $field['multi'] );
			}
			$out[ (int) $id ] = is_scalar( $v ) ? (string) $v : (string) maybe_serialize( $v );
		}
		return $out;
	}

	/**
	 * Read from NF's tables for a WP_Query: under the statement timeout only in a caller-held slot (REST), see idsStrict().
	 *
	 * @param string                  $sql    SELECT.
	 * @param array<int|string,mixed> $params Params.
	 * @return array<int,array<string,mixed>>
	 * @throws QueryTimeoutException When the database cancelled the statement.
	 */
	public function read( string $sql, array $params ): array {
		return ColdWork::held() ? $this->cold( $sql, $params ) : $this->db->select( $sql, $params );
	}

	/**
	 * Evaluator for meta queries the compiler does not answer.
	 *
	 * @return MetaSet
	 */
	public function metaSet(): MetaSet {
		return new MetaSet( $this->db, $this );
	}

	/**
	 * Whether a top-level field of this name exists for the post type (any data table, single or multi-valued).
	 * An ambiguous name counts as owned, so callers fail closed instead of falling back to `wp_postmeta`. A scoped() copy
	 * only counts NF-owned fields.
	 *
	 * @param string $key  Meta key (the field name).
	 * @param string $type Post type.
	 * @return bool
	 */
	public function ownsField( string $key, string $type ): bool {
		$rows = $this->topRows( $key );
		if ( array() === $rows ) {
			return false;
		}
		try {
			$r = ( new FieldScope() )->choose( $rows, ObjectType::Post, $type, $key );
		} catch ( \InvalidArgumentException $e ) {
			// Ambiguous: NF's when any candidate is NF-owned.
			return null === $this->owns || array() !== array_filter( $rows, fn( array $r ): bool => (bool) ( $this->owns )( (string) $r['field_key'] ) );
		}
		return null !== $r && ( null === $this->owns || ( $this->owns )( (string) $r['field_key'] ) );
	}

	/**
	 * Pivot sets with their slots, and the blog and generation they were read at.
	 *
	 * @var array{0:int,1:int,2:array<int,array{type:int,subtype:string,slots:array<int,array{series:int,slot:string,field:int,rollup:string}>}>}|null
	 */
	private ?array $sets = null;

	/**
	 * Every pivot set with its slots, read once per request until one is written or the blog switches.
	 *
	 * @return array<int,array{type:int,subtype:string,slots:array<int,array{series:int,slot:string,field:int,rollup:string}>}>
	 */
	private function sets(): array {
		$blog = get_current_blog_id();
		if ( null === $this->sets || $blog !== $this->sets[0] || Pivot::generation() !== $this->sets[1] ) {
			$this->sets = array( $blog, Pivot::generation(), $this->pivot->definitions() );
		}
		return $this->sets[2];
	}

	/**
	 * The pivot set a spec reads, or null when its type has none.
	 *
	 * @param QuerySpec $spec Query.
	 * @return int|null
	 */
	private function setId( QuerySpec $spec ): ?int {
		foreach ( $this->sets() as $id => $set ) {
			if ( $set['type'] === $spec->type->value && $set['subtype'] === $spec->subtype ) {
				return $id;
			}
		}
		return null;
	}

	/**
	 * Whether the set a spec reads is new and its first rebuild has not finished: rows of older objects are missing.
	 *
	 * @param QuerySpec $spec Query.
	 * @return bool
	 */
	public function filling( QuerySpec $spec ): bool {
		$id = $this->setId( $spec );
		return null !== $id && in_array( SlotAssigner::FILLING, $this->pivot->pendingSlots( $id ), true );
	}

	/**
	 * Resolve everything the compiler needs for a type.
	 *
	 * @param QuerySpec $spec Query.
	 * @return array{pivot:int,slots:array<string,array{id:int,name:string,table:DataTable}>,fields:array<string,FieldDef>,rowSlots:array<string,array{id:int,slots:array<string,array{name:string,table:DataTable,id:int}>}>,stats:array<string,array{rows:int,distinct:int}>}|null
	 * @throws UnsupportedQueryException When a field name used by the query is ambiguous.
	 */
	private function resolve( QuerySpec $spec ): ?array {
		$pivotId = $this->setId( $spec );
		if ( null === $pivotId ) {
			return null;
		}

		$fields = array();
		$stats  = array();
		$by     = FieldMap::topRows( $this->db );
		$used   = array();
		foreach ( $spec->conditions as $c ) {
			$used[ $c->field ] = true;
		}
		foreach ( $spec->masks as $m ) {
			$used[ $m->field ] = true;
		}
		foreach ( $spec->groups as $g ) {
			$used += array_fill_keys( $g->fields(), true );
		}
		foreach ( $spec->orders as $o ) {
			$used[ $o[0] ] = true;
		}
		$scope = new FieldScope();
		foreach ( $by as $name => $cands ) {
			try {
				$r = $scope->choose( $cands, $spec->type, $spec->subtype, (string) $name );
			} catch ( \InvalidArgumentException $e ) {
				if ( isset( $used[ (string) $name ] ) || isset( $used[ Compiler::field( (string) $name ) ] ) ) {
					throw new UnsupportedQueryException( $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				continue;
			}
			if ( null === $r ) {
				continue;
			}
			$name            = (string) $name;
			$fields[ $name ] = new FieldDef( (int) $r['field_id'], (string) $r['field_key'], $name, 0, DataTable::from( (string) $r['data_table'] ), 1 === (int) $r['multi'] );
			$stats[ $name ]  = array(
				'rows'     => (int) ( $r['row_count'] ?? 0 ),
				'distinct' => (int) ( $r['distinct_count'] ?? 0 ),
			);
		}
		$slots    = array();
		$rowSlots = array();
		$pending  = array_flip( $this->pivot->pendingSlots( $pivotId ) );
		$defs     = FieldMap::rows( $this->db );
		foreach ( $this->sets()[ $pivotId ]['slots'] as $slot ) {
			$f = $defs[ $slot['field'] ] ?? null;
			if ( null === $f ) {
				continue; // The field is gone.
			}
			if ( 0 === $slot['series'] ) {
				$slots[ $slot['slot'] ] = array(
					'id'     => $slot['field'],
					'key'    => (string) $f['field_key'],
					'name'   => (string) $f['field_name'],
					'table'  => DataTable::from( (string) $f['data_table'] ),
					'rollup' => $slot['rollup'],
					'parent' => (string) ( $defs[ (int) $f['parent_id'] ]['field_key'] ?? '' ),
				);
				continue;
			}
			$series = $defs[ $slot['series'] ] ?? null;
			if ( null === $series ) {
				continue;
			}
			$sn = (string) $series['field_name'];
			if ( isset( $pending[ RowPivot::pendingName( $slot['series'], $slot['slot'] ) ] ) ) {
				continue; // Not filled yet.
			}
			if ( isset( $rowSlots[ $sn ] ) && $rowSlots[ $sn ]['id'] !== $slot['series'] ) {
				// Two Series of one name on the post type: the one a plain condition on that name reads, or the first.
				if ( ! isset( $fields[ $sn ] ) || $fields[ $sn ]->id !== $slot['series'] ) {
					continue;
				}
				unset( $rowSlots[ $sn ] );
			}
			$rowSlots[ $sn ] ??= array(
				'id'    => $slot['series'],
				'slots' => array(),
			);

			$rowSlots[ $sn ]['slots'][ $slot['slot'] ] = array(
				'name'  => (string) $f['field_name'],
				'table' => DataTable::from( (string) $f['data_table'] ),
				'id'    => $slot['field'],
			);
		}

		return array(
			'pivot'    => $pivotId,
			'slots'    => array_diff_key( $slots, $pending ),
			'fields'   => $fields,
			'rowSlots' => $rowSlots,
			'stats'    => $stats,
		);
	}
}

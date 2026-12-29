<?php
/**
 * Query context and nfields_query() against real NF tables (WP 3.2b).
 *
 * @package NF
 */

use NFields\Pivot\Pivot;
use NFields\Query\QueryContext;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Query ids, counts, SQL text and explain output on a slotted field and a probed field.
 */
class QueryContextTest extends WP_UnitTestCase {

	private const TYPE = 'nfields_ctx_event';

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Pivot.
	 *
	 * @var Pivot
	 */
	private Pivot $pivot;

	/**
	 * Pivot set id.
	 *
	 * @var int
	 */
	private int $pivot_id;

	/**
	 * Context under test.
	 *
	 * @var QueryContext
	 */
	private QueryContext $context;

	/**
	 * Post IDs created.
	 *
	 * @var int[]
	 */
	private array $ids = array();

	/**
	 * Fields `price` (slotted int) and `seats` (int without a slot).
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		register_post_type( self::TYPE );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t32b%' ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		$fields->register( 'field_t32b_price', 'ctxprice', DataTable::Int );
		$fields->register( 'field_t32b_seats', 'ctxseats', DataTable::Int );
		$this->store    = new Store( $db, $fields );
		$this->pivot    = new Pivot( $db, $fields, $this->store );
		$this->pivot_id = $this->pivot->setId( ObjectType::Post, self::TYPE );
		$this->clean();
		$this->pivot->assignSlot( $this->pivot_id, 'field_t32b_price', 'i1' );
		$this->context = new QueryContext( $db, $this->pivot, $this->pivot->dictionary() );
	}

	/**
	 * Remove test data.
	 */
	public function tear_down() {
		foreach ( $this->ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		$this->clean();
		parent::tear_down();
	}

	/**
	 * Delete pivot data of the test set.
	 */
	private function clean(): void {
		$db = nfields_db();
		foreach ( array( 'nfields_pivot', 'nfields_row_pivot', 'nfields_pivot_slots' ) as $t ) {
			$db->execute( 'DELETE FROM ' . $db->table( $t ) . ' WHERE pivot_id = ?', array( $this->pivot_id ) );
		}
	}

	/**
	 * Create an object with values and a pivot row.
	 *
	 * @param int $price Price.
	 * @param int $seats Seats.
	 * @return int
	 */
	private function make( int $price, int $seats ): int {
		$id          = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$this->ids[] = $id;
		$this->store->set( ObjectType::Post, $id, 'field_t32b_price', $price );
		$this->store->set( ObjectType::Post, $id, 'field_t32b_seats', $seats );
		$this->pivot->sync( $this->pivot_id, $id, array( 'status' => 1 ) );
		return $id;
	}

	/**
	 * A builder bound to the test context.
	 */
	private function q(): NFields\Query\Builder {
		return new NFields\Query\Builder( self::TYPE, $this->context );
	}

	/**
	 * Slotted condition, order, limit and count.
	 */
	public function test_ids_and_count_on_slot(): void {
		$a = $this->make( 30, 1 );
		$b = $this->make( 10, 2 );
		$c = $this->make( 20, 3 );
		$this->assertSame( array( $b, $c, $a ), $this->q()->orderBy( 'ctxprice' )->ids() );
		$this->assertSame( array( $c, $a ), $this->q()->where( 'ctxprice', '>=', 20 )->orderBy( 'ctxprice' )->ids() );
		$this->assertSame( array( $b ), $this->q()->orderBy( 'ctxprice' )->limit( 1 )->ids() );
		$this->assertSame( 3, $this->q()->limit( 1 )->count(), 'count ignores limit' );
		$this->assertSame( 2, $this->q()->whereBetween( 'ctxprice', array( 10, 20 ) )->count() );
	}

	/**
	 * A field without a slot is answered by a typed-table probe.
	 */
	public function test_ids_on_probed_field(): void {
		$this->make( 1, 5 );
		$b = $this->make( 2, 7 );
		$this->assertSame( array( $b ), $this->q()->where( 'ctxseats', 7 )->ids() );
	}

	/**
	 * Publish only by default; other statuses on request.
	 */
	public function test_status_filter(): void {
		$a = $this->make( 1, 1 );
		$this->pivot->sync( $this->pivot_id, $a, array( 'status' => 2 ) );
		$this->assertSame( array(), $this->q()->ids() );
		$this->assertCount( 1, $this->q()->status( array( 'publish', 'draft', 'pending', 'private' ) )->ids() );
	}

	/**
	 * Unknown type: no pivot set, no results, no error.
	 */
	public function test_type_without_set_is_empty(): void {
		$q = new NFields\Query\Builder( 'nfields_ctx_never_stored', $this->context );
		$this->assertSame( array(), $q->ids() );
		$this->assertSame( 0, $q->count() );
		$this->assertSame( '', $q->toSql() );
	}

	/**
	 * The SQL text inlines values; explain output carries the plan and the database's rows.
	 */
	public function test_to_sql_and_explain(): void {
		$this->make( 5, 1 );
		$q = $this->q()->where( 'ctxprice', '>', 3 );
		$this->assertStringContainsString( '> 3', $q->toSql() );
		$e = $q->explain();
		$this->assertArrayHasKey( 'plan', $e );
		$this->assertNotEmpty( $e['db'] );
	}

	/**
	 * The explain output still says how many rows to expect; the query itself never counts its whole set.
	 */
	public function test_row_estimate_is_for_explain_only(): void {
		$this->make( 1, 1 );
		$this->make( 2, 1 );
		$this->assertSame( 2, $this->q()->explain()['plan']['estimated_rows'] );
		global $wpdb;
		$this->q()->ids();
		$before = $wpdb->num_queries;
		$this->q()->where( 'ctxprice', '>', 1 )->ids();
		$this->assertSame( 1, $wpdb->num_queries - $before, 'definitions are held for the request' );
	}

	/**
	 * A slot assigned after the first query of the request is used by the next one.
	 */
	public function test_slot_assigned_mid_request_is_seen(): void {
		$a = $this->make( 1, 5 );
		$b = $this->make( 2, 3 );
		$this->assertSame( array( $a, $b ), $this->q()->orderBy( 'ctxprice' )->ids() );
		$this->pivot->assignSlot( $this->pivot_id, 'field_t32b_seats', 'i2' );
		$this->pivot->rebuild( $this->pivot_id );
		$this->assertSame( array( $b, $a ), $this->q()->orderBy( 'ctxseats' )->ids() );
	}

	/**
	 * The nfields_query function is bound to the plugin's context.
	 */
	public function test_nfields_query_function(): void {
		$this->assertInstanceOf( NFields\Query\Builder::class, nfields_query( self::TYPE ) );
	}

	/**
	 * A spec-only builder refuses to run.
	 */
	public function test_builder_without_context_throws(): void {
		$this->expectException( LogicException::class );
		( new NFields\Query\Builder( 'event' ) )->ids();
	}

	/**
	 * Posts hydrate to native WP_Post objects in query order.
	 */
	public function test_posts_in_query_order(): void {
		$a = $this->make( 30, 1 );
		$b = $this->make( 10, 2 );

		$posts = $this->q()->orderBy( 'ctxprice' )->posts();
		$this->assertSame( array( $b, $a ), wp_list_pluck( $posts, 'ID' ) );
		$this->assertInstanceOf( WP_Post::class, $posts[0] );
		$this->assertSame( array(), ( new NFields\Query\Builder( 'nfields_ctx_never_stored', $this->context ) )->posts() );
	}

	/**
	 * Terms hydration refuses a post query.
	 */
	public function test_hydrators_check_target_type(): void {
		$this->expectException( LogicException::class );
		$this->q()->terms();
	}

	/**
	 * Users hydration on a post query throws.
	 */
	public function test_users_on_post_query_throws(): void {
		$this->expectException( LogicException::class );
		$this->q()->users();
	}

	/**
	 * Posts hydration on a user query throws.
	 */
	public function test_posts_on_user_query_throws(): void {
		$this->expectException( LogicException::class );
		( new NFields\Query\Builder( 'user', $this->context ) )->posts();
	}

	/**
	 * Related-object condition is an equality on the relationship field and needs a positive id.
	 */
	public function test_where_related(): void {
		$this->make( 1, 5 );
		$b = $this->make( 2, 7 );
		$this->assertSame( array( $b ), $this->q()->whereRelated( 'ctxseats', 7 )->ids() );
		$this->expectException( InvalidArgumentException::class );
		$this->q()->whereRelated( 'ctxseats', 0 );
	}

	/**
	 * Projection returns typed values per matching object in query order, and nulls for missing ones.
	 */
	public function test_values_projection(): void {
		$a = $this->make( 30, 1 );
		$b = $this->make( 10, 2 );
		$this->assertSame(
			array(
				array(
					'id'       => $b,
					'ctxprice' => 10,
					'ctxseats' => 2,
				),
				array(
					'id'       => $a,
					'ctxprice' => 30,
					'ctxseats' => 1,
				),
			),
			$this->q()->orderBy( 'ctxprice' )->values( array( 'ctxprice', 'ctxseats' ) )
		);
		$this->assertSame( array(), ( new NFields\Query\Builder( 'nfields_ctx_never_stored', $this->context ) )->values( array( 'ctxprice' ) ) );
	}

	/**
	 * Unknown fields are refused.
	 */
	public function test_values_unknown_field_throws(): void {
		$this->make( 1, 1 );
		$this->expectException( InvalidArgumentException::class );
		$this->q()->values( array( 'ctx_missing' ) );
	}

	/**
	 * The wp_query() builder test returns a WP_Query with the page, the live total and page count, without core SQL for the posts.
	 */
	public function test_wp_query_found_posts_and_pages(): void {
		$this->make( 30, 1 );
		$b = $this->make( 10, 2 );
		$c = $this->make( 20, 3 );

		$query = $this->q()->orderBy( 'ctxprice' )->limit( 2 )->wp_query();
		$this->assertInstanceOf( WP_Query::class, $query );
		$this->assertSame( array( $b, $c ), wp_list_pluck( $query->posts, 'ID' ) );
		$this->assertSame( 3, $query->found_posts );
		$this->assertSame( 2, $query->max_num_pages );
		$this->assertTrue( $query->have_posts() );
		$this->assertStringNotContainsString( 'FOUND_ROWS', $GLOBALS['wpdb']->last_query );

		$deep = $this->q()->orderBy( 'ctxprice' )->limit( 2 )->offset( 10 )->wp_query();
		$this->assertSame( array(), $deep->posts );
		$this->assertSame( 3, $deep->found_posts, 'past the end still reports the total' );
		$this->assertSame( 2, $deep->max_num_pages );
	}

	/**
	 * The wp_query() call on a user query throws.
	 */
	public function test_wp_query_on_user_query_throws(): void {
		$this->expectException( LogicException::class );
		( new NFields\Query\Builder( 'user', $this->context ) )->wp_query();
	}

	/**
	 * Seek pagination: cursor pages cover the set once, in order, with ties on the sort value.
	 */
	public function test_after_cursor_pages(): void {
		$a = $this->make( 10, 1 );
		$b = $this->make( 20, 1 );
		$c = $this->make( 20, 1 );
		$d = $this->make( 30, 1 );
		$e = $this->make( 40, 1 );
		$q = $this->q()->orderBy( 'ctxprice' )->limit( 2 );

		$page1 = $q->ids();
		$this->assertSame( array( $a, $b ), $page1 );
		$cursor = $q->cursor( $page1[1] );
		$this->assertIsString( $cursor );
		$page2 = $this->q()->orderBy( 'ctxprice' )->limit( 2 )->after( $cursor )->ids();
		$this->assertSame( array( $c, $d ), $page2, 'a tie on price continues with the next id' );
		$page3 = $this->q()->orderBy( 'ctxprice' )->limit( 2 )->after( (string) $q->cursor( $page2[1] ) )->ids();
		$this->assertSame( array( $e ), $page3 );

		$desc = $this->q()->orderBy( 'ctxprice', 'DESC' )->limit( 2 );
		$this->assertSame( array( $e, $d ), $desc->ids() );
		$this->assertSame( array( $c, $b ), $this->q()->orderBy( 'ctxprice', 'DESC' )->limit( 2 )->after( (string) $desc->cursor( $d ) )->ids() );
	}

	/**
	 * A malformed cursor throws.
	 */
	public function test_after_rejects_bad_cursor(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->q()->after( '!!!' );
	}

	/**
	 * Chunking visits every match once and can stop early.
	 */
	public function test_chunk_visits_all(): void {
		$ids = array();
		foreach ( array( 5, 15, 25, 35, 45 ) as $p ) {
			$ids[] = $this->make( $p, 1 );
		}
		$sizes = array();
		$seen  = array();
		$n     = $this->q()->orderBy( 'ctxprice' )->chunk(
			2,
			function ( array $posts ) use ( &$sizes, &$seen ) {
				$sizes[] = count( $posts );
				foreach ( $posts as $post ) {
					$seen[] = $post->ID;
				}
			}
		);
		$this->assertSame( 5, $n );
		$this->assertSame( array( 2, 2, 1 ), $sizes );
		$this->assertSame( $ids, $seen );

		$calls = 0;
		$this->q()->orderBy( 'ctxprice' )->chunk(
			2,
			function () use ( &$calls ) {
				++$calls;
				return false;
			}
		);
		$this->assertSame( 1, $calls );
	}

	/**
	 * The search and tax filters narrow through core ids combined with a field filter.
	 */
	public function test_search_and_tax(): void {
		register_taxonomy( 'nfields_ctx_region', self::TYPE );
		$a = $this->make( 10, 1 );
		$b = $this->make( 20, 1 );
		$c = $this->make( 30, 1 );
		wp_update_post(
			array(
				'ID'         => $b,
				'post_title' => 'Jazz night',
			)
		);
		wp_update_post(
			array(
				'ID'         => $c,
				'post_title' => 'Jazz brunch',
			)
		);
		wp_set_object_terms( $a, array( 'varna' ), 'nfields_ctx_region' );
		wp_set_object_terms( $c, array( 'varna' ), 'nfields_ctx_region' );

		$this->assertSame( array( $b, $c ), $this->q()->search( 'jazz' )->orderBy( 'ctxprice' )->ids() );
		$this->assertSame( array( $c ), $this->q()->search( 'jazz' )->where( 'ctxprice', '>', 20 )->ids() );
		$this->assertSame( array( $a, $c ), $this->q()->tax( 'nfields_ctx_region', 'varna' )->orderBy( 'ctxprice' )->ids() );
		$this->assertSame( array( $c ), $this->q()->tax( 'nfields_ctx_region', 'varna' )->search( 'jazz' )->ids() );
		$this->assertSame( array(), $this->q()->tax( 'nfields_ctx_region', 'missing' )->ids() );
		$this->assertSame( 2, $this->q()->tax( 'nfields_ctx_region', 'varna' )->count() );
	}

	/**
	 * Cursors cross NULL sort values in both directions without dropping rows.
	 */
	public function test_after_with_null_sort_values(): void {
		$a = $this->make( 10, 1 );
		$b = $this->make( 20, 1 );
		$n = $this->make( 30, 1 );
		$m = $this->make( 40, 1 );
		nfields_db()->execute( 'UPDATE ' . nfields_db()->table( 'nfields_pivot' ) . ' SET i1 = NULL WHERE pivot_id = ? AND object_id IN (?, ?)', array( $this->pivot_id, $n, $m ) );
		foreach ( array( 'ASC', 'DESC' ) as $dir ) {
			$full = $this->q()->orderBy( 'ctxprice', $dir )->ids();
			$this->assertCount( 4, $full );
			$seen = array();
			$this->q()->orderBy( 'ctxprice', $dir )->chunk(
				1,
				function ( array $posts ) use ( &$seen ) {
					$seen[] = $posts[0]->ID;
				}
			);
			$this->assertSame( $full, $seen, "chunk visits NULL rows ($dir)" );
		}
		$this->assertSame( array( $a, $b ), array_values( array_intersect( $this->q()->orderBy( 'ctxprice' )->ids(), array( $a, $b ) ) ) );
	}

	/**
	 * A pending slot is ignored by the resolver until it is cleared.
	 */
	public function test_pending_slot_hidden_from_queries(): void {
		$this->pivot->markPending( $this->pivot_id, array( 'i1' ) );
		$sql = $this->q()->where( 'ctxprice', '>', 1 )->toSql();
		$this->assertStringNotContainsString( 'i1', $sql );
		$this->pivot->clearPending( $this->pivot_id );
		$sql = $this->q()->where( 'ctxprice', '>', 1 )->toSql();
		$this->assertStringContainsString( 'i1', $sql );
	}

	/**
	 * An anonymous front-end count with no free count slot degrades to null, or an estimate, and fires the action.
	 */
	public function test_anonymous_count_without_slot_degrades(): void {
		$this->make( 10, 1 );
		$this->make( 20, 1 );
		$q     = fn() => $this->q()->where( 'ctxprice', '>', 5 );
		add_filter( 'nfields/rest/cold_slots', static fn(): array => array( 'count' => 0 ) );
		$fired = 0;
		add_action(
			'nfields/query/count_degraded',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		\NFields\Query\ColdWork::forceAnonymous( true );
		try {
			$this->assertNull( $q()->countOrNull() );
			$this->assertSame( 1, $fired );
			$this->assertSame( 2, $q()->count() );
			$this->assertSame( 2, $q()->limit( 1 )->wp_query()->max_num_pages );
			// A caller-held slot (REST) is not slotted twice.
			$this->assertSame( 2, \NFields\Query\ColdWork::scope( fn(): int => $q()->count() ) );
		} finally {
			\NFields\Query\ColdWork::forceAnonymous( null );
		}
	}

	/**
	 * A count the cache already holds needs no slot and is not degraded.
	 */
	public function test_warm_count_is_exempt_from_slots(): void {
		$this->make( 10, 1 );
		$q = fn() => $this->q()->where( 'ctxprice', '>', 5 );
		$this->assertNull( $q()->warmCount() );
		$this->assertSame( 1, $q()->count() );
		$this->assertSame( 1, $q()->warmCount() );
		add_filter( 'nfields/rest/cold_slots', static fn(): array => array( 'count' => 0 ) );
		\NFields\Query\ColdWork::forceAnonymous( true );
		try {
			$this->assertSame( 1, $q()->countOrNull() );
		} finally {
			\NFields\Query\ColdWork::forceAnonymous( null );
		}
	}

	/**
	 * Anonymous cold statements carry the timeout hint; exempt requests do not.
	 */
	public function test_cold_statement_carries_timeout_hint(): void {
		$this->make( 10, 1 );
		$seen = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$seen ) {
				if ( str_contains( (string) $sql, 'nfields_pivot' ) && str_contains( (string) $sql, 'object_id' ) ) {
					$seen[] = (string) $sql;
				}
				return $sql;
			}
		);
		$this->q()->where( 'ctxprice', '>', 5 )->ids();
		\NFields\Query\ColdWork::forceAnonymous( true );
		try {
			$this->q()->where( 'ctxprice', '>', 5 )->ids();
		} finally {
			\NFields\Query\ColdWork::forceAnonymous( null );
		}
		$this->assertCount( 2, $seen );
		$this->assertStringNotContainsString( 'MAX_EXECUTION_TIME', $seen[0] );
		$this->assertStringContainsString( nfields_db()->dialect() instanceof \NFields\Backend\MariaDbDialect ? 'max_statement_time=0.250 ' : 'MAX_EXECUTION_TIME(250)', (string) end( $seen ) );
	}

	/**
	 * A type with no pivot set is not a warm hit, so injected runners and slots still apply.
	 */
	public function test_warm_count_is_null_without_a_set(): void {
		$b = new NFields\Query\Builder( 'nfields_ctx_none_type', $this->context );
		$this->assertNull( $b->warmCount() );
		$this->assertSame( 0, $b->count() );
	}

	/**
	 * Field kinds follow the ACF type, and a scoped copy only sees owned fields (WP 3.17).
	 */
	public function test_field_kind_by_acf_type_and_owned_scope(): void {
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$fields->register( 'field_t32b_when', 'ctxwhen', DataTable::Date );
		$fields->register( 'field_t32b_day', 'ctxday', DataTable::Date );
		$fields->register( 'field_t32b_old', 'ctxold', DataTable::Date );
		$fields->register( 'field_t32b_open', 'ctxopen', DataTable::Int );
		$types = array(
			'field_t32b_when'  => 'date_time_picker',
			'field_t32b_day'   => 'date_picker',
			'field_t32b_open'  => 'time_picker',
			'field_t32b_price' => 'number',
		);
		$ctx   = new QueryContext( $db, $this->pivot, $this->pivot->dictionary(), static fn( string $k ): string => $types[ $k ] ?? '' );
		$this->assertSame( 'datetime', $ctx->fieldKind( 'ctxwhen', self::TYPE ) );
		$this->assertSame( 'date', $ctx->fieldKind( 'ctxday', self::TYPE ) );
		$this->assertSame( 'datemixed', $ctx->fieldKind( 'ctxold', self::TYPE ) );
		$this->assertNull( $ctx->fieldKind( 'ctxopen', self::TYPE ), 'time_picker meta is H:i:s, not an integer' );
		$this->assertSame( 'number', $ctx->fieldKind( 'ctxprice', self::TYPE ) );

		$scoped = $ctx->scoped( static fn( string $k ): bool => 'field_t32b_price' === $k );
		$this->assertSame( 'number', $scoped->fieldKind( 'ctxprice', self::TYPE ) );
		$this->assertTrue( $scoped->ownsField( 'ctxprice', self::TYPE ) );
		$this->assertNull( $scoped->fieldKind( 'ctxseats', self::TYPE ) );
		$this->assertFalse( $scoped->ownsField( 'ctxseats', self::TYPE ) );
		$this->assertTrue( $ctx->ownsField( 'ctxseats', self::TYPE ), 'the unscoped context is unchanged' );

		$this->assertNull( $ctx->fieldKind( 'ctxlate', self::TYPE ) );
		$fields->register( 'field_t32b_late', 'ctxlate', DataTable::Str );
		$this->assertSame( 'text', $ctx->fieldKind( 'ctxlate', self::TYPE ), 'a field registered later in the request is seen' );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key IN (?, ?, ?, ?, ?)', array( 'field_t32b_when', 'field_t32b_day', 'field_t32b_old', 'field_t32b_open', 'field_t32b_late' ) );
		$fields->flush();
	}
}

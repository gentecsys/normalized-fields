<?php
/**
 * WP_Query short-circuit through posts_pre_query and pagination parity (WP 3.3b).
 *
 * @package NF
 */

// phpcs:disable WordPress.DB.SlowDBQuery -- the test runs WP_Query with meta_key / meta_query against NF.

use NFields\Pivot\Pivot;
use NFields\Query\PreQuery;
use NFields\Query\QueryContext;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Same IDs, order, found_posts and max_num_pages as the arguments mean in core.
 */
class PreQueryTest extends WP_UnitTestCase {

	private const TYPE = 'nfields_pre_event';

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
	 * Hook object.
	 *
	 * @var PreQuery
	 */
	private PreQuery $hook;

	/**
	 * Post IDs created, in price order 10..70.
	 *
	 * @var int[]
	 */
	private array $ids = array();

	/**
	 * Seven posts with a slotted integer field `preprice`.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( self::TYPE );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t33b%' ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		$fields->register( 'field_t33b_price', 'preprice', DataTable::Int );
		$this->store = new Store( $db, $fields );
		$this->pivot = new Pivot( $db, $fields, $this->store );
		$pid         = $this->pivot->setId( ObjectType::Post, self::TYPE );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ?', array( $pid ) );
		$this->pivot->assignSlot( $pid, 'field_t33b_price', 'i1' );
		for ( $i = 1; $i <= 7; $i++ ) {
			$id          = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
			$this->ids[] = $id;
			$this->store->set( ObjectType::Post, $id, 'field_t33b_price', $i * 10 );
			$this->pivot->sync( $pid, $id, array( 'status' => 1 ) );
		}
		$this->hook = new PreQuery( new QueryContext( $db, $this->pivot, $this->pivot->dictionary() ) );
		$this->hook->register();
	}

	/**
	 * Remove hooks and data.
	 */
	public function tear_down() {
		remove_filter( 'posts_pre_query', array( $this->hook, 'answer' ), 10 );
		remove_filter( 'found_posts_query', array( $this->hook, 'foundPostsQuery' ), 10 );
		remove_filter( 'found_posts', array( $this->hook, 'foundPosts' ), 1 );
		foreach ( $this->ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		parent::tear_down();
	}

	/**
	 * Query args ordered by the field, three per page.
	 *
	 * @param array<string,mixed> $extra Extra arguments.
	 * @return WP_Query
	 */
	private function nfields_run( array $extra = array() ): WP_Query {
		return new WP_Query(
			array_merge(
				array(
					'post_type'      => self::TYPE,
					'meta_key'       => 'preprice',
					'orderby'        => 'meta_value_num',
					'order'          => 'ASC',
					'posts_per_page' => 3,
				),
				$extra
			)
		);
	}

	/**
	 * Pages one, two and the last.
	 */
	public function test_paged(): void {
		$q = $this->nfields_run();
		$this->assertSame( array_slice( $this->ids, 0, 3 ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 7, $q->found_posts );
		$this->assertSame( 3, $q->max_num_pages );
		$last = $this->nfields_run( array( 'paged' => 3 ) );
		$this->assertSame( array( $this->ids[6] ), wp_list_pluck( $last->posts, 'ID' ) );
		$this->assertSame( 7, $last->found_posts );
	}

	/**
	 * Past the last page is empty, as in core.
	 */
	public function test_past_last_page(): void {
		$q = $this->nfields_run( array( 'paged' => 4 ) );
		$this->assertSame( array(), $q->posts );
		$this->assertSame( 0, $q->post_count );
		$this->assertSame( 0, $q->found_posts );
		$this->assertSame( 0, $q->max_num_pages );
	}

	/**
	 * Offset overrides paged.
	 */
	public function test_offset_overrides_paged(): void {
		$q = $this->nfields_run(
			array(
				'offset' => 2,
				'paged'  => 3,
			)
		);
		$this->assertSame( array_slice( $this->ids, 2, 3 ), wp_list_pluck( $q->posts, 'ID' ) );
	}

	/**
	 * No limit: no count, all rows.
	 */
	public function test_nopaging_and_minus_one(): void {
		$this->assertSame( $this->ids, wp_list_pluck( $this->nfields_run( array( 'posts_per_page' => -1 ) )->posts, 'ID' ) );
		$this->assertSame( $this->ids, wp_list_pluck( $this->nfields_run( array( 'nopaging' => true ) )->posts, 'ID' ) );
	}

	/**
	 * `fields => ids` returns integers; `no_found_rows` skips the count.
	 */
	public function test_ids_and_no_found_rows(): void {
		$q = $this->nfields_run(
			array(
				'fields'        => 'ids',
				'no_found_rows' => true,
			)
		);
		$this->assertSame( array_slice( $this->ids, 0, 3 ), $q->posts );
		$this->assertSame( 0, $q->found_posts );
	}

	/**
	 * Another `found_posts` filter still runs after NF's early one.
	 */
	public function test_other_found_posts_filters_run(): void {
		$sub = static fn( $n ) => $n - 1;
		add_filter( 'found_posts', $sub, 10 );
		$q   = $this->nfields_run();
		remove_filter( 'found_posts', $sub, 10 );
		$this->assertSame( 6, $q->found_posts );
	}

	/**
	 * Capped count reports the cap plus one and flags the query; paging past the cap counts exactly.
	 */
	public function test_capped_count(): void {
		$cap = static fn() => 5;
		add_filter( 'nfields/count/cap', $cap );
		$q   = $this->nfields_run( array( 'nfields_count' => 'capped' ) );
		$this->assertSame( 6, $q->found_posts );
		$this->assertTrue( (bool) $q->get( 'nfields_count_capped' ) );
		$deep = $this->nfields_run(
			array(
				'nfields_count' => 'capped',
				'paged'         => 3,
			)
		);
		remove_filter( 'nfields/count/cap', $cap );
		$this->assertSame( 7, $deep->found_posts, 'page beyond the cap gets the exact count' );
	}

	/**
	 * Short-circuit mode is flagged on answered queries.
	 */
	public function test_mode_flag(): void {
		$this->assertSame( 'short-circuit', $this->nfields_run()->get( 'nfields_mode' ) );
	}

	/**
	 * Bridge sites: only queries on NF-owned fields are answered; plain post queries and unowned fields stay with core (WP 3.17).
	 */
	public function test_bridge_scope_answers_owned_fields_only(): void {
		remove_filter( 'posts_pre_query', array( $this->hook, 'answer' ), 10 );
		$db      = nfields_db();
		$context = new QueryContext( $db, $this->pivot, $this->pivot->dictionary() );
		foreach ( array( true, false ) as $owned ) {
			$hook = new PreQuery( $context->scoped( static fn( string $k ): bool => $owned && 'field_t33b_price' === $k ), true );
			add_filter( 'posts_pre_query', array( $hook, 'answer' ), 10, 2 );
			$this->assertSame( $owned ? 'short-circuit' : '', (string) $this->nfields_run()->get( 'nfields_mode' ), $owned ? 'owned' : 'not owned' );
			$plain = new WP_Query( array( 'post_type' => self::TYPE ) );
			$this->assertSame( '', (string) $plain->get( 'nfields_mode' ), 'plain query' );
			$this->assertSame( 7, $plain->found_posts );
			remove_filter( 'posts_pre_query', array( $hook, 'answer' ), 10 );
		}
		add_filter( 'posts_pre_query', array( $this->hook, 'answer' ), 10, 2 );
	}

	/**
	 * A clause filter from another plugin sends the query to core; suppress_filters overrides.
	 */
	public function test_clause_filter_passes_through(): void {
		$f      = static fn( $w ) => $w;
		add_filter( 'posts_where', $f );
		$passed = $this->nfields_run();
		$forced = $this->nfields_run( array( 'suppress_filters' => true ) );
		remove_filter( 'posts_where', $f );
		$this->assertNotSame( 'short-circuit', $passed->get( 'nfields_mode' ) );
		$this->assertSame( 'short-circuit', $forced->get( 'nfields_mode' ) );
	}

	/**
	 * Unmanaged keys, OR meta queries and search stay with core.
	 */
	public function test_untranslatable_passes_through(): void {
		foreach ( array(
			array( 's' => 'zzz' ),
			array( 'meta_key' => 'unmanaged_key' ),
			array(
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'   => 'preprice',
						'value' => 10,
					),
					array(
						'key'   => 'unmanaged_key',
						'value' => 10,
					),
				),
			),
		) as $extra ) {
			$q = new WP_Query( array_merge( array( 'post_type' => self::TYPE ), $extra ) );
			$this->assertNotSame( 'short-circuit', $q->get( 'nfields_mode' ) );
		}
	}

	/**
	 * Run a query as an anonymous visitor who may not count: no free slot, nothing cached.
	 *
	 * @param array<string,mixed> $extra Extra arguments.
	 * @return WP_Query
	 */
	private function nfields_visit( array $extra = array() ): WP_Query {
		$none = static fn(): array => array( 'count' => 0 );
		add_filter( 'nfields/rest/cold_slots', $none );
		NFields\Query\ColdWork::forceAnonymous( true );
		try {
			return $this->nfields_run( $extra );
		} finally {
			NFields\Query\ColdWork::forceAnonymous( null );
			remove_filter( 'nfields/rest/cold_slots', $none );
		}
	}

	/**
	 * Forget every stored total.
	 */
	private function nfields_forget(): void {
		wp_cache_flush();
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_count_cache' ) );
	}

	/**
	 * Arguments that filter, so the total does not come from the rollup.
	 *
	 * @param array<string,mixed> $extra Extra arguments.
	 * @return array<string,mixed>
	 */
	private function nfields_filtered( array $extra = array() ): array {
		return $extra + array(
			'post_status' => 'publish', // Alike for an editor, whose default has private posts too.
			'meta_query'  => array(
				array(
					'key'     => 'preprice',
					'value'   => 1,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
			),
		);
	}

	/**
	 * A visitor who gets no count slot still gets pagination, from a count that stops at the cap.
	 */
	public function test_visitor_without_a_count_keeps_pagination(): void {
		$this->nfields_forget();
		$q = $this->nfields_visit( $this->nfields_filtered() );
		$this->assertSame( 'short-circuit', $q->get( 'nfields_mode' ) );
		$this->assertSame( array( 7, 3 ), array( $q->found_posts, $q->max_num_pages ) );

		$cap = static fn(): int => 2;
		add_filter( 'nfields/count/cap', $cap );
		$q   = $this->nfields_visit( $this->nfields_filtered() );
		$this->assertSame( array( 4, 2 ), array( $q->found_posts, $q->max_num_pages ), 'There is at least a next page.' );
		$q = $this->nfields_visit( $this->nfields_filtered( array( 'paged' => 2 ) ) );
		$this->assertSame( array( 7, 3 ), array( $q->found_posts, $q->max_num_pages ) );
		$q = $this->nfields_visit( $this->nfields_filtered( array( 'paged' => 3 ) ) );
		$this->assertSame( array( 7, 3 ), array( $q->found_posts, $q->max_num_pages ), 'A page that is not full is the last.' );
		remove_filter( 'nfields/count/cap', $cap );
	}

	/**
	 * A visitor who gets no count slot sees the last known total, from the object cache or the table, after a write.
	 */
	public function test_visitor_without_a_count_sees_the_last_total(): void {
		$cap = static fn(): int => 2; // Only a total known from before can be 7.
		foreach ( array( false, true ) as $flush ) {
			$this->nfields_forget();
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			$this->assertSame( 7, $this->nfields_run( $this->nfields_filtered() )->found_posts );
			wp_set_current_user( 0 );
			$this->store->set( ObjectType::Post, $this->ids[0], 'field_t33b_price', 5 + (int) $flush );
			$this->pivot->sync( $this->pivot->setId( ObjectType::Post, self::TYPE ), $this->ids[0], array( 'status' => 1 ) );
			if ( $flush ) {
				wp_cache_flush();
			}
			add_filter( 'nfields/count/cap', $cap );
			$this->assertSame( 7, $this->nfields_visit( $this->nfields_filtered() )->found_posts );
			remove_filter( 'nfields/count/cap', $cap );
		}
	}

	/**
	 * When no count finishes in time, the rows on the page still prove there is one, and a full page a next one.
	 */
	public function test_count_timeout_keeps_pagination(): void {
		global $wpdb;
		$this->nfields_forget();
		// Both servers' timeouts are told by their message; a missing table of that name carries it.
		$slow  = static fn( $sql ) => str_contains( (string) $sql, 'COUNT(*) AS c' ) ? 'SELECT 1 FROM `maximum statement execution time`' : $sql;
		add_filter( 'query', $slow );
		$quiet = $wpdb->suppress_errors( true );
		NFields\Query\ColdWork::forceAnonymous( true );
		try {
			$q = $this->nfields_run( $this->nfields_filtered( array( 'paged' => 2 ) ) );
		} finally {
			NFields\Query\ColdWork::forceAnonymous( null );
			$wpdb->suppress_errors( $quiet );
			remove_filter( 'query', $slow );
		}
		$this->assertSame( 'short-circuit', $q->get( 'nfields_mode' ) );
		$this->assertCount( 3, $q->posts );
		$this->assertSame( array( 7, 3 ), array( $q->found_posts, $q->max_num_pages ) );
	}
}

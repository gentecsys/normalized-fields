<?php
/**
 * Hybrid mode, small path: NF conditions become post__in, core never reads wp_postmeta for them (WP 3.3c2a).
 *
 * @package NF
 */

// phpcs:disable WordPress.DB.SlowDBQuery -- the test runs WP_Query with meta_key / meta_query against NF.

use NFields\Pivot\Pivot;
use NFields\Query\Hybrid;
use NFields\Query\PreQuery;
use NFields\Query\QueryContext;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Posts with an NF-only field (nothing in wp_postmeta) are found through post__in.
 */
class HybridTest extends WP_UnitTestCase {

	private const TYPE = 'nfields_hy_event';

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Hook object.
	 *
	 * @var Hybrid
	 */
	private Hybrid $hook;

	/**
	 * Post IDs in price order 10..70; titles are in reverse alphabetical order of price.
	 *
	 * @var int[]
	 */
	private array $ids = array();

	/**
	 * Pivot.
	 *
	 * @var Pivot
	 */
	private Pivot $pivot;

	/**
	 * Pivot set of the test type.
	 *
	 * @var int
	 */
	private int $pid = 0;

	/**
	 * Seven posts with a slotted integer field `hyprice`, stored in NF only.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( self::TYPE );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t33c2a%' ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		$fields->register( 'field_t33c2a_price', 'hyprice', DataTable::Int );
		$this->store = new Store( $db, $fields );
		$pivot       = new Pivot( $db, $fields, $this->store );
		$pid         = $pivot->setId( ObjectType::Post, self::TYPE );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ?', array( $pid ) );
		$pivot->assignSlot( $pid, 'field_t33c2a_price', 'i1' );
		$this->pivot = $pivot;
		$this->pid   = $pid;
		for ( $i = 1; $i <= 7; $i++ ) {
			$id          = self::factory()->post->create(
				array(
					'post_type'  => self::TYPE,
					'post_title' => 'Title ' . ( 8 - $i ),
				)
			);
			$this->ids[] = $id;
			$this->store->set( ObjectType::Post, $id, 'field_t33c2a_price', $i * 10 );
			$pivot->sync( $pid, $id, array( 'status' => 1 ) );
		}
		$context    = new QueryContext( $db, $pivot, $pivot->dictionary() );
		$this->hook = new Hybrid( $context, new PreQuery( $context ) );
		$this->hook->register();
	}

	/**
	 * Remove hooks and data.
	 */
	public function tear_down() {
		remove_filter( 'posts_where', array( $this, 'hy_where' ) );
		remove_all_filters( 'nfields/hybrid/in_core_query' );
		remove_all_filters( 'nfields/hybrid/id_cap' );
		remove_all_filters( 'nfields/hybrid/set_max' );
		remove_all_filters( 'nfields/hybrid/chunk' );
		remove_all_filters( 'nfields/hybrid/cold_slots' );
		remove_all_filters( 'nfields/hybrid/cold_wait' );
		remove_action( 'pre_get_posts', array( $this->hook, 'apply' ), 9999 );
		remove_filter( 'posts_pre_query', array( $this->hook, 'guardHandBack' ), 20 );
		remove_filter( 'found_posts', array( $this->hook, 'foundPosts' ), 1 );
		remove_filter( 'the_posts', array( $this->hook, 'restorePaging' ), 1 );
		delete_option( 'sticky_posts' );
		foreach ( $this->ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
			wp_delete_post( $id, true );
		}
		parent::tear_down();
	}

	/**
	 * Run a query the full short-circuit would not answer (a core-only menu_order filter), so the hybrid path takes it.
	 *
	 * @param array<string,mixed> $extra Extra arguments.
	 * @return WP_Query
	 */
	private function hy_run( array $extra = array() ): WP_Query {
		return new WP_Query(
			array_merge(
				array(
					'post_type'  => self::TYPE,
					'menu_order' => 0, // Core-only filter, so the hybrid path takes the query.
					'orderby'    => 'title',
					'order'      => 'ASC',
				),
				$extra
			)
		);
	}

	/**
	 * An NF clause filters through IDs; wp_postmeta holds nothing for the key.
	 */
	public function test_meta_query_clause_resolves_to_ids(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test checks core's table is empty for the key.
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = 'hyprice'" ) );
		$q = $this->hy_run(
			array(
				'meta_query' => array(
					array(
						'key'     => 'hyprice',
						'value'   => 50,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertEqualsCanonicalizing( array_slice( $this->ids, 4 ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 3, $q->found_posts );
		// Core's own order (title ASC) is kept: price 70 has the smallest title.
		$this->assertSame( array_reverse( array_slice( $this->ids, 4 ) ), wp_list_pluck( $q->posts, 'ID' ) );
	}

	/**
	 * Ordering by the NF field follows NF's order.
	 */
	public function test_orders_by_nfields_field(): void {
		$q = $this->hy_run(
			array(
				'meta_key' => 'hyprice',
				'orderby'  => 'meta_value_num',
				'order'    => 'DESC',
			)
		);
		$this->assertSame( array_reverse( $this->ids ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( '', (string) $q->get( 'meta_key' ) );
	}

	/**
	 * A core meta clause stays with core and is combined with the NF clause.
	 */
	public function test_core_meta_clause_is_kept(): void {
		update_post_meta( $this->ids[5], 'color', 'red' );
		update_post_meta( $this->ids[1], 'color', 'red' );
		$q = $this->hy_run(
			array(
				'meta_query' => array(
					array(
						'key'     => 'hyprice',
						'value'   => 40,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
					array(
						'key'   => 'color',
						'value' => 'red',
					),
				),
			)
		);
		$this->assertSame( array( $this->ids[5] ), wp_list_pluck( $q->posts, 'ID' ) );
	}

	/**
	 * An existing post__in is intersected.
	 */
	public function test_intersects_existing_post_in(): void {
		$q = $this->hy_run(
			array(
				'post__in'   => array( $this->ids[0], $this->ids[5], $this->ids[6] ),
				'meta_query' => array(
					array(
						'key'     => 'hyprice',
						'value'   => 50,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		$this->assertEqualsCanonicalizing( array( $this->ids[5], $this->ids[6] ), wp_list_pluck( $q->posts, 'ID' ) );
	}

	/**
	 * No match gives no rows, not every post.
	 */
	public function test_no_match_returns_nothing(): void {
		$q = $this->hy_run(
			array(
				'meta_query' => array(
					array(
						'key'     => 'hyprice',
						'value'   => 999,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		$this->assertSame( array(), $q->posts );
	}

	/**
	 * A stale schema fails closed instead of reading wp_postmeta.
	 */
	public function test_stale_schema_fails_closed(): void {
		$this->setExpectedIncorrectUsage( Hybrid::class );
		update_option( NFields\Install\Upgrader::OPTION, 0 );
		$fired = 0;
		$count = static function () use ( &$fired ): void {
			++$fired;
		};
		add_action( 'nfields/hybrid/failed', $count );
		$q = $this->hy_run( array( 'meta_key' => 'hyprice' ) );
		remove_action( 'nfields/hybrid/failed', $count );
		$this->assertSame( array(), $q->posts );
		$this->assertSame( 'hybrid-failed', $q->get( 'nfields_mode' ) );
		$this->assertSame( 1, $fired );
	}

	/**
	 * Post type 'any' or several types: an NF key never reaches wp_postmeta.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public function multi_type_provider(): array {
		return array(
			'any'      => array( 'any' ),
			'two-type' => array( array( self::TYPE, 'page' ) ),
		);
	}

	/**
	 * An NF key is answered by NF when the query can reach several post types.
	 *
	 * @dataProvider multi_type_provider
	 * @param mixed $type post_type value.
	 */
	public function test_several_post_types_answer_an_nfields_key( $type ): void {
		$q = $this->hy_run(
			array(
				'post_type'  => $type,
				'meta_query' => array(
					array(
						'key'     => 'hyprice',
						'value'   => 50,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		$this->assertSame( 'exact', $q->get( 'nfields_mode' ) );
		$expected = 'any' === $type ? array() : array_reverse( array_slice( $this->ids, 4 ) ); // 'any' skips the test type: it is not public.
		$this->assertSame( $expected, wp_list_pluck( $q->posts, 'ID' ) );
	}

	/**
	 * A multi-type query without NF fields is left to core.
	 */
	public function test_several_post_types_without_nfields_key_untouched(): void {
		$q = $this->hy_run( array( 'post_type' => 'any' ) );
		$this->assertNotSame( 'hybrid-failed', $q->get( 'nfields_mode' ) );
		$this->assertNotSame( 'hybrid', $q->get( 'nfields_mode' ) );
	}

	/**
	 * Mark a query as expected to be answered by the short-circuit, as apply() does.
	 *
	 * @param WP_Query $q Query.
	 */
	private function hy_pending( WP_Query $q ): void {
		$prop = new ReflectionProperty( Hybrid::class, 'pending' );
		$prop->setAccessible( true );
		$map = new WeakMap();
		$map->offsetSet( $q, true );
		$prop->setValue( $this->hook, $map );
	}

	/**
	 * A query the short-circuit hands back (a sort field without a slot) is answered without it.
	 */
	public function test_hand_back_is_answered(): void {
		$args = array(
			'post_type' => self::TYPE,
			'meta_key'  => 'hyprice',
			'orderby'   => 'meta_value_num',
			'order'     => 'DESC',
			'fields'    => 'ids',
		);
		$q    = new WP_Query();
		$q->parse_query( $args );
		$this->hy_pending( $q );
		$this->assertSame( array_reverse( $this->ids ), array_map( 'intval', $this->hook->guardHandBack( null, $q ) ) );
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( 7, $q->found_posts );
	}

	/**
	 * An answered query, or one not marked, is left alone.
	 */
	public function test_hand_back_guard_leaves_answered_queries(): void {
		$q = new WP_Query();
		$this->hy_pending( $q );
		$this->assertSame( array( 1 ), $this->hook->guardHandBack( array( 1 ), $q ) );
		$this->assertNull( $this->hook->guardHandBack( null, $q ) );
		$this->assertNull( $this->hook->guardHandBack( null, new WP_Query() ) );
	}

	/**
	 * With wp_postmeta empty for the key, single-type queries still answer from NF only.
	 */
	public function test_empty_postmeta_queries_answer_from_nf(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test empties core's table for the key.
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = 'hyprice'" );
		$q = $this->hy_run(
			array(
				'meta_query' => array(
					array(
						'key'     => 'hyprice',
						'value'   => 50,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		$this->assertSame( 3, $q->found_posts );
		$this->assertSame( 3, count( $q->posts ) );
	}

	/**
	 * Both sides above the per-side ceiling fail closed.
	 */
	public function test_over_cap_fails_closed(): void {
		$this->setExpectedIncorrectUsage( Hybrid::class );
		$cap = static fn() => 2;
		add_filter( 'nfields/hybrid/in_core_query', '__return_false' );
		add_filter( 'nfields/hybrid/id_cap', $cap );
		add_filter( 'nfields/hybrid/set_max', $cap );
		$q = $this->hy_run( array( 'meta_key' => 'hyprice' ) );
		remove_filter( 'nfields/hybrid/id_cap', $cap );
		$this->assertSame( array(), $q->posts );
		$this->assertSame( 'hybrid-failed', $q->get( 'nfields_mode' ) );
	}

	/**
	 * OR between an NF clause and a core clause.
	 */
	public function test_or_with_core_clause(): void {
		$q = $this->hy_run(
			array(
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'     => 'hyprice',
						'value'   => 10,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
					array(
						'key'   => 'color',
						'value' => 'red',
					),
				),
			)
		);
		$this->assertSame( array_reverse( $this->ids ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 'exact', $q->get( 'nfields_mode' ) );
	}

	/**
	 * OR across NF clauses only is not read as AND.
	 */
	public function test_or_across_nfields_clauses(): void {
		$q = $this->hy_run(
			array(
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'     => 'hyprice',
						'value'   => 10,
						'compare' => '=',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => 'hyprice',
						'value'   => 20,
						'compare' => '=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		$this->assertSame( array( $this->ids[1], $this->ids[0] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
	}

	/**
	 * The nfields argument's orderby works without a core orderby.
	 */
	public function test_nfields_orderby(): void {
		$q = new WP_Query(
			array(
				'post_type'  => self::TYPE,
				'menu_order' => 0, // Core-only filter, so the hybrid path takes the query.
				'nfields'    => array( 'orderby' => array( 'hyprice' => 'DESC' ) ),
			)
		);
		$this->assertSame( array_reverse( $this->ids ), wp_list_pluck( $q->posts, 'ID' ) );
	}

	/**
	 * A meta_value_num argument filters on the key's existence, as in core.
	 */
	public function test_meta_value_num(): void {
		$q = $this->hy_run(
			array(
				'meta_key'       => 'hyprice',
				'meta_value_num' => 30,
			)
		);
		$this->assertSame( array_reverse( $this->ids ), wp_list_pluck( $q->posts, 'ID' ) ); // Core filters on the key only.
		$this->assertSame( 'exact', $q->get( 'nfields_mode' ) );
	}

	/**
	 * Queries without an NF field are untouched.
	 */
	public function test_without_nfields_field_is_untouched(): void {
		$q = $this->hy_run( array( 'meta_key' => 'color' ) );
		$this->assertSame( '', (string) $q->get( 'nfields_mode' ) );
		$this->assertSame( 'color', $q->get( 'meta_key' ) );
	}

	/**
	 * Attach an SQL filter, as another plugin would: core runs NF's conditions in its own SQL.
	 */
	private function hy_other_plugin(): void {
		add_filter( 'posts_where', array( $this, 'hy_where' ) );
	}

	/**
	 * Its filter, which changes nothing.
	 *
	 * @param string $where SQL.
	 * @return string
	 */
	public function hy_where( $where ) {
		return $where;
	}

	/**
	 * Name IDs rather than let core run NF's conditions, with a cap that makes seven posts a large list.
	 *
	 * @param int $cap Cap.
	 */
	private function hy_cap( int $cap ): void {
		add_filter( 'nfields/hybrid/in_core_query', '__return_false' );
		add_filter(
			'nfields/hybrid/id_cap',
			static function () use ( $cap ) {
				return $cap;
			}
		);
	}

	/**
	 * Over the cap with a small core side: the core IDs are filtered on the NF side.
	 */
	public function test_large_list_starts_from_the_smaller_core_side(): void {
		$this->hy_cap( 3 );
		$others = get_posts(
			array(
				'post_type'   => self::TYPE,
				'post_status' => 'any',
				'fields'      => 'ids',
				'nopaging'    => true,
			)
		);
		$why    = '';
		add_action(
			'nfields/hybrid/failed',
			static function ( $reason ) use ( &$why ) {
				$why = $reason;
			}
		);
		$q = $this->hy_run(
			array(
				'post__not_in' => array_values( array_diff( $others, array_slice( $this->ids, 4 ) ) ),
				'meta_query'   => array(
					array(
						'key'     => 'hyprice',
						'value'   => 20,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ), $why );
		$this->assertEqualsCanonicalizing( array_slice( $this->ids, 4 ), wp_list_pluck( $q->posts, 'ID' ) );
	}

	/**
	 * Over the cap, nothing else in the query: NF pages its own sorted list and supplies the total.
	 */
	public function test_large_list_pages_in_nfields_order_with_total(): void {
		$this->hy_cap( 3 );
		$where = static fn( $w ) => $w;
		add_filter( 'posts_where', $where ); // Keeps the full short-circuit out; the hybrid path takes the query.
		$q     = new WP_Query(
			array(
				'post_type'      => self::TYPE,
				'meta_key'       => 'hyprice',
				'orderby'        => 'meta_value_num',
				'order'          => 'DESC',
				'posts_per_page' => 2,
				'paged'          => 2,
				'meta_query'     => array(
					array(
						'key'     => 'hyprice',
						'value'   => 20,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		remove_filter( 'posts_where', $where );
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( array( $this->ids[4], $this->ids[3] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 2, (int) $q->get( 'paged' ) );
		$this->assertSame( 6, $q->found_posts );
		$this->assertSame( 3, $q->max_num_pages );
	}

	/**
	 * Both sides over the cap with NF ordering: the intersection keeps NF's order, with an exact total for a visitor.
	 */
	public function test_both_sides_large_intersect_in_nfields_order_with_total(): void {
		$this->hy_cap( 3 );
		wp_set_current_user( 0 );
		$q = $this->hy_run(
			array(
				'meta_key'       => 'hyprice',
				'orderby'        => 'meta_value_num',
				'order'          => 'DESC',
				'posts_per_page' => 2,
				'paged'          => 2,
			)
		);
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( array( $this->ids[4], $this->ids[3] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 7, $q->found_posts );
		$this->assertSame( 4, $q->max_num_pages );
		$this->assertSame( 2, (int) $q->get( 'paged' ) );
	}

	/**
	 * Both sides over the cap without NF ordering: core's order, exact total, and a second run answers from the cache.
	 */
	public function test_both_sides_large_unordered_keeps_core_order(): void {
		$this->hy_cap( 3 );
		$args = array(
			'meta_query'     => array(
				array(
					'key'     => 'hyprice',
					'value'   => 10,
					'compare' => '>=',
					'type'    => 'NUMERIC',
				),
			),
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'posts_per_page' => 3,
		);
		$q    = $this->hy_run( $args );
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( array_slice( $this->ids, 0, 3 ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 7, $q->found_posts );
		$again = $this->hy_run( $args );
		$this->assertSame( wp_list_pluck( $q->posts, 'ID' ), wp_list_pluck( $again->posts, 'ID' ) );
	}

	/**
	 * Both sides read in chunks of two without NF ordering: core's order and the exact total are unchanged.
	 */
	public function test_unordered_intersection_reads_both_sides_in_chunks(): void {
		$this->hy_cap( 3 );
		$why = array();
		add_action(
			'nfields/hybrid/failed',
			static function ( $reason ) use ( &$why ) {
				$why[] = $reason;
			}
		);
		add_filter( 'nfields/hybrid/chunk', static fn () => 2 );
		$q = $this->hy_run(
			array(
				'meta_query'     => array(
					array(
						'key'     => 'hyprice',
						'value'   => 10,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'posts_per_page' => 3,
				'paged'          => 2,
			)
		);
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ), implode( '; ', $why ) );
		$this->assertSame( array_slice( $this->ids, 3, 3 ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 7, $q->found_posts );
	}

	/**
	 * Core orders by its own column, over several chunks: every page as core gives it, with the exact total. Ties go by ID.
	 */
	public function test_core_order_over_several_chunks(): void {
		$this->hy_cap( 3 );
		foreach ( array( 'd', 'b', 'a', 'b', 'c', 'a', 'b' ) as $i => $title ) {
			wp_update_post(
				array(
					'ID'         => $this->ids[ $i ],
					'post_title' => $title,
				)
			);
		}
		$args = array(
			'meta_query'     => array(
				array(
					'key'     => 'hyprice',
					'value'   => 20,
					'compare' => '>=',
					'type'    => 'NUMERIC',
				),
			),
			'orderby'        => 'title',
			'order'          => 'ASC',
			'posts_per_page' => 2,
		);
		$want = array_map( fn( int $i ): int => $this->ids[ $i ], array( 2, 5, 1, 3, 6, 4 ) );
		foreach ( array( 1, 2, 4, 100 ) as $n ) {
			$chunk = static fn () => $n;
			add_filter( 'nfields/hybrid/chunk', $chunk );
			foreach ( array( 1, 2, 3 ) as $page ) {
				wp_cache_flush();
				$q = $this->hy_run( $args + array( 'paged' => $page ) );
				$this->assertSame( array_slice( $want, 2 * $page - 2, 2 ), wp_list_pluck( $q->posts, 'ID' ), "Chunk $n, page $page." );
				$this->assertSame( array( 6, 3 ), array( $q->found_posts, $q->max_num_pages ) );
			}
			wp_cache_flush();
			$q = $this->hy_run(
				array_merge(
					$args,
					array(
						'orderby'        => 'rand',
						'posts_per_page' => 4,
						'paged'          => 2,
					)
				)
			);
			$this->assertCount( 2, $q->posts );
			$this->assertSame( 6, $q->found_posts );
			$this->assertSame( array(), array_diff( wp_list_pluck( $q->posts, 'ID' ), $want ) );
			remove_filter( 'nfields/hybrid/chunk', $chunk );
		}
	}

	/**
	 * A visitor's WP_Query list runs without the statement timeout, which would empty it; nfields_query() keeps the timeout.
	 */
	public function test_visitor_list_is_not_cut_short(): void {
		$lists = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$lists ) {
				if ( str_contains( (string) $sql, 'nfields_pivot' ) && ! str_contains( (string) $sql, 'COUNT(*)' ) && 1 === preg_match( '/^(SET STATEMENT|SELECT)/', (string) $sql ) ) {
					$lists[] = 1 === preg_match( '/MAX_EXECUTION_TIME|max_statement_time/', (string) $sql );
				}
				return $sql;
			}
		);
		$args = array(
			'meta_key' => 'hyprice',
			'orderby'  => 'meta_value_num',
		);
		NFields\Query\ColdWork::forceAnonymous( true );
		try {
			$this->hy_run( $args );
			$this->assertNotContains( true, $lists );
			new WP_Query( array( 'post_type' => self::TYPE ) + $args );
			$this->assertNotContains( true, $lists );
			nfields_query( self::TYPE )->ids();
			$this->assertContains( true, $lists );
		} finally {
			NFields\Query\ColdWork::forceAnonymous( null );
		}
	}

	/**
	 * NF's side is read in chunks of two: same page, same total as one read.
	 */
	public function test_intersection_reads_nfields_ids_in_chunks(): void {
		$this->hy_cap( 3 );
		wp_set_current_user( 0 );
		add_filter( 'nfields/hybrid/chunk', static fn () => 2 );
		$q = $this->hy_run(
			array(
				'meta_key'       => 'hyprice',
				'orderby'        => 'meta_value_num',
				'order'          => 'DESC',
				'posts_per_page' => 2,
				'paged'          => 2,
			)
		);
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( array( $this->ids[4], $this->ids[3] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 7, $q->found_posts );
	}

	/**
	 * With every cold slot held by another connection, a visitor's cold intersection waits and then runs all the same;
	 * a logged-in user does not wait. GET_LOCK is re-entrant inside one session, so the lock is held on a second connection.
	 */
	public function test_busy_cold_slot_only_delays_visitors(): void {
		global $wpdb;
		$this->hy_cap( 3 );
		add_filter( 'nfields/hybrid/cold_slots', static fn () => 1 );
		add_filter( 'nfields/hybrid/cold_wait', static fn () => 0.2 );
		$host = $wpdb->parse_db_host( DB_HOST ); // Handles host:port and LocalWP-style host:/path/to/socket values.
		$this->assertIsArray( $host, 'DB_HOST could not be parsed.' );
		list( $hostname, $port, $socket, $is_ipv6 ) = $host;
		if ( $is_ipv6 && extension_loaded( 'mysqlnd' ) ) {
			$hostname = '[' . $hostname . ']';
		}
		$other = new \mysqli( (string) $hostname, DB_USER, DB_PASSWORD, DB_NAME, $port ? (int) $port : null, $socket ? (string) $socket : null ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli
		$name  = $other->real_escape_string( 'nfields_' . md5( $wpdb->prefix . 'hybrid_cold_0' ) );
		$other->query( "SELECT GET_LOCK('" . $name . "', 0)" );
		$args = array(
			'meta_key'       => 'hyprice',
			'orderby'        => 'meta_value_num',
			'order'          => 'DESC',
			'posts_per_page' => 2,
		);
		try {
			wp_set_current_user( 0 );
			$busy = 0;
			add_action(
				'nfields/hybrid/busy',
				static function () use ( &$busy ): void {
					++$busy;
				}
			);
			$from = microtime( true );
			$q    = $this->hy_run( $args );
			$this->assertGreaterThan( 0.19, microtime( true ) - $from );
			$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
			$this->assertCount( 2, $q->posts );
			$this->assertSame( 7, $q->found_posts );
			$this->assertSame( 1, $busy );
			wp_cache_flush();
			$from = microtime( true );
			$this->assertCount( 2, $this->hy_run( $args + array( 'paged' => 2 ) )->posts );
			$this->assertLessThan( 0.15, microtime( true ) - $from, 'A request only waits once.' );
			$this->assertSame( 2, $busy );
			wp_set_current_user( self::factory()->user->create() );
			$q = $this->hy_run( $args );
			$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
			$this->assertCount( 2, $q->posts );
			$this->assertSame( 2, $busy, 'A logged-in query needs no slot.' );
		} finally {
			$other->query( "SELECT RELEASE_LOCK('" . $name . "')" );
			$other->close();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Tied sort values with a one-row chunk: every post once, in price then ID order, across pages.
	 */
	public function test_tied_order_values_page_stably_with_small_chunk(): void {
		$this->hy_cap( 3 );
		wp_set_current_user( 0 );
		$this->store->set( ObjectType::Post, $this->ids[1], 'field_t33c2a_price', 10 );
		$this->store->set( ObjectType::Post, $this->ids[3], 'field_t33c2a_price', 30 );
		add_filter( 'nfields/hybrid/chunk', static fn () => 1 );
		$seen = array();
		foreach ( array( 1, 2, 3, 4 ) as $page ) {
			$q = $this->hy_run(
				array(
					'meta_key'       => 'hyprice',
					'orderby'        => 'meta_value_num',
					'order'          => 'ASC',
					'posts_per_page' => 2,
					'paged'          => $page,
				)
			);
			if ( $page < 4 ) {
				$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
			}
			$seen = array_merge( $seen, wp_list_pluck( $q->posts, 'ID' ) );
		}
		$this->assertSame( $this->ids, $seen );
	}

	/**
	 * A side over the per-side ceiling fails closed.
	 */
	public function test_both_sides_over_set_max_fails_closed(): void {
		$this->hy_cap( 3 );
		$this->setExpectedIncorrectUsage( Hybrid::class );
		add_filter( 'nfields/hybrid/set_max', static fn () => 4 );
		$q = $this->hy_run(
			array(
				'meta_key'       => 'hyprice',
				'orderby'        => 'meta_value_num',
				'posts_per_page' => 2,
			)
		);
		$this->assertSame( 'hybrid-failed', $q->get( 'nfields_mode' ) );
		$this->assertSame( array(), $q->posts );
	}

	/**
	 * The NF-paged large query of test_large_list_pages_in_nfields_order_with_total, as the given user.
	 *
	 * @param int $paged Page.
	 * @return WP_Query
	 */
	private function hy_large_page( int $paged = 1 ): WP_Query {
		$this->hy_cap( 3 );
		$where = static fn( $w ) => $w;
		add_filter( 'posts_where', $where );
		$q     = new WP_Query(
			array(
				'post_type'      => self::TYPE,
				'meta_key'       => 'hyprice',
				'orderby'        => 'meta_value_num',
				'order'          => 'DESC',
				'posts_per_page' => 2,
				'paged'          => $paged,
				'meta_query'     => array(
					array(
						'key'     => 'hyprice',
						'value'   => 20,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		remove_filter( 'posts_where', $where );
		return $q;
	}

	/**
	 * Make a post private in WordPress and in the pivot.
	 *
	 * @param int $id     Post ID.
	 * @param int $author Author.
	 */
	private function hy_private( int $id, int $author ): void {
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'private',
				'post_author' => $author,
			)
		);
		$this->pivot->sync( $this->pid, $id, array( 'status' => NFields\Storage\Status::Private->value ) );
	}

	/**
	 * Core adds sticky posts on page 1 only; NF paging the list itself must not add them to later pages.
	 */
	public function test_large_list_page_two_has_no_sticky_posts(): void {
		stick_post( $this->ids[0] );
		$q = $this->hy_large_page( 2 );
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( array( $this->ids[4], $this->ids[3] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertFalse( (bool) $q->get( 'ignore_sticky_posts' ) );
	}

	/**
	 * A user who can read private posts sees them in an NF-paged list, as core shows them; totals count them.
	 */
	public function test_large_list_includes_private_posts_the_user_can_read(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->hy_private( $this->ids[6], $admin );
		wp_set_current_user( $admin );
		$q = $this->hy_large_page();
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( array( $this->ids[6], $this->ids[5] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 6, $q->found_posts );
	}

	/**
	 * Logged out, private posts stay out of an NF-paged list.
	 */
	public function test_large_list_hides_private_posts_from_visitors(): void {
		$this->hy_private( $this->ids[6], 1 );
		wp_set_current_user( 0 );
		$q = $this->hy_large_page();
		$this->assertSame( array( $this->ids[5], $this->ids[4] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 5, $q->found_posts );
	}

	/**
	 * A user without read_private_posts who owns a private post: NF can't page it (no "own" status), so core's ID set
	 * is intersected and includes the user's own private post.
	 */
	public function test_large_list_with_own_private_post_is_intersected(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->hy_private( $this->ids[6], $author );
		wp_set_current_user( $author );
		$q = $this->hy_large_page();
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( array( $this->ids[6], $this->ids[5] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 6, $q->found_posts );
	}

	/**
	 * The fail-closed reason never carries the ID list it refused.
	 */
	public function test_fail_closed_reason_lists_no_ids(): void {
		$this->hy_cap( 3 );
		add_filter( 'nfields/hybrid/set_max', static fn () => 3 );
		$this->setExpectedIncorrectUsage( Hybrid::class );
		$why = '';
		add_action(
			'nfields/hybrid/failed',
			static function ( $reason ) use ( &$why ) {
				$why = $reason;
			}
		);
		$this->hy_run(
			array(
				'meta_query' => array(
					array(
						'key'     => 'hyprice',
						'value'   => 10,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		remove_all_actions( 'nfields/hybrid/failed' );
		$this->assertSame( 'backend: NF side over 3 ids', $why );
	}

	/**
	 * Another plugin's SQL filters apply to a query on NF fields, and core pages and counts what is left.
	 */
	public function test_other_sql_filters_apply_before_paging_and_counting(): void {
		$skip  = $this->ids[4];
		$where = static function ( $w ) use ( $skip ) {
			global $wpdb;
			return $w . " AND {$wpdb->posts}.ID <> {$skip}";
		};
		add_filter( 'posts_where', $where );
		$args = array(
			'post_type'      => self::TYPE,
			'meta_key'       => 'hyprice',
			'orderby'        => 'meta_value_num',
			'order'          => 'DESC',
			'posts_per_page' => 2,
			'paged'          => 2,
		);
		$q    = new WP_Query( $args );
		$core = new WP_Query( array_merge( $args, array( 'fields' => 'ids' ) ) );
		remove_filter( 'posts_where', $where );
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( array( $this->ids[3], $this->ids[2] ), wp_list_pluck( $q->posts, 'ID' ), 'A full page: the post they hide is not on page 1.' );
		$this->assertSame( array( $this->ids[3], $this->ids[2] ), $core->posts );
		$this->assertSame( 6, $q->found_posts );
		$this->assertSame( 3, $q->max_num_pages );
		$this->assertStringNotContainsString( 'postmeta', $q->request );
		$this->assertFalse( has_filter( 'posts_clauses' ), 'NF filters the SQL of its own queries alone.' );
	}

	/**
	 * NF joins core's query only where another plugin filters its SQL; every other mixed query names IDs.
	 */
	public function test_only_a_filtered_query_is_joined(): void {
		$this->assertStringNotContainsString( 'nfields_pivot', $this->hy_run( array( 'meta_key' => 'hyprice' ) )->request );
		$this->hy_other_plugin();
		$this->assertStringContainsString( 'nfields_pivot', $this->hy_run( array( 'meta_key' => 'hyprice' ) )->request );
		add_filter( 'nfields/hybrid/in_core_query', '__return_false' );
		$q = $this->hy_run( array( 'meta_key' => 'hyprice' ) );
		$this->assertStringNotContainsString( 'nfields_pivot', $q->request );
		$this->assertSame( 7, $q->found_posts );
	}

	/**
	 * Naming IDs of a large list, rows another plugin's SQL filter hides are in neither the pages nor the total.
	 */
	public function test_large_list_leaves_out_what_another_plugin_hides(): void {
		$this->hy_cap( 3 );
		$skip  = $this->ids[4];
		$where = static function ( $w ) use ( &$skip ) {
			global $wpdb;
			return $w . " AND {$wpdb->posts}.ID <> {$skip}";
		};
		add_filter( 'posts_where', $where );
		$args = array(
			'post_type'      => self::TYPE,
			'meta_key'       => 'hyprice',
			'orderby'        => 'meta_value_num',
			'order'          => 'DESC',
			'posts_per_page' => 2,
			'paged'          => 2,
		);
		$q    = new WP_Query( $args );
		$skip = $this->ids[0]; // As a language filter does, the same query now hides another post.
		$next = new WP_Query( $args );
		remove_filter( 'posts_where', $where );
		$this->assertSame( array( $this->ids[3], $this->ids[2] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 6, $q->found_posts );
		$this->assertSame( array( $this->ids[4], $this->ids[3] ), wp_list_pluck( $next->posts, 'ID' ) );
		$this->assertSame( 6, $next->found_posts );
	}

	/**
	 * Core caches results by their SQL: a changed value shows in the next query.
	 */
	public function test_a_changed_value_is_not_answered_from_cores_query_cache(): void {
		$this->hy_other_plugin();
		$args = array(
			'meta_query' => array(
				array(
					'key'     => 'hyprice',
					'value'   => 60,
					'compare' => '>=',
					'type'    => 'NUMERIC',
				),
			),
		);
		$this->assertCount( 2, $this->hy_run( $args )->posts );
		$this->store->set( ObjectType::Post, $this->ids[0], 'field_t33c2a_price', 90 );
		$this->pivot->sync( $this->pid, $this->ids[0], array( 'status' => 1 ) );
		$this->assertCount( 3, $this->hy_run( $args )->posts );
	}

	/**
	 * With suppress_filters set after NF saw the query, its SQL has no NF conditions: the query runs again.
	 */
	public function test_suppress_filters_set_late(): void {
		$this->hy_other_plugin();
		$late = static function ( WP_Query $q ): void {
			$q->set( 'suppress_filters', true );
		};
		add_action( 'pre_get_posts', $late, 10000 );
		$q = $this->hy_run(
			array(
				'meta_query' => array(
					array(
						'key'     => 'hyprice',
						'value'   => 60,
						'compare' => '>=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		remove_action( 'pre_get_posts', $late, 10000 );
		$this->assertSame( array( $this->ids[6], $this->ids[5] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 2, $q->found_posts );
	}

	/**
	 * A large list under suppress_filters is read in one go: reading it in chunks needs an SQL filter.
	 */
	public function test_large_list_under_suppress_filters(): void {
		$this->hy_cap( 3 );
		add_filter( 'nfields/hybrid/chunk', static fn () => 2 );
		$q = $this->hy_run(
			array(
				'suppress_filters' => true,
				'meta_key'         => 'hyprice',
				'orderby'          => 'meta_value_num',
				'order'            => 'DESC',
				'posts_per_page'   => 2,
				'paged'            => 2,
			)
		);
		$this->assertSame( array( $this->ids[4], $this->ids[3] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 7, $q->found_posts );
	}

	/**
	 * `post__not_in` still leaves posts out, and `post__in` still orders, on the short and the long path.
	 *
	 * @testWith [5000]
	 *           [3]
	 *
	 * @param int $cap ID cap.
	 */
	public function test_the_querys_own_id_lists_are_kept( int $cap ): void {
		$this->hy_cap( $cap );
		$args = array(
			'meta_query'     => array( array( 'key' => 'hyprice', 'value' => 10, 'compare' => '>', 'type' => 'NUMERIC' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			'posts_per_page' => 4,
		);
		$q    = $this->hy_run( $args + array( 'post__not_in' => array( $this->ids[6], $this->ids[2] ) ) );
		$this->assertSame( 'hybrid', $q->get( 'nfields_mode' ) );
		$this->assertSame( array( $this->ids[5], $this->ids[4], $this->ids[3], $this->ids[1] ), wp_list_pluck( $q->posts, 'ID' ) );
		$this->assertSame( 4, $q->found_posts );
		$list = array( $this->ids[2], $this->ids[0], $this->ids[5], $this->ids[3] );
		$q    = $this->hy_run(
			$args + array(
				'post__in' => $list,
				'orderby'  => 'post__in',
			)
		);
		$this->assertSame( array( $this->ids[2], $this->ids[5], $this->ids[3] ), wp_list_pluck( $q->posts, 'ID' ) );
	}
}

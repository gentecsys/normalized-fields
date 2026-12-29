<?php
/**
 * Query Loop `nfields` attribute (WP 4.11c).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Generic.Formatting.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Rest\Exposure;
use NFields\Rest\Headers;
use NFields\Rest\QueryController;
use NFields\Rest\QueryLoop;

/**
 * The front-end mapping gives the same IDs as the editor preview's `nfields` parameter.
 */
class QueryLoopTest extends WP_UnitTestCase {

	/**
	 * IDs the stubbed query returns.
	 *
	 * @var int[]
	 */
	private array $matches = array();

	/**
	 * Total the stubbed count returns.
	 *
	 * @var int
	 */
	private int $total = 0;

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		delete_option( 'nfields_rest_anonymous_mode' );
		parent::tear_down();
	}

	/**
	 * Mapper with a private registry and a stubbed ID query.
	 *
	 * @param string                         $mode Anonymous REST mode.
	 * @param \NFields\Rest\LoadControl|null $load Load control (rate limit and cold slots).
	 */
	private function mapper( string $mode = 'open', ?\NFields\Rest\LoadControl $load = null ): QueryLoop {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_page',
				'title'    => 'Page',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text', 'show_in_rest' => 1, 'nfields' => array( 'rest_filterable' => 1 ) ),
				),
			)
		);
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		update_option( 'nfields_rest_anonymous_mode', $mode );
		$ids = fn(): array => $this->matches;
		return new QueryLoop( new QueryController( $r, new Exposure(), new Headers(), $ids, fn(): int => $this->total, null, null, null, $load ) );
	}

	/**
	 * A block object with a query context.
	 *
	 * @param array<string,mixed> $query Query attribute.
	 */
	private function block( array $query ): object {
		return (object) array( 'context' => array( 'query' => $query ) );
	}

	/**
	 * The loop is narrowed to the matched IDs.
	 */
	public function test_narrows_to_matches(): void {
		$map           = $this->mapper();
		$this->matches = array( 7, 9 );
		$spec          = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) );
		$vars          = $map->mapQueryVars( array( 'post_type' => 'page', 'posts_per_page' => 3 ), $this->block( array( 'nfields' => $spec ) ) );
		$this->assertSame( array( 7, 9 ), $vars['post__in'] );
		$this->assertSame( 3, $vars['posts_per_page'] );
	}

	/**
	 * No match, or a refused query, shows no rows; an existing `post__in` is intersected.
	 */
	public function test_empty_refused_and_intersect(): void {
		$map  = $this->mapper();
		$spec = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) );

		$this->matches = array();
		$vars          = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nfields' => $spec ) ) );
		$this->assertSame( array( 0 ), $vars['post__in'] );

		$bad  = array( 'where' => array( 'nope' => array( 'eq' => 'x' ) ) );
		$fire = 0;
		add_action(
			'nfields/query_loop/refused',
			function () use ( &$fire ) {
				++$fire;
			}
		);
		$vars = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nfields' => $bad ) ) );
		$this->assertSame( array( 0 ), $vars['post__in'] );
		$this->assertSame( 1, $fire );

		QueryLoop::flush();
		$this->matches = array( 3, 4, 5 );
		$vars          = $map->mapQueryVars( array( 'post_type' => 'page', 'post__in' => array( 4, 5, 6 ) ), $this->block( array( 'nfields' => $spec ) ) );
		$this->assertSame( array( 4, 5 ), $vars['post__in'] );
	}

	/**
	 * A sorted `nfields` attribute keeps the matched order, and the sort is passed to the ID query.
	 */
	public function test_sorted_attribute_keeps_matched_order(): void {
		$map           = $this->mapper();
		$this->matches = array( 9, 7, 8 );
		$spec          = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ), 'orderby' => 'a', 'order' => 'desc' );
		$vars          = $map->mapQueryVars( array( 'post_type' => 'page', 'orderby' => 'date', 'order' => 'DESC' ), $this->block( array( 'nfields' => $spec ) ) );
		$this->assertSame( array( 9, 7, 8 ), $vars['post__in'] );
		$this->assertSame( 'post__in', $vars['orderby'] );
		$this->assertArrayNotHasKey( 'order', $vars );

		$vars = $map->mapQueryVars( array( 'post_type' => 'page', 'orderby' => 'date' ), $this->block( array( 'nfields' => array( 'where' => $spec['where'] ) ) ) );
		$this->assertSame( 'date', $vars['orderby'] );
	}

	/**
	 * A core-only sort needs no ID list, so a large post type never hits the match cap.
	 */
	public function test_core_sort_without_filter_skips_the_id_query(): void {
		$map           = $this->mapper();
		$this->matches = range( 1, 5 );
		$vars          = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nfields' => array( 'orderby' => 'title', 'order' => 'desc' ) ) ) );
		$this->assertArrayNotHasKey( 'post__in', $vars );
		$this->assertSame( 'title', $vars['orderby'] );
		$this->assertSame( 'DESC', $vars['order'] );
	}

	/**
	 * The editor is offered only exposed, filterable fields of the post type.
	 */
	public function test_filterable_fields_for_the_editor(): void {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_page',
				'title'    => 'Page',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_a', 'name' => 'a', 'label' => 'A', 'type' => 'select', 'choices' => array( 'x' => 'X' ), 'show_in_rest' => 1, 'nfields' => array( 'rest_filterable' => 1 ) ),
					array( 'key' => 'field_b', 'name' => 'b', 'type' => 'text', 'show_in_rest' => 1 ),
					array( 'key' => 'field_c', 'name' => 'c', 'type' => 'text', 'nfields' => array( 'rest_filterable' => 1 ) ),
				),
			)
		);
		$query  = new QueryController( $r, new Exposure(), new Headers(), fn(): array => array(), null, null, null, null, null );
		$fields = $query->filterableFields( 'page' );
		$this->assertCount( 1, $fields );
		$this->assertSame( 'a', $fields[0]['name'] );
		$this->assertSame( array( 'x' => 'X' ), $fields[0]['choices'] );
		$this->assertSame( array(), $query->filterableFields( 'post' ) );
	}

	/**
	 * Blocks without the attribute are untouched.
	 */
	public function test_no_attribute_no_change(): void {
		$map  = $this->mapper();
		$vars = array( 'post_type' => 'page', 'posts_per_page' => 5 );
		$this->assertSame( $vars, $map->mapQueryVars( $vars, $this->block( array( 'perPage' => 5 ) ) ) );
		$this->assertSame( $vars, $map->mapQueryVars( $vars, $this->block( array( 'nfields' => 'junk' ) ) ) );
		$this->assertSame( $vars, $map->mapQueryVars( $vars, null ) );
	}

	/**
	 * Front-end IDs equal the same IDs as the REST preview path (`CoreExtension::narrow()`).
	 */
	public function test_matches_preview_ids(): void {
		$map           = $this->mapper();
		$this->matches = array( 11, 12 );
		$spec          = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) );
		$front         = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nfields' => $spec ) ) );
		$this->assertSame( array( 11, 12 ), $front['post__in'] );
	}

	/**
	 * Visitors see the rows the editor's preview shows, whatever the anonymous REST mode: the attribute is saved
	 * content, not visitor input.
	 */
	public function test_visitors_get_the_editors_rows(): void {
		$spec = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) );
		foreach ( array( 'profiles', 'off' ) as $mode ) {
			$map           = $this->mapper( $mode );
			$this->matches = array( 21, 22 );
			wp_set_current_user( 0 );
			$visitor = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nfields' => $spec ) ) );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			$editor = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nfields' => $spec ) ) );
			$this->assertSame( array( 21, 22 ), $visitor['post__in'], $mode );
			$this->assertSame( $editor['post__in'], $visitor['post__in'], $mode );
		}
	}

	/**
	 * A visitor's page views are not charged against the REST rate limit.
	 */
	public function test_page_views_are_not_rate_limited(): void {
		$budget = static fn(): array => array(
			'tight'  => 1,
			'loose'  => 1,
			'window' => 60,
		);
		add_filter( 'nfields/rest/cost_budget', $budget );
		$totals  = array();
		$counter = static function ( string $key, int $cost ) use ( &$totals ): int {
			$totals[ $key ] = ( $totals[ $key ] ?? 0 ) + $cost;
			return $totals[ $key ];
		};
		$load          = new \NFields\Rest\LoadControl( new \NFields\Rest\ColdSlots(), new \NFields\Rest\RateLimiter( $counter ), static fn(): string => '203.0.113.9' );
		$map           = $this->mapper( 'profiles', $load );
		$this->matches = array( 5 );
		wp_set_current_user( 0 );
		$this->assertNotNull( $load->admit( 5 ), 'the budget is spent' );
		for ( $i = 0; $i < 5; $i++ ) {
			$vars = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nfields' => array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) ) ) ) );
			$this->assertSame( array( 5 ), $vars['post__in'] );
		}
		remove_filter( 'nfields/rest/cost_budget', $budget );
	}

	/**
	 * More matches than the cap: the loop gets its page and the total, not an empty list.
	 */
	public function test_over_cap_shows_a_page_and_the_total(): void {
		add_filter( 'nfields/rest/core_nfields_max_ids', static fn() => 2 );
		$map           = $this->mapper();
		$this->matches = array( 7, 9, 11 );
		$this->total   = 5;
		$spec          = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) );
		$vars          = $map->mapQueryVars( array( 'post_type' => 'page', 'posts_per_page' => 3, 'offset' => 3 ), $this->block( array( 'nfields' => $spec ) ) );
		remove_all_filters( 'nfields/rest/core_nfields_max_ids' );
		$this->assertSame( array( 7, 9, 11 ), $vars['post__in'] );
		$this->assertSame( 5, $vars['nfields_found_total'] );
		$this->assertArrayNotHasKey( 'offset', $vars );
		$q = new WP_Query( array( 'post_type' => 'page', 'post__in' => array( 0 ), 'nfields_found_total' => 5, 'posts_per_page' => 3 ) );
		$this->assertSame( 5, $map->foundPosts( 0, $q ) );
		$this->assertSame( 0, $map->foundPosts( 0, new WP_Query() ) );
	}

	/**
	 * The matched IDs are kept per spec and dropped when NF data changes.
	 */
	public function test_matches_are_cached_until_a_write(): void {
		$map           = $this->mapper();
		$spec          = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) );
		$this->matches = array( 7 );
		$args          = array( 'post_type' => 'page' );
		$block         = $this->block( array( 'nfields' => $spec ) );
		$this->assertSame( array( 7 ), $map->mapQueryVars( $args, $block )['post__in'] );
		$this->matches = array( 8 );
		$this->assertSame( array( 7 ), $map->mapQueryVars( $args, $block )['post__in'] );
		QueryLoop::flush();
		$this->assertSame( array( 8 ), $map->mapQueryVars( $args, $block )['post__in'] );
	}

	/**
	 * An over-cap spec runs the capped ID query once across views.
	 */
	public function test_over_cap_is_remembered(): void {
		add_filter( 'nfields/rest/core_nfields_max_ids', static fn() => 2 );
		$runs          = 0;
		$map           = $this->mapper();
		$this->matches = array( 7, 9, 11 );
		$this->total   = 3;
		add_filter(
			'nfields/rest/core_nfields_max_ids',
			static function ( $cap ) use ( &$runs ) {
				++$runs;
				return $cap;
			},
			20
		);
		$spec  = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) );
		$block = $this->block( array( 'nfields' => $spec ) );
		$map->mapQueryVars( array( 'post_type' => 'page', 'posts_per_page' => 3, 'offset' => 0 ), $block );
		$map->mapQueryVars( array( 'post_type' => 'page', 'posts_per_page' => 3, 'offset' => 3 ), $block );
		remove_all_filters( 'nfields/rest/core_nfields_max_ids' );
		$this->assertSame( 1, $runs );
	}

	/**
	 * A spec without its own sort takes the loop's core sort, so a paged match keeps the block's order.
	 */
	public function test_paged_match_takes_the_loop_sort(): void {
		$spec = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) );
		$this->assertSame( array( 'date', 'asc' ), array_values( array_intersect_key( QueryLoop::withCoreSort( $spec, 'date', 'ASC' ), array_flip( array( 'orderby', 'order' ) ) ) ) );
		$this->assertSame( array( 'title', 'desc' ), array_values( array_intersect_key( QueryLoop::withCoreSort( $spec, 'title', 'DESC' ), array_flip( array( 'orderby', 'order' ) ) ) ) );
		$this->assertSame( $spec, QueryLoop::withCoreSort( $spec, 'rand', 'ASC' ), 'A sort the NF query cannot do is left out.' );
		$own = $spec + array(
			'orderby' => 'a',
			'order'   => 'desc',
		);
		$this->assertSame( $own, QueryLoop::withCoreSort( $own, 'date', 'ASC' ), 'The spec\'s own sort wins.' );
	}
}

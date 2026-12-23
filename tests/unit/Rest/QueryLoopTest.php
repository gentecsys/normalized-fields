<?php
/**
 * Query Loop `nf` attribute (WP 4.11c).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Generic.Formatting.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NF\Acf\LocalRegistry;
use NF\Rest\Exposure;
use NF\Rest\Headers;
use NF\Rest\QueryController;
use NF\Rest\QueryLoop;

/**
 * The front-end mapping gives the same IDs as the editor preview's `nf` parameter.
 */
class QueryLoopTest extends WP_UnitTestCase {

	/**
	 * IDs the stubbed query returns.
	 *
	 * @var int[]
	 */
	private array $matches = array();

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		delete_option( 'nf_rest_anonymous_mode' );
		parent::tear_down();
	}

	/**
	 * Mapper with a private registry and a stubbed ID query.
	 */
	private function mapper(): QueryLoop {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_page',
				'title'    => 'Page',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text', 'show_in_rest' => 1, 'nf' => array( 'rest_filterable' => 1 ) ),
				),
			)
		);
		update_option( \NF\Install\Upgrader::OPTION, \NF\Install\Upgrader::SCHEMA_VERSION );
		update_option( 'nf_rest_anonymous_mode', 'open' );
		$ids = fn(): array => $this->matches;
		return new QueryLoop( new QueryController( $r, new Exposure(), new Headers(), $ids ) );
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
		$vars          = $map->mapQueryVars( array( 'post_type' => 'page', 'posts_per_page' => 3 ), $this->block( array( 'nf' => $spec ) ) );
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
		$vars          = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nf' => $spec ) ) );
		$this->assertSame( array( 0 ), $vars['post__in'] );

		$bad  = array( 'where' => array( 'nope' => array( 'eq' => 'x' ) ) );
		$fire = 0;
		add_action(
			'nf/query_loop/refused',
			function () use ( &$fire ) {
				++$fire;
			}
		);
		$vars = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nf' => $bad ) ) );
		$this->assertSame( array( 0 ), $vars['post__in'] );
		$this->assertSame( 1, $fire );

		$this->matches = array( 3, 4, 5 );
		$vars          = $map->mapQueryVars( array( 'post_type' => 'page', 'post__in' => array( 4, 5, 6 ) ), $this->block( array( 'nf' => $spec ) ) );
		$this->assertSame( array( 4, 5 ), $vars['post__in'] );
	}

	/**
	 * Blocks without the attribute are untouched.
	 */
	public function test_no_attribute_no_change(): void {
		$map  = $this->mapper();
		$vars = array( 'post_type' => 'page', 'posts_per_page' => 5 );
		$this->assertSame( $vars, $map->mapQueryVars( $vars, $this->block( array( 'perPage' => 5 ) ) ) );
		$this->assertSame( $vars, $map->mapQueryVars( $vars, $this->block( array( 'nf' => 'junk' ) ) ) );
		$this->assertSame( $vars, $map->mapQueryVars( $vars, null ) );
	}

	/**
	 * Front-end IDs equal the same IDs as the REST preview path (`CoreExtension::narrow()`).
	 */
	public function test_matches_preview_ids(): void {
		$map           = $this->mapper();
		$this->matches = array( 11, 12 );
		$spec          = array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) );
		$front         = $map->mapQueryVars( array( 'post_type' => 'page' ), $this->block( array( 'nf' => $spec ) ) );
		$this->assertSame( array( 11, 12 ), $front['post__in'] );
	}
}

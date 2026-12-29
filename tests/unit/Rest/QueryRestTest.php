<?php
/**
 * GET /nfields/v1/query/{post_type} (WP 3.9c1).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Query\Builder;
use NFields\Rest\CollectionsController;
use NFields\Rest\Exposure;
use NFields\Rest\Headers;
use NFields\Rest\ObjectFieldsController;
use NFields\Rest\QueryController;

/**
 * Grammar, exposure, limits and error codes; the id and count runners are stubbed and record the builder.
 */
class QueryRestTest extends WP_UnitTestCase {

	/**
	 * Builder seen by the last run.
	 *
	 * @var Builder|null
	 */
	private ?Builder $seen = null;

	/**
	 * Anonymous load control for the controller under test.
	 *
	 * @var \NFields\Rest\LoadControl|null
	 */
	private ?\NFields\Rest\LoadControl $load = null;

	/**
	 * Ids the stub returns.
	 *
	 * @var int[]
	 */
	private array $ids = array();

	/**
	 * Total the stub returns.
	 *
	 * @var int
	 */
	private int $total = 0;

	/**
	 * Raw value the stub returns for the `rel` field.
	 *
	 * @var mixed
	 */
	private mixed $related = array();

	/**
	 * Facet groups the stub returns.
	 *
	 * @var array<string,array<int,array{value:string,count:int}>>
	 */
	private array $groups = array();

	/**
	 * Exception the id runner throws, if any.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $fail_ids = null;

	/**
	 * Exception the count runner throws, if any.
	 *
	 * @var \Throwable|null
	 */
	private ?\Throwable $fail_count = null;

	/**
	 * Raw Series value the reader returns for `ser`.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $series = array();

	/**
	 * Reset state.
	 */
	public function set_up(): void {
		parent::set_up();
		// The controller tests exercise the grammar; the profile layer has its own tests.
		update_option( 'nfields_rest_anonymous_mode', 'open' );
	}

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		delete_option( 'nfields_rest_anonymous_mode' );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Register the routes with a private registry.
	 */
	private function boot(): void {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_page',
				'title'    => 'Page',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_pub', 'name' => 'pub', 'type' => 'text', 'show_in_rest' => 1, 'nfields' => array( 'rest_filterable' => 1 ) ),
					array( 'key' => 'field_vis', 'name' => 'vis', 'type' => 'text', 'show_in_rest' => 1 ),
					array( 'key' => 'field_cat', 'name' => 'cat', 'type' => 'select', 'choices' => array( 'music' => 'Music', 'art' => 'Art' ), 'show_in_rest' => 1, 'nfields' => array( 'rest_filterable' => 1 ) ),
					array( 'key' => 'field_cat2', 'name' => 'cat2', 'type' => 'select', 'show_in_rest' => 1 ),
					array( 'key' => 'field_hid', 'name' => 'hid', 'type' => 'text' ),
					array( 'key' => 'field_rel', 'name' => 'rel', 'type' => 'relationship', 'show_in_rest' => 1 ),
					array(
						'key'          => 'field_ser',
						'name'         => 'ser',
						'type'         => 'repeater',
						'show_in_rest' => 1,
						'sub_fields'   => array(
							array( 'key' => 'field_ser_a', 'name' => 'a', 'type' => 'text', 'show_in_rest' => 1, 'nfields' => array( 'rest_filterable' => 1 ) ),
							array( 'key' => 'field_ser_b', 'name' => 'b', 'type' => 'text', 'show_in_rest' => 1 ),
							array( 'key' => 'field_ser_secret', 'name' => 'secret', 'type' => 'text' ),
						),
					),
				),
			)
		);
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		$exposure = new Exposure();
		$ids      = function ( Builder $b ): array {
			$this->seen = $b;
			if ( null !== $this->fail_ids ) {
				throw $this->fail_ids;
			}
			return $this->ids;
		};
		$count    = function (): int {
			if ( null !== $this->fail_count ) {
				throw $this->fail_count;
			}
			return $this->total;
		};
		$cursor   = fn( Builder $b, int $id ): array => array( 'k', $id );
		$facets   = function ( Builder $b ): array {
			$this->seen = $b;
			return $this->groups;
		};
		$read     = fn( string $name, int $id ): mixed => match ( $name ) {
			'rel'   => $this->related,
			'ser'   => $this->series,
			default => "v-$name-$id",
		};

		global $wp_filter;
		foreach ( $wp_filter['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof \NFields\Rest\Server ) {
					remove_action( 'rest_api_init', $callback['function'], $priority );
				}
			}
		}
		( new \NFields\Rest\Server(
			new CollectionsController( $r, $exposure ),
			new ObjectFieldsController( $r, $exposure, new Headers() ),
			new QueryController( $r, $exposure, new Headers(), $ids, $count, $read, $cursor, $facets, $this->load )
		) )->register();
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/**
	 * Dispatch a GET.
	 *
	 * @param string              $route  Route.
	 * @param array<string,mixed> $params Query parameters.
	 * @return WP_REST_Response
	 */
	private function get( string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Items carry id, title, link and the projection; totals and headers follow the contract.
	 */
	public function test_items_projection_and_headers(): void {
		$this->boot();
		$id          = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Hello' ) );
		$this->ids   = array( $id );
		$this->total = 1;
		$res         = $this->get( '/nfields/v1/query/page', array( 'fields' => 'pub,vis' ) );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( $id, $data['items'][0]['id'] );
		$this->assertSame( 'Hello', $data['items'][0]['title'] );
		$this->assertSame( "v-pub-$id", $data['items'][0]['pub'] );
		$this->assertSame( 1, $data['total'] );
		$this->assertFalse( $data['total_capped'] );
		$this->assertNull( $data['next'] );
		$this->assertSame( '1', $res->get_headers()['X-WP-Total'] );
		$this->assertStringContainsString( 'public', (string) $res->get_headers()['Cache-Control'] );
	}

	/**
	 * A Series in `/query` carries only its exposed sub-fields; hidden ones never leave.
	 */
	public function test_hidden_sub_fields_are_stripped(): void {
		$this->series = array( array( 'a' => 'x', 'b' => 'y', 'secret' => 'z' ) );
		$this->boot();
		$id          = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->ids   = array( $id );
		$this->total = 1;
		$data        = $this->get( '/nfields/v1/query/page', array( 'fields' => 'ser' ) )->get_data();
		$this->assertSame( array( array( 'a' => 'x', 'b' => 'y' ) ), $data['items'][0]['ser'] );
		$this->assertStringNotContainsString( 'secret', wp_json_encode( $data ) );
	}

	/**
	 * Anonymous exact counts are capped; the cap flag and header are set.
	 */
	public function test_anonymous_total_is_capped(): void {
		$this->boot();
		$this->total = 5000;
		$res         = $this->get( '/nfields/v1/query/page', array( 'count' => 'exact' ) );
		$this->assertSame( 1001, $res->get_data()['total'] );
		$this->assertTrue( $res->get_data()['total_capped'] );
		$this->assertSame( '1', $res->get_headers()['X-NFields-Total-Capped'] );
		$res = $this->get( '/nfields/v1/query/page', array( 'count' => 'none' ) );
		$this->assertNull( $res->get_data()['total'] );
		$this->assertArrayNotHasKey( 'X-WP-Total', $res->get_headers() );
	}

	/**
	 * Load control with every slot held (or free) and a budget stub.
	 *
	 * @param string[] $held   Lock names already held.
	 * @param bool     $budget Whether the prefix budget allows the request.
	 */
	private function loadControl( array $held, bool $budget = true ): \NFields\Rest\LoadControl {
		return new \NFields\Rest\LoadControl(
			new \NFields\Rest\ColdSlots( static fn( string $n ): bool => ! in_array( $n, $held, true ), static function (): void {} ),
			new \NFields\Rest\RateLimiter( static fn(): int => $budget ? 1 : 1000000 ),
			static fn(): string => '203.0.113.9'
		);
	}

	/**
	 * No count slot: 200 with a null total and the degraded header; no list slot: 503; over budget: 429.
	 */
	public function test_anonymous_degradation(): void {
		$this->load = $this->loadControl( array( 'rest_count_0', 'rest_count_1' ) );
		$this->boot();
		$this->total = 5;
		$res         = $this->get( '/nfields/v1/query/page', array( 'count' => 'exact' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertNull( $res->get_data()['total'] );
		$this->assertSame( 'count', $res->get_headers()['X-NFields-Degraded'] );
		$this->assertSame( 'public, max-age=15', $res->get_headers()['Cache-Control'] );
		$this->assertArrayNotHasKey( 'X-WP-Total', $res->get_headers() );

		$this->load = $this->loadControl( array( 'rest_list_0', 'rest_list_1', 'rest_list_2', 'rest_list_3' ) );
		$this->boot();
		$res = $this->get( '/nfields/v1/query/page' );
		$this->assertSame( 503, $res->get_status() );
		$this->assertSame( 'nfields_rest_busy', $res->get_data()['code'] );

		$this->load = $this->loadControl( array(), false );
		$this->boot();
		$this->assertSame( 429, $this->get( '/nfields/v1/query/page' )->get_status() );
	}

	/**
	 * A statement timeout degrades the count (200, null total) and turns a timed-out list into 503.
	 */
	public function test_statement_timeout_degrades(): void {
		$this->load = $this->loadControl( array() );
		$this->boot();
		$this->total      = 5;
		$this->fail_count = new \NFields\Query\QueryTimeoutException( 'timeout' );
		$res              = $this->get( '/nfields/v1/query/page', array( 'count' => 'exact' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertNull( $res->get_data()['total'] );
		$this->assertSame( 'count', $res->get_headers()['X-NFields-Degraded'] );

		$this->fail_ids = new \NFields\Query\QueryTimeoutException( 'timeout' );
		$res            = $this->get( '/nfields/v1/query/page' );
		$this->assertSame( 503, $res->get_status() );
		$this->assertSame( 'nfields_rest_busy', $res->get_data()['code'] );
	}

	/**
	 * Logged-in requests are exempt from slots and budgets.
	 */
	public function test_logged_in_requests_skip_load_control(): void {
		$this->load = $this->loadControl( array( 'rest_count_0', 'rest_count_1', 'rest_list_0', 'rest_list_1', 'rest_list_2', 'rest_list_3' ), false );
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->total = 7;
		$res         = $this->get( '/nfields/v1/query/page' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 7, $res->get_data()['total'] );
		$this->assertArrayNotHasKey( 'X-NFields-Degraded', $res->get_headers() );
	}

	/**
	 * A JSON body on a GET cannot change filters, paging, search, id or post type; a visitor's body is a 400.
	 */
	public function test_get_reads_the_url_only(): void {
		$this->boot();
		$this->total = 3;
		foreach ( array( '/nfields/v1/query/page', '/nfields/v1/post/1/fields' ) as $route ) {
			$request = new WP_REST_Request( 'GET', $route );
			$request->add_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'per_page' => 50, 'search' => 'x', 'id' => 2, 'post_type' => 'post' ) ) );
			$res = rest_get_server()->dispatch( $request );
			$this->assertSame( 400, $res->get_status(), $route );
			$this->assertSame( 'nfields_rest_body_not_allowed', $res->get_data()['code'] );
		}

		$core = new WP_REST_Request( 'GET', '/wp/v2/pages' );
		$core->add_header( 'Content-Type', 'application/json' );
		$core->set_body( (string) wp_json_encode( array( 'nfields' => array( 'where' => array( 'pub' => 'x' ) ) ) ) );
		$this->assertSame( 400, rest_get_server()->dispatch( $core )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/nfields/v1/query/page' );
		$request->add_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'per_page' => 50, 'search' => 'x', 'post_type' => 'post' ) ) );
		$res = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $res->get_status() );
		$this->assertNull( $request->get_param( 'search' ) );
		$this->assertNull( $request->get_json_params() );
	}

	/**
	 * Filters, sort and pagination reach the builder as a spec.
	 */
	public function test_grammar_builds_the_spec(): void {
		$this->boot();
		$res = $this->get(
			'/nfields/v1/query/page',
			array(
				'where'    => array( 'pub' => array( 'in' => 'a,b', 'ne' => 'c' ) ),
				'orderby'  => 'date,pub',
				'order'    => 'desc,asc',
				'per_page' => '5',
				'page'     => '2',
			)
		);
		$this->assertSame( 200, $res->get_status() );
		$spec = $this->seen->toSpec();
		$this->assertSame( 'in', $spec->conditions[0]->op );
		$this->assertSame( array( 'a', 'b' ), $spec->conditions[0]->value );
		$this->assertSame( '!=', $spec->conditions[1]->op );
		$this->assertSame( array( array( 'date', 'DESC' ), array( 'pub', 'ASC' ) ), $spec->orders );
		$this->assertSame( 6, $spec->limit ); // One extra row detects a next page.
		$this->assertSame( 5, $spec->offset );
	}

	/**
	 * Hidden, unfilterable and unknown fields all give the same error: no value oracle for anonymous users.
	 */
	public function test_hidden_field_oracle(): void {
		$this->boot();
		foreach ( array( 'hid', 'vis', 'nope' ) as $name ) {
			$res = $this->get( '/nfields/v1/query/page', array( 'where' => array( $name => 'x' ) ) );
			$this->assertSame( 400, $res->get_status(), $name );
			$this->assertSame( 'nfields_rest_field_not_exposed', $res->get_data()['code'], $name );
			$res = $this->get( '/nfields/v1/query/page', array( 'orderby' => $name ) );
			$this->assertSame( 'nfields_rest_field_not_exposed', $res->get_data()['code'], $name );
		}
		$res = $this->get( '/nfields/v1/query/page', array( 'fields' => 'hid' ) );
		$this->assertSame( 'nfields_rest_field_not_exposed', $res->get_data()['code'] );
	}

	/**
	 * A logged-in user may filter on an exposed field that is not rest_filterable; never on a hidden one.
	 */
	public function test_authenticated_may_filter_exposed_fields(): void {
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$res = $this->get( '/nfields/v1/query/page', array( 'where' => array( 'vis' => 'x' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertStringContainsString( 'no-store', (string) $res->get_headers()['Cache-Control'] );
		$res = $this->get( '/nfields/v1/query/page', array( 'where' => array( 'hid' => 'x' ) ) );
		$this->assertSame( 'nfields_rest_field_not_exposed', $res->get_data()['code'] );
	}

	/**
	 * Limits and their error codes.
	 */
	public function test_limits(): void {
		$this->boot();
		$res = $this->get( '/nfields/v1/query/page', array( 'per_page' => '101' ) );
		$this->assertSame( 'nfields_rest_limit_exceeded', $res->get_data()['code'] );
		$this->assertSame( 100, $res->get_data()['data']['max'] );

		$conds = array( 'where' => array( 'pub' => array( 'eq' => '1', 'ne' => '2', 'lt' => '3', 'lte' => '4', 'gt' => '5', 'gte' => '6', 'in' => '7,8', 'nin' => '9,10' ) ), 'any' => array( 'pub' => 'a' ) );
		$res   = $this->get( '/nfields/v1/query/page', $conds );
		$this->assertSame( 'nfields_rest_limit_exceeded', $res->get_data()['code'] );
		$this->assertSame( 'conditions', $res->get_data()['data']['limit'] );

		$res = $this->get( '/nfields/v1/query/page', array( 'page' => '200', 'per_page' => '10' ) );
		$this->assertSame( 'nfields_rest_use_cursor', $res->get_data()['code'] );
		$this->assertSame( 'nfields_rest_invalid_param', $this->get( '/nfields/v1/query/page', array( 'per_page' => 'x' ) )->get_data()['code'] );
		$this->assertSame( 'nfields_rest_invalid_param', $this->get( '/nfields/v1/query/page', array( 'count' => 'bogus' ) )->get_data()['code'] );
		foreach ( array( 'a', '%a', 'a%b%', '%', str_repeat( 'a', 192 ) . '%' ) as $bad ) {
			$this->assertSame( 'nfields_rest_invalid_param', $this->get( '/nfields/v1/query/page', array( 'where' => array( 'pub' => array( 'like' => $bad ) ) ) )->get_data()['code'], $bad );
		}
		$this->assertSame( 200, $this->get( '/nfields/v1/query/page', array( 'where' => array( 'pub' => array( 'like' => 'a%' ) ) ) )->get_status() );
		$this->assertSame( 'nfields_rest_cursor_invalid', $this->get( '/nfields/v1/query/page', array( 'after' => 'zzz' ) )->get_data()['code'] );
		$this->assertSame( 'nfields_rest_cursor_invalid', $this->get( '/nfields/v1/query/page', array( 'after' => 'a.b', 'page' => '2' ) )->get_data()['code'] );
	}

	/**
	 * Anonymous requests cannot choose a status; unknown and non-public post types are refused.
	 */
	public function test_status_and_post_types(): void {
		$this->boot();
		$this->get( '/nfields/v1/query/page', array( 'status' => 'draft' ) );
		$statuses = $this->seen->toSpec()->statuses;
		$this->assertCount( 1, $statuses );
		$this->assertSame( 'Publish', $statuses[0]->name );
		$this->assertSame( 404, $this->get( '/nfields/v1/query/nope' )->get_status() );
		register_post_type( 'nfields_secret', array( 'public' => false ) );
		$res = $this->get( '/nfields/v1/query/nfields_secret' );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'nfields_rest_post_type_not_public', $res->get_data()['code'] );
		unregister_post_type( 'nfields_secret' );
	}

	/**
	 * A subscriber cannot list other statuses; an editor can.
	 */
	public function test_status_needs_capability(): void {
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$res = $this->get( '/nfields/v1/query/page', array( 'status' => 'draft,private' ) );
		$this->assertContains( $res->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $this->get( '/nfields/v1/query/page', array( 'status' => 'draft,private' ) )->get_status() );
		$this->assertSame( 'nfields_rest_invalid_param', $this->get( '/nfields/v1/query/page', array( 'status' => 'bogus' ) )->get_data()['code'] );
	}

	/**
	 * A visitor's query leaves out password-protected posts, so filters cannot be used to guess their values.
	 */
	public function test_visitor_query_excludes_protected_posts(): void {
		$this->boot();
		$locked      = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'pw' ) );
		$open        = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->ids   = array( $open );
		$this->total = 1;
		$this->get( '/nfields/v1/query/page', array( 'fields' => 'pub' ) );
		$hit = array_values( array_filter( $this->seen->toSpec()->conditions, static fn( $c ): bool => 'ID' === $c->field && 'not_in' === $c->op ) );
		$this->assertCount( 1, $hit );
		$this->assertContains( (string) $locked, array_map( 'strval', $hit[0]->value ) );
		$this->assertNotContains( (string) $open, array_map( 'strval', $hit[0]->value ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->seen = null;
		$this->get( '/nfields/v1/query/page', array( 'fields' => 'pub' ) );
		$none = array_filter( $this->seen->toSpec()->conditions, static fn( $c ): bool => 'ID' === $c->field );
		$this->assertCount( 0, $none, 'an account with edit_posts keeps the full view' );
	}

	/**
	 * Facets carry the same exclusion; above the cap a limited query fails closed; a subscriber cannot use unfilterable fields.
	 */
	public function test_facets_cap_and_subscriber_rules(): void {
		$this->boot();
		$locked = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'pw' ) );
		$this->get( '/nfields/v1/facets/page', array( 'facets' => 'cat' ) );
		$this->assertNotNull( $this->seen );
		$hit = array_filter( $this->seen->toSpec()->conditions, static fn( $c ): bool => 'ID' === $c->field && 'not_in' === $c->op );
		$this->assertCount( 1, $hit );

		self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'pw2' ) );
		add_filter( 'nfields/rest/max_protected', static fn(): int => 1 );
		$this->assertSame( 503, $this->get( '/nfields/v1/query/page', array( 'fields' => 'pub' ) )->get_status() );
		remove_all_filters( 'nfields/rest/max_protected' );
		unset( $locked );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$res = $this->get( '/nfields/v1/query/page', array( 'where' => array( 'vis' => 'x' ) ) );
		$this->assertGreaterThanOrEqual( 400, $res->get_status(), 'vis is not rest_filterable' );
	}

	/**
	 * A subscriber is limited like a visitor; the exemption capability is filterable.
	 */
	public function test_limits_need_the_exempt_capability(): void {
		wp_set_current_user( 0 );
		$this->assertTrue( \NFields\Rest\LimitScope::limited() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertTrue( \NFields\Rest\LimitScope::limited() );
		add_filter( 'nfields/rest/exempt_capability', static fn(): string => 'read' );
		$this->assertFalse( \NFields\Rest\LimitScope::limited() );
		remove_all_filters( 'nfields/rest/exempt_capability' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertFalse( \NFields\Rest\LimitScope::limited() );
	}

	/**
	 * Password-protected posts expose neither title, link nor values to visitors.
	 */
	public function test_protected_posts_are_redacted(): void {
		$this->boot();
		$id          = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'pw', 'post_title' => 'Secret' ) );
		$this->ids   = array( $id );
		$this->total = 1;
		$item        = $this->get( '/nfields/v1/query/page', array( 'fields' => 'pub' ) )->get_data()['items'][0];
		$this->assertSame( array( 'id' => $id, 'protected' => true ), $item );
	}

	/**
	 * The remaining grammar reaches the spec; array values are refused.
	 */
	public function test_more_grammar(): void {
		$this->boot();
		$res = $this->get( '/nfields/v1/query/page', array( 'where' => array( 'pub' => array( 'null' => '1' ) ), 'any' => array( 'pub' => 'a,b' ), 'all' => array( 'pub' => 'c' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'null', $this->seen->toSpec()->conditions[0]->op );
		$res = $this->get( '/nfields/v1/query/page', array( 'where' => array( 'pub' => array( 'between' => '1,5', 'nin' => '8,9' ) ) ) );
		$ops = array_map( static fn( $c ) => $c->op, $this->seen->toSpec()->conditions );
		$this->assertSame( array( 'between', 'not_in' ), $ops );
		$this->assertSame( 'nfields_rest_invalid_param', $this->get( '/nfields/v1/query/page', array( 'where' => array( 'pub' => array( 'in' => array( 'a' ) ) ) ) )->get_data()['code'] );
		$this->assertSame( 'nfields_rest_invalid_param', $this->get( '/nfields/v1/query/page', array( 'where' => array( 'pub' => array( 'null' => '5' ) ) ) )->get_data()['code'] );
		$this->total = 1001;
		$this->assertTrue( $this->get( '/nfields/v1/query/page' )->get_data()['total_capped'] );
		$this->total = 1000;
		$this->assertFalse( $this->get( '/nfields/v1/query/page' )->get_data()['total_capped'] );
	}

	/**
	 * `orderby=title` sorts on the pivot title column once the schema is current, and is refused before that.
	 */
	public function test_title_sort(): void {
		$this->boot();
		$res = $this->get( '/nfields/v1/query/page', array( 'orderby' => 'title', 'order' => 'desc' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( array( 'title', 'DESC' ) ), $this->seen->toSpec()->orders );

		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION - 1 );
		$old = $this->get( '/nfields/v1/query/page', array( 'orderby' => 'title' ) );
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		$this->assertSame( 400, $old->get_status() );
	}

	/**
	 * A full page issues a signed cursor and a Link header; the cursor works only for the same query.
	 */
	public function test_cursor_round_trip_and_tamper(): void {
		$this->boot();
		$ids       = self::factory()->post->create_many( 3, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->ids = $ids;
		$res       = $this->get( '/nfields/v1/query/page', array( 'per_page' => '2', 'orderby' => 'id' ) );
		$data      = $res->get_data();
		$this->assertCount( 2, $data['items'] );
		$this->assertNotEmpty( $data['next'] );
		$this->assertStringContainsString( 'rel="next"', (string) $res->get_headers()['Link'] );
		$this->assertStringContainsString( 'after=', (string) $res->get_headers()['Link'] );

		$ok = $this->get( '/nfields/v1/query/page', array( 'per_page' => '2', 'orderby' => 'id', 'after' => $data['next'] ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( array( 'k', $ids[1] ), $this->seen->toSpec()->after );

		$mismatch = $this->get( '/nfields/v1/query/page', array( 'per_page' => '2', 'orderby' => 'date', 'after' => $data['next'] ) );
		$this->assertSame( 'nfields_rest_cursor_invalid', $mismatch->get_data()['code'] );
		$tampered = $this->get( '/nfields/v1/query/page', array( 'per_page' => '2', 'orderby' => 'id', 'after' => 'x' . $data['next'] ) );
		$this->assertSame( 'nfields_rest_cursor_invalid', $tampered->get_data()['code'] );
		$both = $this->get( '/nfields/v1/query/page', array( 'per_page' => '2', 'orderby' => 'id', 'after' => $data['next'], 'page' => '2' ) );
		$this->assertSame( 'nfields_rest_cursor_invalid', $both->get_data()['code'] );

		$this->ids = array( $ids[0], $ids[1] );
		$last      = $this->get( '/nfields/v1/query/page', array( 'per_page' => '2', 'orderby' => 'id' ) );
		$this->assertNull( $last->get_data()['next'] );
		$this->assertArrayNotHasKey( 'Link', $last->get_headers() );
	}

	/**
	 * Embed is one level, limited to relation fields, and skips unpublished and protected posts.
	 */
	public function test_embed(): void {
		$this->boot();
		$pub           = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Venue' ) );
		$draft         = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$locked        = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'x' ) );
		$this->ids     = array( $pub );
		$this->related = array( $pub, $draft, $locked, 999999 );

		$data = $this->get( '/nfields/v1/query/page', array( 'embed' => 'rel' ) )->get_data();
		$this->assertCount( 1, $data['items'][0]['_embedded']['rel'] );
		$this->assertSame( $pub, $data['items'][0]['_embedded']['rel'][0]['id'] );
		$this->assertSame( 'Venue', $data['items'][0]['_embedded']['rel'][0]['title'] );

		register_post_type( 'nfields_hidden', array( 'public' => false ) );
		$hidden        = self::factory()->post->create( array( 'post_type' => 'nfields_hidden', 'post_status' => 'publish' ) );
		$this->related = array( $pub, $hidden );
		$data          = $this->get( '/nfields/v1/query/page', array( 'embed' => 'rel' ) )->get_data();
		$this->assertCount( 1, $data['items'][0]['_embedded']['rel'] );

		$this->assertArrayNotHasKey( '_embedded', $this->get( '/nfields/v1/query/page' )->get_data()['items'][0] );
		$this->assertSame( 400, $this->get( '/nfields/v1/query/page', array( 'embed' => 'rel.x' ) )->get_status() );
		$this->assertSame( 400, $this->get( '/nfields/v1/query/page', array( 'embed' => 'pub' ) )->get_status() );
		$this->assertSame( 400, $this->get( '/nfields/v1/query/page', array( 'embed' => 'hid' ) )->get_status() );
	}

	/**
	 * Cursors skip the anonymous offset cap; row conditions reach the spec and respect exposure.
	 */
	public function test_row_grammar(): void {
		$this->boot();
		$res = $this->get( '/nfields/v1/query/page', array( 'row' => array( 'ser' => array( 'a' => array( 'eq' => 'x', 'in' => '1,2' ) ) ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertCount( 1, $this->seen->toSpec()->rows );
		$this->assertSame( 'ser', $this->seen->toSpec()->rows[0]->series );
		$this->assertCount( 2, $this->seen->toSpec()->rows[0]->conditions );
		foreach ( array(
			array( 'ser' => array( 'b' => 'x' ) ),
			array( 'ser' => array( 'nope' => 'x' ) ),
			array( 'pub' => array( 'a' => 'x' ) ),
			array( 'hid' => array( 'a' => 'x' ) ),
		) as $row ) {
			$this->assertSame( 'nfields_rest_field_not_exposed', $this->get( '/nfields/v1/query/page', array( 'row' => $row ) )->get_data()['code'] );
		}
		$this->assertSame( 'nfields_rest_invalid_param', $this->get( '/nfields/v1/query/page', array( 'row' => array( 'ser' => array( 'a' => array( 'like' => 'x%' ) ) ) ) )->get_data()['code'] );
	}

	/**
	 * Facets: labels, counts, filters reach the builder, total capped for anonymous.
	 */
	public function test_facets_response(): void {
		$this->boot();
		$this->groups = array( 'cat' => array( array( 'value' => 'music', 'count' => 3 ), array( 'value' => 'jazz', 'count' => 1 ) ) );
		$this->total  = 5000;
		$res          = $this->get( '/nfields/v1/facets/page', array( 'facets' => 'cat', 'where' => array( 'pub' => 'x' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( array( array( 'value' => 'music', 'label' => 'Music', 'count' => 3 ), array( 'value' => 'jazz', 'label' => 'jazz', 'count' => 1 ) ), $data['facets']['cat'] );
		$this->assertSame( 1001, $data['total'] );
		$this->assertTrue( $data['total_capped'] );
		$this->assertNotNull( $this->seen );
		$this->assertStringContainsString( 'public', (string) $res->get_headers()['Cache-Control'] );
	}

	/**
	 * Facet oracle: hidden, show-only and unknown fields give the same error for anonymous requests.
	 */
	public function test_facets_hidden_field_oracle(): void {
		$this->boot();
		foreach ( array( 'hid', 'cat2', 'nope' ) as $name ) {
			$res = $this->get( '/nfields/v1/facets/page', array( 'facets' => $name ) );
			$this->assertSame( 400, $res->get_status() );
			$this->assertSame( 'nfields_rest_field_not_exposed', $res->get_data()['code'] );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->get( '/nfields/v1/facets/page', array( 'facets' => 'cat2' ) )->get_status() );
		$res = $this->get( '/nfields/v1/facets/page', array( 'facets' => 'hid' ) );
		$this->assertSame( 'nfields_rest_field_not_exposed', $res->get_data()['code'] );
	}

	/**
	 * Facet parameter validation and the per-request limit.
	 */
	public function test_facets_limits(): void {
		$this->boot();
		$this->assertSame( 400, $this->get( '/nfields/v1/facets/page' )->get_status() );
		$res = $this->get( '/nfields/v1/facets/page', array( 'facets' => 'cat,cat,pub,vis,cat2,hid' ) );
		$this->assertSame( 'nfields_rest_limit_exceeded', $res->get_data()['code'] );
		$this->assertSame( 404, $this->get( '/nfields/v1/facets/nope', array( 'facets' => 'cat' ) )->get_status() );
	}

	/**
	 * Password-protected posts are in a query only for users who may edit them.
	 */
	public function test_protected_posts_follow_the_edit_capability(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$mine   = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'pw' ) );
		$this->boot();
		$left_out = function ( int $user, string $route, array $params ): array {
			wp_set_current_user( $user );
			$this->seen = null;
			$this->get( $route, $params );
			$this->assertNotNull( $this->seen );
			$hit = array_filter( $this->seen->toSpec()->conditions, static fn( $c ): bool => 'ID' === $c->field && 'not_in' === $c->op );
			return array() === $hit ? array() : array_map( 'intval', reset( $hit )->value );
		};
		foreach ( array( '/nfields/v1/query/page' => array( 'fields' => 'pub' ), '/nfields/v1/facets/page' => array( 'facets' => 'cat' ) ) as $route => $params ) {
			$this->assertSame( array( $mine ), $left_out( self::factory()->user->create( array( 'role' => 'contributor' ) ), $route, $params ) );
			$this->assertSame( array( $mine ), $left_out( $author, $route, $params ) );
			$this->assertSame( array(), $left_out( self::factory()->user->create( array( 'role' => 'editor' ) ), $route, $params ) );
		}
	}
}

<?php
/**
 * Core /wp/v2 `nfields` field and `nfields` query parameter (WP 3.9f).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Generic.Formatting.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Rest\CoreExtension;
use NFields\Rest\Exposure;
use NFields\Rest\Headers;
use NFields\Rest\ObjectFieldsController;
use NFields\Rest\QueryController;

/**
 * The extension reads and writes through the same controller as /fields.
 */
class CoreExtensionRestTest extends WP_UnitTestCase {

	/**
	 * In-memory values: "<acf id>|<field key>" => value.
	 *
	 * @var array<string,mixed>
	 */
	private array $values = array();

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
		delete_option( 'nfields_rest_anonymous_mode' );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Register the extension with a private registry and in-memory store.
	 */
	private function boot(): void {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_page',
				'title'    => 'Page',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text', 'show_in_rest' => 1, 'nfields' => array( 'rest_filterable' => 1 ) ),
					array( 'key' => 'field_h', 'name' => 'h', 'type' => 'text' ),
				),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_comment',
				'title'    => 'Comment',
				'location' => array( array( array( 'param' => 'comment', 'operator' => '==', 'value' => 'comment' ) ) ),
				'fields'   => array( array( 'key' => 'field_c', 'name' => 'c', 'type' => 'text', 'show_in_rest' => 1 ) ),
			)
		);
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		update_option( 'nfields_rest_anonymous_mode', 'open' );
		$this->values = array();
		$read         = fn( string $key, mixed $id ): mixed => $this->values[ $id . '|' . $key ] ?? null;
		$write        = function ( string $key, mixed $value, mixed $id ): bool {
			$this->values[ $id . '|' . $key ] = $value;
			return true;
		};
		$ids          = fn(): array => $this->matches;

		$this->dropPluginHooks();
		$exposure = new Exposure();
		( new CoreExtension(
			new ObjectFieldsController( $r, $exposure, new Headers(), $read, $write ),
			new QueryController( $r, $exposure, new Headers(), $ids )
		) )->register();
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/**
	 * Remove the plugin's own CoreExtension (empty registry) so only the test one runs.
	 */
	private function dropPluginHooks(): void {
		global $wp_filter;
		foreach ( array( 'rest_api_init', 'rest_request_before_callbacks' ) as $hook ) {
			foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn = $callback['function'];
					if ( is_array( $fn ) && ( $fn[0] instanceof CoreExtension || $fn[0] instanceof \NFields\Rest\Server ) ) {
						remove_filter( $hook, $fn, $priority );
					}
				}
			}
		}
	}

	/**
	 * The field lists exposed values only.
	 */
	public function test_get_returns_exposed_values(): void {
		$this->boot();
		$id                         = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->values[ $id . '|field_a' ] = 'x';
		$this->values[ $id . '|field_h' ] = 'secret';
		$response                   = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages/' . $id ) );
		$this->assertSame( array( 'a' => 'x' ), (array) $response->get_data()['nfields'] );
	}

	/**
	 * An editor saves through the field; an anonymous request saves nothing.
	 */
	public function test_save_needs_login(): void {
		$this->boot();
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );

		$anon = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
		$anon->set_body_params( array( 'nfields' => array( 'a' => 'anon' ) ) );
		rest_do_request( $anon );
		$this->assertArrayNotHasKey( $id . '|field_a', $this->values );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$edit = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
		$edit->set_body_params( array( 'nfields' => array( 'a' => 'saved' ) ) );
		$response = rest_do_request( $edit );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'saved', $this->values[ $id . '|field_a' ] );
	}

	/**
	 * A hidden field is refused for an editor too, and nothing is saved.
	 */
	public function test_unexposed_field_is_refused(): void {
		$this->boot();
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$edit = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
		$edit->set_body_params( array( 'nfields' => array( 'h' => 'no' ) ) );
		$response = rest_do_request( $edit );
		$this->assertTrue( $response->is_error() );
		$this->assertArrayNotHasKey( $id . '|field_h', $this->values );
	}

	/**
	 * An anonymous comment through /wp/v2/comments stores no `nfields` value.
	 */
	public function test_anonymous_comment_saves_no_values(): void {
		$this->boot();
		add_filter( 'rest_allow_anonymous_comments', '__return_true' );
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$req  = new WP_REST_Request( 'POST', '/wp/v2/comments' );
		$req->set_body_params(
			array(
				'post'         => $post,
				'content'      => 'Hi',
				'author_name'  => 'A',
				'author_email' => 'a@example.org',
				'nfields'           => array( 'c' => 'anon' ),
			)
		);
		$response = rest_do_request( $req );
		$this->assertSame( 201, $response->get_status() );
		remove_filter( 'rest_allow_anonymous_comments', '__return_true' );
		$this->assertSame( array(), array_filter( array_keys( $this->values ), static fn( $k ) => str_ends_with( (string) $k, '|field_c' ) ) );
	}

	/**
	 * The `nfields` query parameter narrows the collection to the matched IDs.
	 */
	public function test_nfields_param_narrows_collection(): void {
		$this->boot();
		$a = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$b = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->matches = array( $b );
		$req           = new WP_REST_Request( 'GET', '/wp/v2/pages' );
		$req->set_query_params( array( 'nfields' => array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) ) ) );
		$ids = wp_list_pluck( rest_do_request( $req )->get_data(), 'id' );
		$this->assertSame( array( $b ), $ids );
		$this->assertNotContains( $a, $ids );
	}

	/**
	 * No match gives an empty list; a hidden field is refused.
	 */
	public function test_nfields_param_empty_and_refused(): void {
		$this->boot();
		self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->matches = array();
		$req           = new WP_REST_Request( 'GET', '/wp/v2/pages' );
		$req->set_query_params( array( 'nfields' => array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) ) ) );
		$this->assertSame( array(), rest_do_request( $req )->get_data() );

		$bad = new WP_REST_Request( 'GET', '/wp/v2/pages' );
		$bad->set_query_params( array( 'nfields' => array( 'where' => array( 'h' => array( 'eq' => 'x' ) ) ) ) );
		$this->assertTrue( rest_do_request( $bad )->is_error() );
	}

	/**
	 * Saving through the controller writes nothing without a login.
	 */
	public function test_save_for_anonymous_is_noop(): void {
		$this->boot();
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$write      = function (): bool {
			$this->values['written'] = true;
			return true;
		};
		$controller = new ObjectFieldsController( new LocalRegistry(), new Exposure(), new Headers(), null, $write );
		$this->assertTrue( $controller->saveFor( 'post', $id, array( 'a' => 'x' ) ) );
		$this->assertArrayNotHasKey( 'written', $this->values );
	}

	/**
	 * Anonymous requests are refused when anonymous queries are off.
	 */
	public function test_anonymous_off_refuses(): void {
		$this->boot();
		update_option( 'nfields_rest_anonymous_mode', 'off' );
		$req = new WP_REST_Request( 'GET', '/wp/v2/pages' );
		$req->set_query_params( array( 'nfields' => array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) ) ) );
		$this->assertTrue( rest_do_request( $req )->is_error() );
	}

	/**
	 * Too many matches are refused for an anonymous request.
	 */
	public function test_match_cap(): void {
		$this->boot();
		add_filter( 'nfields/rest/core_nfields_max_ids', static fn() => 2 );
		$this->matches = array( 1, 2, 3 );
		$req           = new WP_REST_Request( 'GET', '/wp/v2/pages' );
		$req->set_query_params( array( 'nfields' => array( 'where' => array( 'a' => array( 'eq' => 'x' ) ) ) ) );
		$this->assertTrue( rest_do_request( $req )->is_error() );
		remove_all_filters( 'nfields/rest/core_nfields_max_ids' );
	}
}

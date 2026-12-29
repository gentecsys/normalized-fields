<?php
/**
 * Admin edit form routes (WP 4.3a).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Rest\AdminObjectFormController;
use NFields\Rest\Headers;

/**
 * Form definition and values save with an in-memory value store.
 */
class AdminObjectFormRestTest extends WP_UnitTestCase {

	/**
	 * In-memory values: "<acf id>|<field key>" => value.
	 *
	 * @var array<string,mixed>
	 */
	private array $values = array();

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		remove_all_filters( 'acf/validate_value' );
		parent::tear_down();
	}

	/**
	 * Register the routes with a private registry and the in-memory store.
	 */
	private function boot(): void {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_page',
				'title'    => 'Page',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_a', 'name' => 'a', 'label' => 'A', 'type' => 'text' ),
					array( 'key' => 'field_req', 'name' => 'req', 'label' => 'Req', 'type' => 'text', 'required' => 1 ),
					array( 'key' => 'field_n', 'name' => 'n', 'label' => 'N', 'type' => 'number', 'min' => 1, 'max' => 10 ),
					array(
						'key'        => 'field_rows',
						'name'       => 'rows',
						'type'       => 'repeater',
						'sub_fields' => array(
							array( 'key' => 'field_s1', 'name' => 's1', 'type' => 'text', 'required' => 1 ),
							array( 'key' => 'field_s2', 'name' => 's2', 'type' => 'number', 'max' => 5 ),
						),
					),
					array(
						'key'        => 'field_limited',
						'name'       => 'limited',
						'label'      => 'Limited',
						'type'       => 'repeater',
						'min'        => 2,
						'max'        => 3,
						'sub_fields' => array( array( 'key' => 'field_l1', 'name' => 'l1', 'type' => 'text' ) ),
					),
				),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_post',
				'title'    => 'Post',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
				'fields'   => array( array( 'key' => 'field_p', 'name' => 'p', 'type' => 'text' ) ),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_opts',
				'title'    => 'Options',
				'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'acf-options' ) ) ),
				'fields'   => array( array( 'key' => 'field_o', 'name' => 'o', 'type' => 'text' ) ),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_item',
				'title'    => 'Menu item',
				'location' => array( array( array( 'param' => 'nav_menu_item', 'operator' => '==', 'value' => 'location/nfields_primary' ) ) ),
				'fields'   => array( array( 'key' => 'field_i', 'name' => 'i', 'type' => 'text' ) ),
			)
		);
		$this->values = array();
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		$read  = fn( string $key, mixed $id ): mixed => $this->values[ $id . '|' . $key ] ?? null;
		$write = function ( string $key, mixed $value, mixed $id ): bool {
			$this->values[ $id . '|' . $key ] = $value;
			return true;
		};
		global $wp_filter;
		if ( isset( $wp_filter['rest_api_init'] ) ) {
			foreach ( $wp_filter['rest_api_init']->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn = $callback['function'];
					if ( is_array( $fn ) && $fn[0] instanceof AdminObjectFormController ) {
						remove_action( 'rest_api_init', $fn, $priority );
					}
				}
			}
		}
		( new AdminObjectFormController( $r, new Headers(), $read, $write ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string              $method Method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $params JSON body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( 'PUT' === $method ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Visitors and users who cannot edit are refused; unknown objects are 404.
	 */
	public function test_permissions(): void {
		$this->boot();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( 401, $this->call( 'GET', "/nfields/v1/admin/objects/post/$page/form" )->get_status() );
		$this->assertSame( 401, $this->call( 'GET', '/nfields/v1/admin/objects/post/99999999/form' )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( 'GET', "/nfields/v1/admin/objects/post/$page/form" )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 404, $this->call( 'GET', '/nfields/v1/admin/objects/post/99999999/form' )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/nfields/v1/admin/objects/post/12x/form' )->get_status() );
	}

	/**
	 * The Add New User form needs `create_users`, has no values, and cannot be saved over REST.
	 */
	public function test_new_user_form(): void {
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/nfields/v1/admin/objects/user/new/form' )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->call( 'GET', '/nfields/v1/admin/objects/user/new/form' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 0, $res->get_data()['id'] );
		$this->assertSame( 400, $this->call( 'PUT', '/nfields/v1/admin/objects/user/new/values', array( 'values' => array( 'field_a' => 'x' ) ) )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/nfields/v1/admin/objects/term/new/form' )->get_status() );
	}

	/**
	 * The Add New Tag form needs the taxonomy's manage cap, has no values, and cannot be saved over REST.
	 */
	public function test_new_term_form(): void {
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/nfields/v1/admin/objects/term/new-post_tag/form' )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->call( 'GET', '/nfields/v1/admin/objects/term/new-post_tag/form' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 0, $res->get_data()['id'] );
		$this->assertSame( 400, $this->call( 'PUT', '/nfields/v1/admin/objects/term/new-post_tag/values', array( 'values' => array( 'field_a' => 'x' ) ) )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/nfields/v1/admin/objects/term/new-nope/form' )->get_status() );
	}

	/**
	 * The form lists only the collections matching the object, with raw values by field key, never cached.
	 */
	public function test_form_returns_matching_collections_and_values(): void {
		$this->boot();
		$page                               = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $page . '|field_a' ] = 'hello';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res  = $this->call( 'GET', "/nfields/v1/admin/objects/post/$page/form" );
		$data = $res->get_data();
		$this->assertSame( 200, $res->get_status() );
		$this->assertStringContainsString( 'no-store', (string) $res->get_headers()['Cache-Control'] );
		$this->assertSame( array( 'group_page' ), array_column( $data['collections'], 'key' ) );
		$fields = array_column( $data['collections'][0]['fields'], null, 'key' );
		$this->assertSame( 'field_s1', $fields['field_rows']['sub_fields'][0]['key'] );
		$this->assertSame( 'hello', ( (array) $data['values'] )['field_a'] );
		$this->assertArrayHasKey( 'field_rows', (array) $data['values'] );
	}

	/**
	 * Values are saved by field key and read back.
	 */
	public function test_save_writes_by_key(): void {
		$this->boot();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->call( 'PUT', "/nfields/v1/admin/objects/post/$page/values", array( 'values' => array( 'field_a' => 'x', 'field_req' => 'y', 'field_rows' => array( array( 'field_s1' => 'r' ) ) ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'x', $this->values[ $page . '|field_a' ] );
		$this->assertSame( 'y', ( (array) $res->get_data()['values'] )['field_req'] );
	}

	/**
	 * A failing value saves nothing; unknown keys and bad bodies are 400; a stale schema is 503.
	 */
	public function test_save_validation_and_guards(): void {
		$this->boot();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$url = "/nfields/v1/admin/objects/post/$page/values";

		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_a' => 'x', 'field_req' => '' ) ) );
		$this->assertSame( 422, $res->get_status() );
		$this->assertArrayHasKey( 'field_req', $res->get_data()['data']['errors'] );
		$this->assertSame( array(), $this->values );

		add_filter( 'acf/validate_value/key=field_a', static fn() => 'Too short' );
		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_a' => 'x', 'field_req' => 'y' ) ) );
		$this->assertSame( 'Too short', $res->get_data()['data']['errors']['field_a'] );
		$this->assertSame( array(), $this->values );

		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_req' => 'y', 'field_rows' => array( array( 'field_s1' => 'ok' ), array( 'field_s1' => '' ) ) ) ) );
		$this->assertSame( 422, $res->get_status() );
		$this->assertSame( array( 'field_rows.1.field_s1' ), array_keys( $res->get_data()['data']['errors'] ) );
		$this->assertSame( array(), $this->values );

		$this->assertSame( 400, $this->call( 'PUT', $url, array( 'values' => array( 'field_p' => 'x' ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'PUT', $url, array( 'values' => array() ) )->get_status() );

		remove_all_filters( 'acf/validate_value' );
		update_option( \NFields\Install\Upgrader::OPTION, 0 );
		$this->assertSame( 503, $this->call( 'PUT', $url, array( 'values' => array( 'field_req' => 'y' ) ) )->get_status() );
		$this->assertSame( array(), $this->values );
	}

	/**
	 * Number limits are enforced at the top level and inside Series rows; an empty required field is refused.
	 */
	public function test_number_limits_and_empty_required(): void {
		$this->boot();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$url = "/nfields/v1/admin/objects/post/$page/values";

		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_req' => 'y', 'field_n' => 99 ) ) );
		$this->assertSame( 422, $res->get_status() );
		$this->assertSame( 'Value must be equal to or lower than 10', $res->get_data()['data']['errors']['field_n'] );
		$this->assertSame( array(), $this->values );

		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_req' => 'y', 'field_n' => 'abc' ) ) );
		$this->assertSame( 'Value must be a number', $res->get_data()['data']['errors']['field_n'] );

		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_req' => 'y', 'field_rows' => array( array( 'field_s1' => 'a', 'field_s2' => 9 ) ) ) ) );
		$this->assertSame( array( 'field_rows.0.field_s2' ), array_keys( $res->get_data()['data']['errors'] ) );

		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_req' => '' ) ) );
		$this->assertSame( 422, $res->get_status() );
		$this->assertArrayHasKey( 'field_req', $res->get_data()['data']['errors'] );

		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_req' => 'y', 'field_n' => '' ) ) );
		$this->assertSame( 200, $res->get_status() );
	}

	/**
	 * Series row limits: the maximum always applies; the minimum once a row exists, so an empty optional Series saves.
	 */
	public function test_series_row_limits(): void {
		$this->boot();
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$url  = "/nfields/v1/admin/objects/post/$page/values";
		$rows = static fn( int $n ): array => array_fill( 0, $n, array( 'field_l1' => 'x' ) );

		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_limited' => $rows( 4 ) ) ) );
		$this->assertSame( 422, $res->get_status() );
		$this->assertSame( 'Limited allows at most 3 rows.', $res->get_data()['data']['errors']['field_limited'] );

		$res = $this->call( 'PUT', $url, array( 'values' => array( 'field_limited' => $rows( 1 ) ) ) );
		$this->assertSame( 'Limited needs at least 2 rows.', $res->get_data()['data']['errors']['field_limited'] );
		$this->assertSame( array(), $this->values );

		$this->assertSame( 200, $this->call( 'PUT', $url, array( 'values' => array( 'field_limited' => array() ) ) )->get_status() );
		$this->assertSame( 200, $this->call( 'PUT', $url, array( 'values' => array( 'field_limited' => $rows( 2 ) ) ) )->get_status() );
		$this->assertCount( 2, $this->values[ $page . '|field_limited' ] );
	}

	/**
	 * Options pages use the manage_options capability and the options screen.
	 */
	public function test_options_page(): void {
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '/nfields/v1/admin/objects/options/option/form' )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->call( 'GET', '/nfields/v1/admin/objects/options/option/form' )->get_status() );
	}

	/**
	 * An options slug no collection names is not found.
	 */
	public function test_unknown_options_page_is_not_found(): void {
		$this->boot();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 404, $this->call( 'GET', '/nfields/v1/admin/objects/options/not-a-page/form' )->get_status() );
	}

	/**
	 * A menu item matches the rules of its menu; an item not in a menu yet takes the menu named in the request.
	 */
	public function test_menu_item_form_and_menu_hint(): void {
		$this->boot();
		register_nav_menu( 'nfields_primary', 'Primary' );
		$menu = (int) wp_create_nav_menu( 'Main' );
		set_theme_mod( 'nav_menu_locations', array( 'nfields_primary' => $menu ) );
		$args   = array( 'menu-item-title' => 'A', 'menu-item-url' => 'https://example.com/' );
		$listed = (int) wp_update_nav_menu_item( $menu, 0, $args + array( 'menu-item-status' => 'publish' ) );
		$added  = (int) wp_update_nav_menu_item( 0, 0, $args );
		$form   = function ( int $id, int $hint = 0 ): WP_REST_Response {
			$request = new WP_REST_Request( 'GET', "/nfields/v1/admin/objects/post/$id/form" );
			$request->set_query_params( $hint > 0 ? array( 'menu' => (string) $hint ) : array() );
			return rest_get_server()->dispatch( $request );
		};
		$keys   = fn( WP_REST_Response $res ): array => array_column( $res->get_data()['collections'], 'key' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $form( $listed )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'group_item' ), $keys( $form( $listed ) ) );
		$this->assertSame( array(), $keys( $form( $added ) ) );
		$this->assertSame( array( 'group_item' ), $keys( $form( $added, $menu ) ) );

		$request = new WP_REST_Request( 'PUT', "/nfields/v1/admin/objects/post/$added/values" );
		$request->set_query_params( array( 'menu' => (string) $menu ) );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'values' => array( 'field_i' => 'x' ) ) ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertSame( 'x', $this->values[ $added . '|field_i' ] );
	}
}

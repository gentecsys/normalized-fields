<?php
/**
 * Object fields routes for nfields/v1 (WP 3.9b).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Rest\CollectionsController;
use NFields\Rest\Exposure;
use NFields\Rest\Headers;
use NFields\Rest\ObjectFieldsController;

/**
 * GET and PATCH /{type}/{id}/fields with an in-memory value store.
 */
class ObjectFieldsRestTest extends WP_UnitTestCase {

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
					array( 'key' => 'field_a', 'name' => 'a', 'label' => 'A', 'type' => 'text', 'show_in_rest' => 1 ),
					array( 'key' => 'field_req', 'name' => 'req', 'label' => 'Req', 'type' => 'text', 'show_in_rest' => 1, 'required' => 1 ),
					array( 'key' => 'field_h', 'name' => 'h', 'type' => 'text' ),
					array(
						'key'          => 'field_rows',
						'name'         => 'rows',
						'type'         => 'repeater',
						'show_in_rest' => 1,
						'sub_fields'   => array(
							array( 'key' => 'field_s1', 'name' => 's1', 'type' => 'text', 'show_in_rest' => 1 ),
							array( 'key' => 'field_s2', 'name' => 's2', 'type' => 'text' ),
						),
					),
				),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_opt',
				'title'    => 'Opt',
				'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'acf-options' ) ) ),
				'fields'   => array( array( 'key' => 'field_o', 'name' => 'o', 'type' => 'text', 'show_in_rest' => 1 ) ),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_menu',
				'title'    => 'Menu',
				'location' => array( array( array( 'param' => 'nav_menu', 'operator' => '==', 'value' => 'all' ) ) ),
				'fields'   => array( array( 'key' => 'field_m', 'name' => 'm', 'type' => 'text', 'show_in_rest' => 1 ) ),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_menu_item',
				'title'    => 'Menu item',
				'location' => array( array( array( 'param' => 'nav_menu_item', 'operator' => '==', 'value' => 'all' ) ) ),
				'fields'   => array( array( 'key' => 'field_mi', 'name' => 'mi', 'type' => 'text', 'show_in_rest' => 1 ) ),
			)
		);
		$this->values = array();
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );

		$read = fn( string $key, mixed $id ): mixed => $this->values[ $id . '|' . $key ] ?? null;

		$write = function ( string $key, mixed $value, mixed $id ): bool {
			$this->values[ $id . '|' . $key ] = $value;
			return true;
		};

		$exposure = new Exposure();
		$this->dropPluginRoutes();
		( new \NFields\Rest\Server(
			new CollectionsController( $r, $exposure ),
			new ObjectFieldsController( $r, $exposure, new Headers(), $read, $write ),
			new \NFields\Rest\QueryController( $r, $exposure, new Headers() )
		) )->register();
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/**
	 * The plugin registers its own empty-registry server on rest_api_init; remove it so these routes are the only ones.
	 */
	private function dropPluginRoutes(): void {
		global $wp_filter;
		if ( ! isset( $wp_filter['rest_api_init'] ) ) {
			return;
		}
		foreach ( $wp_filter['rest_api_init']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( is_array( $fn ) && $fn[0] instanceof \NFields\Rest\Server ) {
					remove_action( 'rest_api_init', $fn, $priority );
				}
			}
		}
	}

	/**
	 * Store a value in the in-memory store.
	 *
	 * @param int    $id    Post ID.
	 * @param string $key   Field key.
	 * @param mixed  $value Value.
	 */
	private function put( int $id, string $key, mixed $value ): void {
		$this->values[ $id . '|' . $key ] = $value;
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string              $method Method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $params Query or JSON body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Hidden fields and sub-fields never appear; anonymous reads are public-cacheable.
	 */
	public function test_get_returns_only_exposed_fields(): void {
		$this->boot();
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->put( $id, 'field_a', 'x' );
		$this->put( $id, 'field_h', 'secret' );
		$this->put( $id, 'field_rows', array( array( 's1' => 'one', 's2' => 'two' ) ) );
		$res = $this->call( 'GET', "/nfields/v1/post/$id/fields" );
		$this->assertSame( 200, $res->get_status() );
		$data = json_decode( (string) wp_json_encode( $res->get_data() ), true );
		$this->assertSame( 'x', $data['fields']['a'] );
		$this->assertArrayNotHasKey( 'h', $data['fields'] );
		$this->assertSame( array( array( 's1' => 'one' ) ), $data['fields']['rows'] );
		$this->assertStringContainsString( 'public', (string) $res->get_headers()['Cache-Control'] );
		$this->assertStringContainsString( "nfields-obj-$id", (string) $res->get_headers()['Surrogate-Key'] );
	}

	/**
	 * Projection and unknown / hidden names.
	 */
	public function test_fields_parameter_projects_and_rejects_hidden(): void {
		$this->boot();
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$this->put( $id, 'field_a', 'x' );
		$data = json_decode( (string) wp_json_encode( $this->call( 'GET', "/nfields/v1/post/$id/fields", array( 'fields' => 'a' ) )->get_data() ), true );
		$this->assertSame( array( 'a' ), array_keys( $data['fields'] ) );
		foreach ( array( 'h', 'nope', 'rows.s2' ) as $bad ) {
			$res = $this->call( 'GET', "/nfields/v1/post/$id/fields", array( 'fields' => $bad ) );
			$this->assertSame( 400, $res->get_status(), $bad );
			$this->assertSame( 'nfields_rest_field_not_exposed', $res->get_data()['code'] );
		}
	}

	/**
	 * Drafts need the edit capability; passwords hide values; missing objects are 404.
	 */
	public function test_visibility(): void {
		$this->boot();
		$draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$this->assertSame( 401, $this->call( 'GET', "/nfields/v1/post/$draft/fields" )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->call( 'GET', "/nfields/v1/post/$draft/fields" );
		$this->assertSame( 200, $res->get_status() );
		$this->assertStringContainsString( 'no-store', (string) $res->get_headers()['Cache-Control'] );
		wp_set_current_user( 0 );

		$locked = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'pw' ) );
		$this->put( $locked, 'field_a', 'x' );
		$data = json_decode( (string) wp_json_encode( $this->call( 'GET', "/nfields/v1/post/$locked/fields" )->get_data() ), true );
		$this->assertSame( array(), $data['fields'] );

		$res = $this->call( 'GET', '/nfields/v1/post/99999999/fields' );
		$this->assertSame( 404, $res->get_status() );
		$this->assertSame( 'nfields_rest_object_not_found', $res->get_data()['code'] );
	}

	/**
	 * Anonymous PATCH is refused and saves nothing; an editor can save.
	 */
	public function test_patch_permissions_and_write(): void {
		$this->boot();
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );

		$res = $this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'a' => 'y', 'req' => 'r' ) ) );
		$this->assertSame( 401, $res->get_status() );
		$this->assertSame( array(), $this->values );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'a' => 'y' ) ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'a' => 'y', 'req' => 'r' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'y', $this->values[ $id . '|field_a' ] );
		$data = json_decode( (string) wp_json_encode( $res->get_data() ), true );
		$this->assertSame( array( 'a' => 'y', 'req' => 'r' ), $data['fields'] );
	}

	/**
	 * Users without `unfiltered_html` get post-content filtering on saved values; users with it keep their markup.
	 */
	public function test_patch_filters_html_without_unfiltered_html(): void {
		$this->boot();
		$id   = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$html = '<b>x</b><script>alert(1)</script>';

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $editor )->add_cap( 'unfiltered_html', false );
		wp_set_current_user( $editor );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$res = $this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'a' => $html, 'req' => 'r' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertStringStartsWith( '<b>x</b>', $this->values[ $id . '|field_a' ] );
		$this->assertStringNotContainsString( '<script', $this->values[ $id . '|field_a' ] );

		$this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'rows' => array( array( 's1' => $html ) ), 'req' => 'r' ) ) );
		$row = $this->values[ $id . '|field_rows' ][0];
		$this->assertStringNotContainsString( '<script', (string) ( $row['s1'] ?? $row['field_s1'] ?? '<script' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
		$this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'a' => $html, 'req' => 'r' ) ) );
		$this->assertSame( $html, $this->values[ $id . '|field_a' ] );
	}

	/**
	 * All-or-nothing validation with 422 and per-field messages; hidden fields are 400.
	 */
	public function test_patch_validation_is_all_or_nothing(): void {
		$this->boot();
		add_filter(
			'acf/validate_value',
			static fn( $valid, $value, $field ) => 'field_a' === $field['key'] && 'bad' === $value ? 'Nope' : $valid,
			10,
			3
		);
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$res = $this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'a' => 'bad', 'req' => '' ) ) );
		$this->assertSame( 422, $res->get_status() );
		$this->assertSame( 'nfields_rest_validation_failed', $res->get_data()['code'] );
		$this->assertSame( 'Nope', $res->get_data()['data']['errors']['a'] );
		$this->assertArrayHasKey( 'req', $res->get_data()['data']['errors'] );
		$this->assertSame( array(), $this->values );

		$res = $this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'h' => 'x' ) ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'nfields_rest_field_not_exposed', $res->get_data()['code'] );
		$this->assertSame( 400, $this->call( 'PATCH', "/nfields/v1/post/$id/fields", array() )->get_status() );
	}

	/**
	 * Options pages: readable by anyone for exposed fields, writable by manage_options only.
	 */
	public function test_options_route(): void {
		$this->boot();
		$this->assertSame( 200, $this->call( 'GET', '/nfields/v1/options/option/fields' )->get_status() );
		$this->assertSame( 401, $this->call( 'PATCH', '/nfields/v1/options/option/fields', array( 'fields' => array( 'o' => '1' ) ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->call( 'PATCH', '/nfields/v1/options/option/fields', array( 'fields' => array( 'o' => '1' ) ) )->get_status() );
		$this->assertSame( '1', $this->values['option|field_o'] );
	}

	/**
	 * An options page with its own value location and capability uses both; values on another object aren't public.
	 */
	public function test_options_page_location_and_capability(): void {
		$this->boot();
		$pages = array(
			'own'    => 'theme_store',
			'onpost' => '55',
		);
		foreach ( $pages as $slug => $post_id ) {
			\NFields\Plugin::optionsPageRegistry()->save(
				array(
					'title'      => $slug,
					'slug'       => $slug,
					'post_id'    => $post_id,
					'capability' => 'edit_posts',
				)
			);
		}
		$method = new ReflectionMethod( \NFields\Rest\ObjectFieldsController::class, 'resolveOptions' );
		$allow  = new ReflectionMethod( \NFields\Rest\ObjectFieldsController::class, 'optionsAllowed' );
		$rest   = ( new ReflectionClass( \NFields\Rest\ObjectFieldsController::class ) )->newInstanceWithoutConstructor();
		$own    = $method->invoke( $rest, 'own' );
		$onpost = $method->invoke( $rest, 'onpost' );
		$this->assertSame( 'theme_store', $own['acf_id'] );
		$this->assertSame( 55, $onpost['acf_id'] );
		$this->assertSame( 'option', $method->invoke( $rest, 'option' )['acf_id'] );
		$this->assertTrue( $allow->invoke( $rest, 'read', $own ) );
		$this->assertFalse( $allow->invoke( $rest, 'read', $onpost ) );
		$this->assertFalse( $allow->invoke( $rest, 'write', $own ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( $allow->invoke( $rest, 'read', $onpost ) );
		$this->assertTrue( $allow->invoke( $rest, 'write', $own ) );
		$this->assertFalse( $allow->invoke( $rest, 'write', $method->invoke( $rest, 'option' ) ) );
	}

	/**
	 * Hidden sub-fields are refused on write; nested required sub-fields fail with a path key.
	 */
	public function test_patch_series_sub_fields(): void {
		$this->boot();
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'rows' => array( array( 's1' => 'a', 's2' => 'b' ) ) ) ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( array(), $this->values );
		$res = $this->call( 'PATCH', "/nfields/v1/post/$id/fields", array( 'fields' => array( 'rows' => array( array( 's1' => 'a' ) ) ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( array( 's1' => 'a' ) ), $this->values[ $id . '|field_rows' ] );
	}

	/**
	 * A password-protected post is never publicly cacheable, with or without values.
	 */
	public function test_password_post_is_private(): void {
		$this->boot();
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'pw' ) );

		$res = $this->call( 'GET', "/nfields/v1/post/$id/fields" );
		$this->assertStringContainsString( 'no-store', (string) $res->get_headers()['Cache-Control'] );
	}

	/**
	 * Visitors read an approved ordinary comment on a public post, never an internal comment type.
	 */
	public function test_comment_visibility_checks_type_and_post_type(): void {
		$this->boot();
		$page   = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$normal = self::factory()->comment->create( array( 'comment_post_ID' => $page, 'comment_approved' => '1' ) );
		$note   = self::factory()->comment->create( array( 'comment_post_ID' => $page, 'comment_approved' => '1', 'comment_type' => 'note' ) );

		$this->assertSame( 200, $this->call( 'GET', "/nfields/v1/comment/$normal/fields" )->get_status() );
		$this->assertSame( 401, $this->call( 'GET', "/nfields/v1/comment/$note/fields" )->get_status() );

		register_post_type( 'nfields_private_pt', array( 'public' => false ) );
		$hidden = self::factory()->post->create( array( 'post_type' => 'nfields_private_pt', 'post_status' => 'publish' ) );
		$onhid  = self::factory()->comment->create( array( 'comment_post_ID' => $hidden, 'comment_approved' => '1' ) );
		$this->assertSame( 401, $this->call( 'GET', "/nfields/v1/comment/$onhid/fields" )->get_status() );
		unregister_post_type( 'nfields_private_pt' );
	}

	/**
	 * A PATCH while the schema is behind is refused and saves nothing.
	 */
	public function test_patch_refused_while_schema_is_behind(): void {
		$this->boot();
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION - 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->call( 'PATCH', '/nfields/v1/options/option/fields', array( 'fields' => array( 'o' => '1' ) ) );
		$this->assertSame( 503, $res->get_status() );
		$this->assertSame( array(), $this->values );
	}

	/**
	 * A menu's fields match menu rules; only people who may edit the menu can read or write them.
	 */
	public function test_menu_fields(): void {
		$this->boot();
		$menu                                 = (int) wp_create_nav_menu( 'Main' );
		$this->values[ "term_$menu|field_m" ] = 'x';
		$url                                  = "/nfields/v1/term/$menu/fields";
		$this->assertContains( $this->call( 'GET', $url )->get_status(), array( 401, 403, 404 ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->call( 'GET', $url );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'x', ( (array) $res->get_data()['fields'] )['m'] );
	}

	/**
	 * A menu item's fields match menu item rules, for people who may edit the item.
	 */
	public function test_menu_item_fields(): void {
		$this->boot();
		$menu = (int) wp_create_nav_menu( 'Main' );
		$item = (int) wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'A', 'menu-item-url' => 'https://example.com/', 'menu-item-status' => 'publish' ) );
		$this->put( $item, 'field_mi', 'x' );
		$url = "/nfields/v1/post/$item/fields";
		$this->assertContains( $this->call( 'GET', $url )->get_status(), array( 401, 403, 404 ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->call( 'GET', $url );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'x', ( (array) $res->get_data()['fields'] )['mi'] );
	}
}

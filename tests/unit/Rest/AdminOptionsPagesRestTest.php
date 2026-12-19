<?php
/**
 * Tests for the options pages admin routes and the ACF functions on the same registry.
 *
 * @package NF
 */

declare(strict_types=1);

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray

use NF\Admin\OptionsPageRegistry;
use NF\Rest\AdminOptionsPagesController;

/**
 * Options pages REST CRUD.
 */
class AdminOptionsPagesRestTest extends WP_UnitTestCase {

	/**
	 * Registry under test.
	 *
	 * @var OptionsPageRegistry
	 */
	private OptionsPageRegistry $pages;

	/**
	 * Clean state.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( OptionsPageRegistry::OPTION );
		$this->pages = new OptionsPageRegistry();
	}

	/**
	 * Reset the REST server and user.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		delete_option( OptionsPageRegistry::OPTION );
		// The ACF function tests fill the plugin's shared registry: start the next test clean.
		$prop = new ReflectionProperty( NF\Plugin::class, 'optionsPages' );
		$prop->setValue( null, null );
		parent::tear_down();
	}

	/**
	 * A server with the routes, as an administrator.
	 *
	 * @return WP_REST_Server
	 */
	private function server(): WP_REST_Server {
		global $wp_filter;
		foreach ( $wp_filter['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( is_array( $fn ) && $fn[0] instanceof AdminOptionsPagesController ) {
					remove_action( 'rest_api_init', $fn, $priority );
				}
			}
		}
		( new AdminOptionsPagesController( $this->pages ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		return rest_get_server();
	}

	/**
	 * Send a JSON request.
	 *
	 * @param WP_REST_Server      $server Server.
	 * @param string              $method Method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $body   Body.
	 * @return WP_REST_Response
	 */
	private function send( WP_REST_Server $server, string $method, string $route, array $body = array() ): WP_REST_Response {
		$req = new WP_REST_Request( $method, $route );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( (string) wp_json_encode( $body ) );
		return $server->dispatch( $req );
	}

	/**
	 * Only administrators may use the routes.
	 */
	public function test_refuses_non_admins(): void {
		$server = $this->server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->send( $server, 'GET', '/nf/v1/admin/options-pages' )->get_status() );
		$this->assertSame( 403, $this->send( $server, 'POST', '/nf/v1/admin/options-pages', array( 'title' => 'X' ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertContains( $this->send( $server, 'DELETE', '/nf/v1/admin/options-pages/x' )->get_status(), array( 401, 403 ) );
		$this->assertSame( array(), $this->pages->stored() );
	}

	/**
	 * Create, list, update (rename keeps values), duplicate, deactivate and delete.
	 */
	public function test_crud(): void {
		$server = $this->server();
		$res    = $this->send( $server, 'POST', '/nf/v1/admin/options-pages', array( 'title' => 'Theme <b>Settings</b>' ) );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( 'theme-settings', $res->get_data()['slug'] );
		$this->assertSame( 'Theme Settings', $res->get_data()['title'] );
		$this->assertSame( 'manage_options', $res->get_data()['capability'] );
		$this->assertSame( 'private, no-store', $res->get_headers()['Cache-Control'] );

		$list = $this->send( $server, 'GET', '/nf/v1/admin/options-pages' )->get_data();
		$this->assertSame( array( 'theme-settings' ), array_column( $list['pages'], 'slug' ) );
		$this->assertContains( 'options-general.php', array_column( $list['parents'], 'value' ) );
		$this->assertContains( 'theme-settings', array_column( $list['parents'], 'value' ) );

		$res = $this->send( $server, 'PUT', '/nf/v1/admin/options-pages/theme-settings', array( 'title' => 'Site', 'slug' => 'site', 'post_id' => 'my_store' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'site', $res->get_data()['slug'] );
		$this->assertSame( 'my_store', $res->get_data()['post_id'] );
		$this->assertSame( 'manage_options', $res->get_data()['capability'], 'Settings not sent keep their value.' );
		$this->assertSame( array( 'site' ), array_keys( $this->pages->stored() ) );

		$copy = $this->send( $server, 'POST', '/nf/v1/admin/options-pages/site/duplicate' );
		$this->assertSame( 201, $copy->get_status() );
		$this->assertSame( 'site-copy', $copy->get_data()['slug'] );
		$this->assertFalse( $copy->get_data()['active'] );
		$this->assertSame( 'my_store', $copy->get_data()['post_id'] );

		$off = $this->send( $server, 'POST', '/nf/v1/admin/options-pages/site/deactivate' );
		$this->assertFalse( $off->get_data()['active'] );
		$this->assertArrayNotHasKey( 'site', $this->pages->active() );
		$on = $this->send( $server, 'POST', '/nf/v1/admin/options-pages/site/activate' );
		$this->assertTrue( $on->get_data()['active'] );

		$this->assertSame( 200, $this->send( $server, 'DELETE', '/nf/v1/admin/options-pages/site' )->get_status() );
		$this->assertSame( array( 'site-copy' ), array_keys( $this->pages->stored() ) );
		$this->assertSame( 404, $this->send( $server, 'DELETE', '/nf/v1/admin/options-pages/site' )->get_status() );
	}

	/**
	 * Validation errors come back with their status; unknown settings are ignored.
	 */
	public function test_validation_and_clashes(): void {
		$server = $this->server();
		$this->assertSame( 400, $this->send( $server, 'POST', '/nf/v1/admin/options-pages', array( 'title' => '' ) )->get_status() );
		$this->send( $server, 'POST', '/nf/v1/admin/options-pages', array( 'title' => 'A', 'slug' => 'a' ) );
		$this->assertSame( 409, $this->send( $server, 'POST', '/nf/v1/admin/options-pages', array( 'title' => 'B', 'slug' => 'a' ) )->get_status() );
		// The admin menu is not loaded in a REST request: core's pages are still refused.
		$this->assertSame( 409, $this->send( $server, 'POST', '/nf/v1/admin/options-pages', array( 'title' => 'C', 'slug' => 'plugins' ) )->get_status() );
		$this->assertSame( 409, $this->send( $server, 'POST', '/nf/v1/admin/options-pages', array( 'title' => 'D', 'slug' => 'tools' ) )->get_status() );
		$this->assertSame( 400, $this->send( $server, 'POST', '/nf/v1/admin/options-pages', array( 'title' => 'E', 'post_id' => 'bad id!' ) )->get_status() );
		$res = $this->send( $server, 'POST', '/nf/v1/admin/options-pages', array( 'title' => 'F', 'source' => 'code', 'active' => false, 'other' => 'x' ) );
		$this->assertSame( 'db', $res->get_data()['source'] );
		$this->assertTrue( $res->get_data()['active'] );
	}

	/**
	 * Pages added in code are listed read-only and cannot be changed.
	 */
	public function test_code_pages_are_read_only(): void {
		$server = $this->server();
		$this->pages->addCodePage( array( 'page_title' => 'Coded', 'menu_slug' => 'coded' ) );
		$list = $this->send( $server, 'GET', '/nf/v1/admin/options-pages' )->get_data();
		$this->assertTrue( $list['pages'][0]['read_only'] );
		$this->assertSame( 409, $this->send( $server, 'PUT', '/nf/v1/admin/options-pages/coded', array( 'title' => 'X' ) )->get_status() );
		$this->assertSame( 409, $this->send( $server, 'DELETE', '/nf/v1/admin/options-pages/coded' )->get_status() );
		$this->assertSame( 409, $this->send( $server, 'POST', '/nf/v1/admin/options-pages/coded/deactivate' )->get_status() );
		$this->assertSame( 404, $this->send( $server, 'PUT', '/nf/v1/admin/options-pages/none', array( 'title' => 'X' ) )->get_status() );
		$copy = $this->send( $server, 'POST', '/nf/v1/admin/options-pages/coded/duplicate' );
		$this->assertSame( 201, $copy->get_status() );
		$this->assertSame( 'db', $copy->get_data()['source'] );
	}

	/**
	 * `acf_get_options_page()`, `acf_get_options_pages()` and `acf_update_options_page()` on the plugin's registry.
	 */
	public function test_acf_functions(): void {
		$registry = NF\Plugin::optionsPageRegistry();
		acf_add_options_page(
			array(
				'page_title' => 'Site Options',
				'menu_slug'  => 'site-options-x',
			)
		);
		$page = acf_get_options_page( 'site-options-x' );
		$this->assertSame( 'Site Options', $page['page_title'] );
		$this->assertSame( 'site-options-x', $page['menu_slug'] );
		$this->assertFalse( acf_get_options_page( 'missing-page' ) );
		$this->assertArrayHasKey( 'site-options-x', acf_get_options_pages() );

		$updated = acf_update_options_page(
			array(
				'menu_slug'  => 'site-options-x',
				'page_title' => 'Renamed',
			)
		);
		$this->assertSame( 'Renamed', $updated['page_title'] );
		$this->assertSame( 'Renamed', $registry->find( 'site-options-x' )['title'] );
		$this->assertFalse( acf_update_options_page( array( 'menu_slug' => 'missing-page' ) ) );

		$this->assertSame( 'site-options-x', acf_options_page()->get_page( 'site-options-x' )['menu_slug'] );
		$this->assertArrayHasKey( 'site-options-x', acf_options_page()->get_pages() );
	}

	/**
	 * The default page's title, menu and capability can be set, and the validate filter sees code pages.
	 */
	public function test_default_page_setters_and_filter(): void {
		acf_set_options_page_title( 'Global' );
		acf_set_options_page_menu( 'Globals' );
		acf_set_options_page_capability( 'edit_pages' );
		$page = acf_get_options_page( 'acf-options' );
		$this->assertSame( 'Global', $page['page_title'] );
		$this->assertSame( 'Globals', $page['menu_title'] );
		$this->assertSame( 'edit_pages', $page['capability'] );

		$filter = static function ( array $args ): array {
			$args['capability'] = 'manage_options';
			return $args;
		};
		add_filter( 'acf/validate_options_page', $filter );
		$made = acf_add_options_page(
			array(
				'page_title' => 'Filtered',
				'menu_slug'  => 'filtered-x',
				'capability' => 'edit_posts',
			)
		);
		remove_filter( 'acf/validate_options_page', $filter );
		$this->assertSame( 'manage_options', $made['capability'] );
	}
}

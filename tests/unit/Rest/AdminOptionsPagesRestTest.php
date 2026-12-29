<?php
/**
 * Tests for the options pages admin routes and the ACF functions on the same registry.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray

use NFields\Admin\OptionsPageRegistry;
use NFields\Rest\AdminOptionsPagesController;

/**
 * Options pages REST CRUD.
 */
class AdminOptionsPagesRestTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Registry under test.
	 *
	 * @var OptionsPageRegistry
	 */
	private OptionsPageRegistry $pages;

	/**
	 * Collections under test.
	 *
	 * @var NFields\Acf\LocalRegistry
	 */
	private NFields\Acf\LocalRegistry $collections;

	/**
	 * Clean state.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		$this->pages       = new OptionsPageRegistry();
		$this->collections = new NFields\Acf\LocalRegistry();
	}

	/**
	 * Reset the REST server and user.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		$this->reset_definitions();
		// The ACF function tests fill the plugin's shared registry: start the next test clean.
		$prop = new ReflectionProperty( NFields\Plugin::class, 'optionsPages' );
		$prop->setValue( null, null );
		parent::tear_down();
	}

	/**
	 * A server with the routes, as an administrator.
	 *
	 * @return WP_REST_Server
	 */
	private function server(): WP_REST_Server {
		// The plugin's own route answers first: remove it so this test's registries are used.
		foreach ( $GLOBALS['wp_filter']['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AdminOptionsPagesController ) {
					remove_action( 'rest_api_init', $callback['function'], $priority );
				}
			}
		}
		( new AdminOptionsPagesController( $this->pages, $this->collections ) )->register();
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
		$this->assertSame( 403, $this->send( $server, 'GET', '/nfields/v1/admin/options-pages' )->get_status() );
		$this->assertSame( 403, $this->send( $server, 'POST', '/nfields/v1/admin/options-pages', array( 'title' => 'X' ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertContains( $this->send( $server, 'DELETE', '/nfields/v1/admin/options-pages/x' )->get_status(), array( 401, 403 ) );
		$this->assertSame( array(), $this->pages->stored() );
	}

	/**
	 * Create, list, update (rename keeps values), duplicate, deactivate and delete.
	 */
	public function test_crud(): void {
		$server = $this->server();
		$res    = $this->send( $server, 'POST', '/nfields/v1/admin/options-pages', array( 'title' => 'Theme <b>Settings</b>' ) );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( 'theme-settings', $res->get_data()['slug'] );
		$this->assertSame( 'Theme Settings', $res->get_data()['title'] );
		$this->assertSame( 'manage_options', $res->get_data()['capability'] );
		$this->assertSame( 'private, no-store', $res->get_headers()['Cache-Control'] );

		$list = $this->send( $server, 'GET', '/nfields/v1/admin/options-pages' )->get_data();
		$this->assertSame( array( 'theme-settings' ), array_column( $list['pages'], 'slug' ) );
		$this->assertContains( 'options-general.php', array_column( $list['parents'], 'value' ) );
		$this->assertContains( 'theme-settings', array_column( $list['parents'], 'value' ) );

		$res = $this->send( $server, 'PUT', '/nfields/v1/admin/options-pages/theme-settings', array( 'title' => 'Site', 'slug' => 'site', 'post_id' => 'my_store' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'site', $res->get_data()['slug'] );
		$this->assertSame( 'my_store', $res->get_data()['post_id'] );
		$this->assertSame( 'manage_options', $res->get_data()['capability'], 'Settings not sent keep their value.' );
		$this->assertSame( array( 'site' ), array_keys( $this->pages->stored() ) );

		$copy = $this->send( $server, 'POST', '/nfields/v1/admin/options-pages/site/duplicate' );
		$this->assertSame( 201, $copy->get_status() );
		$this->assertSame( 'site-copy', $copy->get_data()['slug'] );
		$this->assertFalse( $copy->get_data()['active'] );
		$this->assertSame( 'my_store', $copy->get_data()['post_id'] );

		$off = $this->send( $server, 'POST', '/nfields/v1/admin/options-pages/site/deactivate' );
		$this->assertFalse( $off->get_data()['active'] );
		$this->assertArrayNotHasKey( 'site', $this->pages->active() );
		$on = $this->send( $server, 'POST', '/nfields/v1/admin/options-pages/site/activate' );
		$this->assertTrue( $on->get_data()['active'] );

		$this->assertSame( 200, $this->send( $server, 'DELETE', '/nfields/v1/admin/options-pages/site' )->get_status() );
		$this->assertSame( array( 'site-copy' ), array_keys( $this->pages->stored() ) );
		$this->assertSame( 404, $this->send( $server, 'DELETE', '/nfields/v1/admin/options-pages/site' )->get_status() );
	}

	/**
	 * Validation errors come back with their status; unknown settings are ignored.
	 */
	public function test_validation_and_clashes(): void {
		$server = $this->server();
		$this->assertSame( 400, $this->send( $server, 'POST', '/nfields/v1/admin/options-pages', array( 'title' => '' ) )->get_status() );
		$this->send( $server, 'POST', '/nfields/v1/admin/options-pages', array( 'title' => 'A', 'slug' => 'a' ) );
		$this->assertSame( 409, $this->send( $server, 'POST', '/nfields/v1/admin/options-pages', array( 'title' => 'B', 'slug' => 'a' ) )->get_status() );
		// The admin menu is not loaded in a REST request: core's pages are still refused.
		$this->assertSame( 409, $this->send( $server, 'POST', '/nfields/v1/admin/options-pages', array( 'title' => 'C', 'slug' => 'plugins' ) )->get_status() );
		$this->assertSame( 409, $this->send( $server, 'POST', '/nfields/v1/admin/options-pages', array( 'title' => 'D', 'slug' => 'tools' ) )->get_status() );
		$this->assertSame( 400, $this->send( $server, 'POST', '/nfields/v1/admin/options-pages', array( 'title' => 'E', 'post_id' => 'bad id!' ) )->get_status() );
		$res = $this->send( $server, 'POST', '/nfields/v1/admin/options-pages', array( 'title' => 'F', 'source' => 'code', 'active' => false, 'other' => 'x' ) );
		$this->assertSame( 'db', $res->get_data()['source'] );
		$this->assertFalse( $res->get_data()['active'], 'A page can be added switched off.' );
		$this->assertArrayNotHasKey( 'other', $res->get_data() );
	}

	/**
	 * Pages added in code are listed read-only and cannot be changed.
	 */
	public function test_code_pages_are_read_only(): void {
		$server = $this->server();
		$this->pages->addCodePage( array( 'page_title' => 'Coded', 'menu_slug' => 'coded' ) );
		$list = $this->send( $server, 'GET', '/nfields/v1/admin/options-pages' )->get_data();
		$this->assertTrue( $list['pages'][0]['read_only'] );
		$this->assertSame( 409, $this->send( $server, 'PUT', '/nfields/v1/admin/options-pages/coded', array( 'title' => 'X' ) )->get_status() );
		$this->assertSame( 409, $this->send( $server, 'DELETE', '/nfields/v1/admin/options-pages/coded' )->get_status() );
		$this->assertSame( 409, $this->send( $server, 'POST', '/nfields/v1/admin/options-pages/coded/deactivate' )->get_status() );
		$this->assertSame( 404, $this->send( $server, 'PUT', '/nfields/v1/admin/options-pages/none', array( 'title' => 'X' ) )->get_status() );
		$copy = $this->send( $server, 'POST', '/nfields/v1/admin/options-pages/coded/duplicate' );
		$this->assertSame( 201, $copy->get_status() );
		$this->assertSame( 'db', $copy->get_data()['source'] );
	}

	/**
	 * `acf_get_options_page()`, `acf_get_options_pages()` and `acf_update_options_page()` on the plugin's registry.
	 */
	public function test_acf_functions(): void {
		$registry = NFields\Plugin::optionsPageRegistry();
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

		$updated = acf_update_options_page( 'site-options-x', array( 'page_title' => 'Renamed' ) );
		$this->assertSame( 'Renamed', $updated['page_title'] );
		$this->assertSame( 'Renamed', $registry->find( 'site-options-x' )['title'] );
		$this->assertFalse( acf_update_options_page( 'missing-page', array( 'page_title' => 'X' ) ) );

		$this->assertSame( 'site-options-x', acf_options_page()->get_page( 'site-options-x' )['menu_slug'] );
		$this->assertArrayHasKey( 'site-options-x', acf_options_page()->get_pages() );
		$this->assertSame( 'upload_files', acf_options_page()->update_page( 'site-options-x', array( 'capability' => 'upload_files' ) )['capability'] );

		$suffix = static fn( array $page, string $slug ): array => array( 'page_title' => $slug . '!' ) + $page;
		add_filter( 'acf/get_options_page', $suffix, 10, 2 );
		$this->assertSame( 'site-options-x!', acf_get_options_pages()['site-options-x']['page_title'] );
		remove_filter( 'acf/get_options_page', $suffix );
	}

	/**
	 * A stored page changed from code is changed for the request only: the saved definition and the admin list keep theirs.
	 */
	public function test_update_from_code_is_not_saved(): void {
		$this->pages->save( array( 'title' => 'Stored', 'slug' => 'stored' ) );
		$this->assertSame( 'Theme', $this->pages->updatePage( 'stored', array( 'page_title' => 'Theme', 'icon_url' => 'dashicons-cart', 'menu_slug' => 'other' ) )['title'] );
		$this->assertSame( 'Theme', $this->pages->find( 'stored' )['title'] );
		$this->assertSame( 'dashicons-cart', $this->pages->find( 'stored' )['icon'] );
		$this->assertSame( 'Stored', $this->pages->stored()['stored']['title'] );
		$this->assertSame( 'Stored', ( new OptionsPageRegistry() )->find( 'stored' )['title'] );
		$list = $this->send( $this->server(), 'GET', '/nfields/v1/admin/options-pages' )->get_data();
		$this->assertSame( 'Stored', $list['pages'][0]['title'] );
		$this->pages->save( array( 'title' => 'Again' ), 'stored' );
		$this->assertSame( 'Again', $this->pages->find( 'stored' )['title'] );
	}

	/**
	 * Sub pages follow a parent whose slug changes.
	 */
	public function test_sub_pages_follow_a_new_slug(): void {
		$this->pages->save( array( 'title' => 'Parent', 'slug' => 'parent' ) );
		$this->pages->save( array( 'title' => 'Child', 'slug' => 'child', 'parent' => 'parent' ) );
		$this->pages->save( array( 'title' => 'Other', 'slug' => 'other', 'parent' => 'options-general.php' ) );
		$this->pages->save( array( 'slug' => 'renamed' ), 'parent' );
		$this->assertSame( 'renamed', $this->pages->find( 'child' )['parent'] );
		$this->assertSame( 'options-general.php', $this->pages->find( 'other' )['parent'] );
	}

	/**
	 * The list names the collections on a page, gives the page's address, and offers what the form and the location rule need.
	 */
	public function test_list_choices_and_collections(): void {
		$this->collections->addGroup(
			array(
				'key'      => 'group_opt',
				'title'    => 'Header',
				'fields'   => array(),
				'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'shop' ) ) ),
			)
		);
		$this->pages->save( array( 'title' => 'Shop', 'slug' => 'shop' ) );
		$this->pages->save( array( 'title' => 'Off', 'slug' => 'off', 'active' => false ) );
		$list  = $this->send( $this->server(), 'GET', '/nfields/v1/admin/options-pages' )->get_data();
		$pages = array_column( $list['pages'], null, 'slug' );
		$this->assertSame( array( 'Header' ), $pages['shop']['collections'] );
		$this->assertSame( array( 'Header' ), $pages['shop']['fixed_rules'], 'Added in code: a new slug does not reach it.' );
		$this->assertStringEndsWith( 'admin.php?page=nfields-options-shop', $pages['shop']['url'] );
		$this->assertSame( array(), $pages['off']['collections'] );
		$this->assertSame( '', $pages['off']['url'] );
		$this->assertContains( 'moderate_comments', $list['capabilities'] );
		$this->assertNotContains( 'level_10', $list['capabilities'] );
		$this->assertSame( array( 'acf-options', 'shop' ), array_column( $list['rule_choices'], 'value' ) );
		$this->assertSame( 'Options (default page)', $list['rule_choices'][0]['label'] );
	}

	/**
	 * Saving a page can switch it off and on; a save without the setting leaves it alone.
	 */
	public function test_update_sets_active(): void {
		$this->pages->save( array( 'title' => 'Shop', 'slug' => 'shop' ) );
		$path = '/nfields/v1/admin/options-pages/shop';
		$page = $this->send( $this->server(), 'PUT', $path, array( 'active' => false ) )->get_data();
		$this->assertFalse( $page['active'] );
		$this->assertSame( '', $page['url'] );
		$this->assertFalse( $this->send( $this->server(), 'PUT', $path, array( 'title' => 'Shop 2' ) )->get_data()['active'] );
		$this->assertTrue( $this->send( $this->server(), 'PUT', $path, array( 'active' => true ) )->get_data()['active'] );
	}

	/**
	 * A page that only a rule names is listed as such, read-only, and cannot be a parent.
	 */
	public function test_unlisted_pages_from_rules(): void {
		$this->collections->addGroup(
			array(
				'key'      => 'group_rule_only',
				'title'    => 'Rule only',
				'fields'   => array(),
				'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'from-rule' ) ), array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'acf-options' ) ) ),
			)
		);
		$list  = $this->send( $this->server(), 'GET', '/nfields/v1/admin/options-pages' )->get_data();
		$pages = array_column( $list['pages'], null, 'slug' );
		$this->assertSame( 'rule', $pages['from-rule']['source'] );
		$this->assertTrue( $pages['from-rule']['read_only'] );
		$this->assertSame( 'From Rule', $pages['from-rule']['title'] );
		$this->assertSame( 'rule', $pages['acf-options']['source'], 'The default page is in the menu too.' );
		$this->assertSame( 'Options', $pages['acf-options']['title'] );
		$this->assertNotContains( 'from-rule', array_column( $list['parents'], 'value' ) );
		$this->assertSame( 404, $this->send( $this->server(), 'PUT', '/nfields/v1/admin/options-pages/from-rule', array( 'title' => 'X' ) )->get_status() );
		// Adding it as a page makes it a stored page.
		$this->pages->save( array( 'title' => 'From Rule', 'slug' => 'from-rule' ) );
		$list = $this->send( $this->server(), 'GET', '/nfields/v1/admin/options-pages' )->get_data();
		$this->assertSame( 'db', array_column( $list['pages'], null, 'slug' )['from-rule']['source'] );
	}

	/**
	 * Parent menus come from the admin menu, plugins' menus included, without counters, separators and options pages.
	 */
	public function test_admin_menus(): void {
		$before          = $GLOBALS['menu'] ?? null;
		$GLOBALS['menu'] = array(
			4  => array( '', 'read', 'separator1', '', 'wp-menu-separator' ),
			25 => array( 'Comments <span class="awaiting-mod">3</span>', 'edit_posts', 'edit-comments.php' ),
			55 => array( 'Shop &amp; more', 'manage_options', 'shop-plugin' ),
			81 => array( 'Mine', 'manage_options', 'nfields-options-mine' ),
		);
		$menus           = NFields\Admin\AdminPage::adminMenus();
		$GLOBALS['menu'] = $before;
		$this->assertSame(
			array(
				array( 'value' => 'edit-comments.php', 'label' => 'Comments' ),
				array( 'value' => 'shop-plugin', 'label' => 'Shop & more' ),
			),
			$menus
		);
	}

	/**
	 * The default page's title, menu and capability can be set, and the validate filter sees code pages.
	 */
	public function test_default_page_setters_and_filter(): void {
		acf_set_options_page_title( 'Nothing yet' );
		$this->assertFalse( acf_get_options_page( 'acf-options' ), 'As in ACF, the setters do not add the page.' );
		acf_add_options_page();
		acf_set_options_page_title( 'Global' );
		$this->assertSame( 'Global', acf_get_options_page( 'acf-options' )['menu_title'] );
		acf_set_options_page_menu( 'Globals' );
		acf_set_options_page_capability( 'edit_pages' );
		$page = acf_get_options_page( 'acf-options' );
		$this->assertSame( 'Global', $page['page_title'] );
		$this->assertSame( 'Globals', $page['menu_title'] );
		$this->assertSame( 'edit_pages', $page['capability'] );

		$seen   = array();
		$filter = static function ( array $args ) use ( &$seen ): array {
			$seen               = $args;
			$args['capability'] = 'manage_options';
			return $args;
		};
		add_filter( 'acf/validate_options_page', $filter );
		$made = acf_add_options_page(
			array(
				'page_title' => 'Filtered',
			)
		);
		remove_filter( 'acf/validate_options_page', $filter );
		$this->assertSame( 'manage_options', $made['capability'] );
		$this->assertSame( 'acf-options-filtered', $seen['menu_slug'] );
		$this->assertSame( 'Filtered', $seen['menu_title'] );
		$this->assertSame( 'edit_posts', $seen['capability'] );
		$this->assertSame( 'options', $seen['post_id'] );

		register_options_page( 'Old name' );
		$this->assertSame( 'acf-options', acf_get_options_page( 'acf-options-old-name' )['parent_slug'] );
	}
}

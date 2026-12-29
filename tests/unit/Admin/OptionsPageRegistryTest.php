<?php
/**
 * Tests for the options page definitions.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

use NFields\Acf\LocalRegistry;
use NFields\Admin\OptionsPageRegistry;
use NFields\Admin\OptionsPages;

/**
 * Options page registry tests.
 */
class OptionsPageRegistryTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Empty the definitions table.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * Clean the stored option.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
	}

	/**
	 * A stored page gets a unique slug made from its title and safe defaults.
	 */
	public function test_save_makes_slug_and_defaults(): void {
		$r = new OptionsPageRegistry();
		$a = $r->save( array( 'title' => 'Theme Settings' ) );
		$b = $r->save( array( 'title' => 'Theme Settings' ) );
		$this->assertSame( 'theme-settings', $a['slug'] );
		$this->assertSame( 'theme-settings-2', $b['slug'] );
		$this->assertSame( 'manage_options', $a['capability'] );
		$this->assertSame( 'Theme Settings', $a['menu_title'] );
		$this->assertSame( 'dashicons-admin-settings', $a['icon'] );
		$this->assertSame( array( 'theme-settings', 'theme-settings-2' ), array_keys( $r->stored() ) );
		$r->save( array( 'title' => '2026' ) );
		$this->assertSame( '2026', $r->find( '2026' )['slug'] );
		$this->assertTrue( $r->delete( '2026' ) );
	}

	/**
	 * The validator refuses bad input and clashes.
	 */
	public function test_validation(): void {
		$r = new OptionsPageRegistry();
		$this->assertSame( 'nfields_options_page_invalid', $r->save( array( 'title' => '  ' ) )->get_error_code() );
		$r->save(
			array(
				'title' => 'Footer',
				'slug'  => 'footer',
			)
		);
		$this->assertSame(
			'nfields_options_page_slug_taken',
			$r->save(
				array(
					'title' => 'Other',
					'slug'  => 'footer',
				)
			)->get_error_code()
		);
		$this->assertSame(
			'nfields_options_page_slug_clash',
			$r->save(
				array(
					'title' => 'Plugins',
					'slug'  => 'plugins',
				)
			)->get_error_code()
		);
		$this->assertSame(
			'nfields_options_page_invalid',
			$r->save(
				array(
					'title'  => 'X',
					'slug'   => 'x',
					'parent' => 'x',
				)
			)->get_error_code()
		);
		$this->assertSame(
			'nfields_options_page_invalid',
			$r->save(
				array(
					'title'   => 'X',
					'slug'    => 'x2',
					'post_id' => 'bad value!',
				)
			)->get_error_code()
		);
		$this->assertSame( 'nfields_options_page_not_found', $r->save( array( 'title' => 'X' ), 'missing' )->get_error_code() );
	}

	/**
	 * Input is sanitised: capability key, icon, position.
	 */
	public function test_input_is_sanitised(): void {
		$r = new OptionsPageRegistry();
		$p = $r->save(
			array(
				'title'      => '<b>Hi</b>',
				'capability' => 'Edit Posts!',
				'icon'       => 'javascript:alert(1)',
				'position'   => '12',
			)
		);
		$this->assertSame( 'Hi', $p['title'] );
		$this->assertSame( 'editposts', $p['capability'] );
		$this->assertSame( 'dashicons-admin-settings', $p['icon'] );
		$this->assertSame( 12, $p['position'] );
	}

	/**
	 * Renaming keeps the values: they stay under the page's value location.
	 */
	public function test_rename_keeps_value_location(): void {
		$r = new OptionsPageRegistry();
		$r->save(
			array(
				'title' => 'Old',
				'slug'  => 'old',
			)
		);
		$new = $r->save(
			array(
				'title' => 'New',
				'slug'  => 'new',
			),
			'old'
		);
		$this->assertSame( array( 'new' ), array_keys( $r->stored() ) );
		$this->assertSame( 'option', OptionsPageRegistry::storageId( $new ) );
		$own = $r->save(
			array(
				'title'   => 'Own',
				'slug'    => 'own',
				'post_id' => '55',
			)
		);
		$this->assertSame( 55, OptionsPageRegistry::storageId( $own ) );
		$renamed = $r->save(
			array(
				'title' => 'Own 2',
				'slug'  => 'own2',
			),
			'own'
		);
		$this->assertSame( 55, OptionsPageRegistry::storageId( $renamed ) );
	}

	/**
	 * Delete removes a stored page only.
	 */
	public function test_delete(): void {
		$r = new OptionsPageRegistry();
		$r->save(
			array(
				'title' => 'A',
				'slug'  => 'a',
			)
		);
		$this->assertTrue( $r->delete( 'a' ) );
		$this->assertFalse( $r->delete( 'a' ) );
		$this->assertNull( $r->find( 'a' ) );
	}

	/**
	 * Code pages are read-only, win over stored pages and add the default parent.
	 */
	public function test_code_pages(): void {
		$r = new OptionsPageRegistry();
		$r->save(
			array(
				'title' => 'Stored',
				'slug'  => 'shared',
			)
		);
		$code = $r->addCodePage(
			array(
				'page_title' => 'Code',
				'menu_slug'  => 'shared',
				'capability' => 'edit_posts',
			)
		);
		$this->assertSame( 'code', $code['source'] );
		$this->assertSame( 'Code', $r->find( 'shared' )['title'] );
		$this->assertSame( 'edit_posts', $r->find( 'shared' )['capability'] );
		$this->assertSame(
			'slug_taken',
			str_replace(
				'nfields_options_page_',
				'',
				$r->save(
					array(
						'title' => 'X',
						'slug'  => 'shared',
					)
				)->get_error_code()
			)
		);

		$sub = $r->addCodePage( array( 'page_title' => 'Sub' ), true );
		$this->assertSame( 'acf-options-sub', $sub['slug'] );
		$this->assertSame( 'acf-options', $sub['parent'] );
		$this->assertNotNull( $r->find( 'option' ) );
		$this->assertSame( 'Options', $r->find( 'option' )['title'] );
	}

	/**
	 * Inactive pages are listed but not active.
	 */
	public function test_inactive_page(): void {
		$r = new OptionsPageRegistry();
		$r->save(
			array(
				'title'  => 'Off',
				'slug'   => 'off',
				'active' => false,
			)
		);
		$this->assertArrayHasKey( 'off', $r->all() );
		$this->assertArrayNotHasKey( 'off', $r->active() );
	}

	/**
	 * Defined pages are known and carry their title; rule-only pages still work.
	 */
	public function test_options_pages_use_definitions(): void {
		$r = new OptionsPageRegistry();
		$r->save(
			array(
				'title'      => 'Banner',
				'slug'       => 'banner',
				'capability' => 'edit_posts',
			)
		);
		$reg = new LocalRegistry();
		$this->assertTrue( OptionsPages::isKnown( $reg, 'banner', $r ) );
		$this->assertFalse( OptionsPages::isKnown( $reg, 'nope', $r ) );
		$this->assertSame( 'Banner', OptionsPages::definition( 'banner', $r )['title'] );
		$this->assertSame( 'manage_options', OptionsPages::definition( 'rule-only', $r )['capability'] );
		$this->assertSame( 'Rule Only', OptionsPages::definition( 'rule-only', $r )['title'] );
	}

	/**
	 * The menu uses title, parent and capability.
	 */
	public function test_menu_registration(): void {
		global $menu, $submenu;
		$old = array( $menu, $submenu );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$r = new OptionsPageRegistry();
		$r->save(
			array(
				'title' => 'Top',
				'slug'  => 'top',
			)
		);
		$r->save(
			array(
				'title'  => 'Child',
				'slug'   => 'child',
				'parent' => 'top',
			)
		);
		$r->save(
			array(
				'title'  => 'Under Settings',
				'slug'   => 'under',
				'parent' => 'options-general.php',
			)
		);
		$r->save(
			array(
				'title'  => 'Third level',
				'slug'   => 'third',
				'parent' => 'child',
			)
		);
		$r->save(
			array(
				'title'  => 'Orphan',
				'slug'   => 'orphan',
				'parent' => 'gone',
			)
		);
		$menu    = array( 80 => array( 'Settings', 'manage_options', 'options-general.php' ) );
		$submenu = array();
		( new OptionsPages( new LocalRegistry(), $r ) )->addPages();
		$tops = array_column( $menu, 2 );
		$this->assertContains( 'nfields-options-top', $tops );
		$this->assertNotContains( 'nfields-options-child', $tops );
		$this->assertContains( 'nfields-options-orphan', $tops );
		// A redirecting page has no entry of its own; a third level page sits next to its parent.
		$this->assertSame( array( 'nfields-options-child', 'nfields-options-third' ), array_values( array_column( $submenu['nfields-options-top'], 2 ) ) );
		$this->assertContains( 'nfields-options-under', array_column( $submenu['options-general.php'], 2 ) );
		list( $menu, $submenu ) = $old;
	}

	/**
	 * Code pages follow ACF: its slugs, older argument names, an empty position, own value locations, first page wins.
	 */
	public function test_code_pages_follow_acf(): void {
		$r = new OptionsPageRegistry();
		$p = $r->addCodePage(
			array(
				'title'    => 'Theme Settings',
				'position' => false,
				'icon_url' => false,
				'post_id'  => 'theme_store',
			)
		);
		$this->assertSame( 'acf-options-theme-settings', $p['slug'] );
		$this->assertNull( $p['position'] );
		$this->assertSame( 'theme_store', OptionsPageRegistry::storageId( $p ) );
		$acf = OptionsPageRegistry::toAcf( $p );
		$this->assertSame( 'acf-options-theme-settings', $acf['menu_slug'] );
		$this->assertSame( 'Theme Settings', $acf['page_title'] );
		$sub = $r->addCodePage(
			array(
				'page_title'  => 'Header',
				'parent_slug' => $acf['menu_slug'],
			)
		);
		$this->assertSame( 'acf-options-theme-settings', $sub['parent'] );
		$this->assertWPError( $r->addCodePage( array( 'page_title' => 'Header' ) ) );
		$this->assertNull( $r->find( 'option' ) );
		$this->assertSame( 'Only Slug', $r->addCodePage( array( 'menu_slug' => 'only-slug' ) )['title'] );
	}

	/**
	 * A page switched off stays out of the menu when a rule names it.
	 */
	public function test_inactive_page_named_by_a_rule(): void {
		$r = new OptionsPageRegistry();
		$r->save(
			array(
				'title'  => 'Off',
				'slug'   => 'off',
				'active' => false,
			)
		);
		$reg = new LocalRegistry();
		$reg->addGroup(
			array(
				'key'      => 'group_off',
				'title'    => 'Off',
				'fields'   => array(),
				'location' => array(
					array(
						array(
							'param'    => 'options_page',
							'operator' => '==',
							'value'    => 'off',
						),
					),
				),
			)
		);
		$this->assertFalse( OptionsPages::isKnown( $reg, 'off', $r ) );
		$on = $r->save(
			array(
				'title'  => 'On',
				'active' => true,
			),
			'off'
		);
		$this->assertSame( array( 'off', 'On', 'On' ), array( $on['slug'], $on['title'], $on['menu_title'] ) );
		$this->assertTrue( OptionsPages::isKnown( $reg, 'off', $r ) );
	}

	/**
	 * A top level page with a sub page redirects to it; an inactive page is unknown and out of the menu.
	 */
	public function test_redirect_and_inactive_pages(): void {
		global $menu, $submenu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$r = new OptionsPageRegistry();
		$r->save(
			array(
				'title' => 'Top',
				'slug'  => 'top',
			)
		);
		$r->save(
			array(
				'title'  => 'Child',
				'slug'   => 'child',
				'parent' => 'top',
			)
		);
		$r->save(
			array(
				'title'  => 'Off',
				'slug'   => 'off',
				'active' => false,
			)
		);
		$reg = new LocalRegistry();
		$reg->addGroup(
			array(
				'key'      => 'group_off',
				'title'    => 'Off',
				'location' => array(
					array(
						array(
							'param'    => 'options_page',
							'operator' => '==',
							'value'    => 'off',
						),
					),
				),
			)
		);
		$this->assertFalse( OptionsPages::isKnown( $reg, 'off', $r ) );
		$menu    = array();
		$submenu = array();
		( new OptionsPages( $reg, $r ) )->addPages();
		$this->assertNotContains( 'nfields-options-off', array_column( $menu, 2 ) );
		$this->assertNotFalse( has_action( 'load-toplevel_page_nfields-options-top' ) );
	}

	/**
	 * Updating a page keeps it deactivated; the proxies return ACF's keys.
	 */
	public function test_update_keeps_active_and_proxy_shape(): void {
		$r = new OptionsPageRegistry();
		$r->save(
			array(
				'title'  => 'Off',
				'slug'   => 'off',
				'active' => false,
			)
		);
		$p = $r->save(
			array(
				'title' => 'Off 2',
				'slug'  => 'off',
			),
			'off'
		);
		$this->assertFalse( $p['active'] );
		$acf = OptionsPageRegistry::toAcf( $p );
		$this->assertSame( 'off', $acf['menu_slug'] );
		$this->assertSame( 'Off 2', $acf['page_title'] );
		$this->assertSame( 'edit_posts', ( new OptionsPageRegistry() )->addCodePage( array( 'page_title' => 'C' ) )['capability'] );
	}

	/**
	 * A page shows one card per active collection, and says so when it has none.
	 */
	public function test_page_markup(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pages       = new OptionsPageRegistry();
		$collections = new NFields\Acf\LocalRegistry();
		$pages->addCodePage(
			array(
				'page_title' => 'Look',
				'menu_slug'  => 'look',
			)
		);
		$render = new ReflectionMethod( NFields\Admin\OptionsPages::class, 'render' );
		$html   = static function () use ( $render, $collections, $pages ): string {
			ob_start();
			$render->invoke( new NFields\Admin\OptionsPages( $collections, $pages ), 'look' );
			return (string) ob_get_clean();
		};
		$this->assertStringContainsString( 'nfields-options-card--empty', $html() );
		$this->assertStringNotContainsString( '<form', $html() );
		foreach ( array(
			'a' => true,
			'b' => true,
			'c' => false,
		) as $key => $active ) {
			$collections->addGroup(
				array(
					'key'      => 'group_' . $key,
					'title'    => 'Collection ' . $key,
					'active'   => $active,
					'fields'   => array(),
					'location' => array(
						array(
							array(
								'param'    => 'options_page',
								'operator' => '==',
								'value'    => 'look',
							),
						),
					),
				)
			);
		}
		$out = $html();
		$this->assertSame( 2, substr_count( $out, 'class="nfields-options-card"' ) );
		$this->assertSame( 2, substr_count( $out, 'nfields-edit-form-mount' ) );
		$this->assertStringNotContainsString( 'Collection c', $out );
		$this->assertStringNotContainsString( 'nfields-options-card--empty', $out );
		$this->assertStringContainsString( 'type="submit"', $out );
	}
}

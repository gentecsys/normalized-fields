<?php
/**
 * Tests for the options page screens.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Acf\LocalRegistry;
use NFields\Admin\OptionsPages;

/**
 * Options page tests.
 */
class OptionsPagesTest extends WP_UnitTestCase {

	/**
	 * Registry with collections on two options pages and one inactive.
	 *
	 * @return LocalRegistry
	 */
	private function registry(): LocalRegistry {
		$r    = new LocalRegistry();
		$rule = static fn( string $value ): array => array(
			array(
				array(
					'param'    => 'options_page',
					'operator' => '==',
					'value'    => $value,
				),
			),
		);
		$r->addGroup(
			array(
				'key'      => 'group_a',
				'title'    => 'General',
				'location' => $rule( 'acf-options' ),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_b',
				'title'    => 'Theme',
				'location' => $rule( 'theme-settings' ),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_c',
				'title'    => 'Off',
				'active'   => false,
				'location' => $rule( 'hidden-page' ),
			)
		);
		return $r;
	}

	/**
	 * Slugs come from active collections only.
	 */
	public function test_slugs(): void {
		$this->assertSame( array( 'acf-options', 'theme-settings' ), OptionsPages::slugs( $this->registry() ) );
	}

	/**
	 * The default page is `option` in routes; unknown slugs are refused.
	 */
	public function test_is_known(): void {
		$r = $this->registry();
		$this->assertTrue( OptionsPages::isKnown( $r, 'option' ) );
		$this->assertTrue( OptionsPages::isKnown( $r, 'theme-settings' ) );
		$this->assertFalse( OptionsPages::isKnown( $r, 'hidden-page' ) );
		$this->assertFalse( OptionsPages::isKnown( $r, 'nope' ) );
	}

	/**
	 * Register adds the menu hook.
	 */
	public function test_register_adds_menu_hook(): void {
		$pages = new OptionsPages( $this->registry() );
		$pages->register();
		$this->assertNotFalse( has_action( 'admin_menu', array( $pages, 'addPages' ) ) );
	}

	/**
	 * The saved notice shows only for a POST with a valid nonce.
	 *
	 * @return void
	 */
	public function test_saved_notice_needs_post_and_nonce(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertFalse( OptionsPages::wasSaved( 'acf-options' ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertFalse( OptionsPages::wasSaved( 'acf-options' ) );
		$_POST['nfields_options_nonce'] = wp_create_nonce( 'nfields_options_saved_acf-options' );
		$this->assertTrue( OptionsPages::wasSaved( 'acf-options' ) );
		$this->assertFalse( OptionsPages::wasSaved( 'other' ) );
		unset( $_POST['nfields_options_nonce'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}
}

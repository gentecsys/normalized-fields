<?php
/**
 * Tests for the capabilities post types with their own capability names grant to roles.
 *
 * @package NF
 */

declare(strict_types=1);

use NF\PostTypes\PostTypeCaps;
use NF\PostTypes\PostTypeRegistry;
use NF\PostTypes\PostTypeValidator;

/**
 * Post type capability grants.
 */
class PostTypeCapsTest extends WP_UnitTestCase {

	/**
	 * Clean the options and the roles.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( array( PostTypeRegistry::OPTION, PostTypeRegistry::COMPILED, PostTypeRegistry::FLUSH, PostTypeCaps::OPTION ) as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Take the grants back.
	 */
	public function tear_down(): void {
		PostTypeCaps::sync( array() );
		parent::tear_down();
	}

	/**
	 * Core capability types need no grants; a custom one does.
	 */
	public function test_custom_detection(): void {
		$this->assertFalse( PostTypeCaps::isCustom( 'post' ) );
		$this->assertFalse( PostTypeCaps::isCustom( 'page' ) );
		$this->assertTrue( PostTypeCaps::isCustom( 'book' ) );
		$this->assertContains( 'edit_books', PostTypeCaps::names( 'book' ) );
		$this->assertContains( 'publish_books', PostTypeCaps::names( 'book' ) );
		$this->assertNotContains( 'edit_book', PostTypeCaps::names( 'book' ) );
	}

	/**
	 * Administrator is always in the list, unknown roles are dropped and "own" uses the key.
	 */
	public function test_validator_roles(): void {
		$base = array(
			'key'              => 'nfbook',
			'singular'         => 'Book',
			'capability_own'   => true,
			'capability_roles' => array( 'editor', 'nonexistent' ),
		);
		$def  = PostTypeValidator::validate( $base, array(), array( 'roles' => static fn(): array => array( 'administrator', 'editor' ) ) );
		$this->assertSame( 'nfbook', $def['capability_type'] );
		$this->assertSame( array( 'administrator', 'editor' ), $def['capability_roles'] );
		$none = PostTypeValidator::validate( array( 'capability_roles' => array() ) + $base );
		$this->assertSame( array( 'administrator' ), $none['capability_roles'] );
	}

	/**
	 * Saving grants the ticked roles, a change takes back, and a delete takes back everything it granted.
	 */
	public function test_grant_change_and_delete(): void {
		$registry = new PostTypeRegistry();
		$def      = $registry->save(
			array(
				'key'              => 'nfbook',
				'singular'         => 'Book',
				'capability_own'   => true,
				'capability_roles' => array( 'editor' ),
			)
		);
		$this->assertIsArray( $def );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'edit_nfbooks' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'edit_nfbooks' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'edit_nfbooks' ) );

		$registry->save( array( 'capability_roles' => array() ), 'nfbook' );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'edit_nfbooks' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'edit_nfbooks' ) );

		$registry->save(
			array(
				'capability_type' => 'post',
				'capability_own'  => false,
			),
			'nfbook'
		);
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'edit_nfbooks' ) );
		$this->assertSame( array(), get_option( PostTypeCaps::OPTION ) );
	}

	/**
	 * A capability a person gave a role by hand is not taken back.
	 */
	public function test_manual_capability_kept(): void {
		get_role( 'author' )->add_cap( 'edit_nfbooks' );
		$registry = new PostTypeRegistry();
		$registry->save(
			array(
				'key'            => 'nfbook',
				'singular'       => 'Book',
				'capability_own' => true,
			)
		);
		$registry->delete( 'nfbook' );
		$this->assertTrue( get_role( 'author' )->has_cap( 'edit_nfbooks' ) );
		get_role( 'author' )->remove_cap( 'edit_nfbooks' );
	}

	/**
	 * A capability type that would produce WordPress's own capabilities is refused and never granted.
	 */
	public function test_core_capability_clash(): void {
		$this->assertTrue( PostTypeCaps::clashes( 'user' ) );
		$this->assertTrue( PostTypeCaps::clashes( 'plugin' ) );
		$this->assertFalse( PostTypeCaps::clashes( 'book' ) );
		$def = PostTypeValidator::validate(
			array(
				'key'            => 'user',
				'singular'       => 'User',
				'capability_own' => true,
			)
		);
		$this->assertArrayHasKey( 'capability_type', $def->get_error_data()['errors'] );
		$this->assertSame( array(), PostTypeCaps::wanted( array( 'x' => array( 'capability_type' => 'plugin' ) ) ) );
	}
}

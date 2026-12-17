<?php
/**
 * Tests for the term and user edit screens.
 *
 * @package NF
 */

declare(strict_types=1);

use NF\Acf\LocalRegistry;
use NF\Admin\ObjectFormScreens;

/**
 * Term and user edit screen tests.
 */
class ObjectFormScreensTest extends WP_UnitTestCase {

	/**
	 * Registry with a collection per location.
	 *
	 * @return LocalRegistry
	 */
	private function registry(): LocalRegistry {
		$r    = new LocalRegistry();
		$rule = static fn( string $param, string $value ): array => array(
			array(
				array(
					'param'    => $param,
					'operator' => '==',
					'value'    => $value,
				),
			),
		);
		$r->addGroup(
			array(
				'key'      => 'group_cat',
				'title'    => 'Category fields',
				'location' => $rule( 'taxonomy', 'category' ),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_user',
				'title'    => 'User fields',
				'location' => $rule( 'user_form', 'edit' ),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_comment',
				'title'    => 'Comment fields',
				'location' => $rule( 'comment', 'comment' ),
			)
		);
		$r->addGroup(
			array(
				'key'      => 'group_off',
				'title'    => 'Inactive',
				'active'   => false,
				'location' => $rule( 'taxonomy', 'category' ),
			)
		);
		return $r;
	}

	/**
	 * Register adds the profile hooks.
	 */
	public function test_register_adds_hooks(): void {
		$screens = new ObjectFormScreens( $this->registry() );
		$screens->register();
		$this->assertNotFalse( has_action( 'show_user_profile', array( $screens, 'renderUser' ) ) );
		$this->assertNotFalse( has_action( 'edit_user_profile', array( $screens, 'renderUser' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $screens, 'enqueue' ) ) );
	}

	/**
	 * The term screen prints a mount for the matching, active collection only.
	 */
	public function test_term_screen_prints_matching_mount(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$term = self::factory()->category->create_and_get();
		ob_start();
		( new ObjectFormScreens( $this->registry() ) )->renderTerm( $term );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-type="term"', $html );
		$this->assertStringContainsString( 'data-id="' . $term->term_id . '"', $html );
		$this->assertStringContainsString( 'data-collection="group_cat"', $html );
		$this->assertStringContainsString( 'Category fields', $html );
		$this->assertStringNotContainsString( 'group_off', $html );
		$this->assertStringNotContainsString( 'group_user', $html );
	}

	/**
	 * Nothing prints without the capability.
	 */
	public function test_term_screen_needs_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$term = self::factory()->category->create_and_get();
		ob_start();
		( new ObjectFormScreens( $this->registry() ) )->renderTerm( $term );
		$this->assertSame( '', (string) ob_get_clean() );
	}

	/**
	 * The profile screen prints the user collection.
	 */
	public function test_user_screen_prints_mount(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new ObjectFormScreens( $this->registry() ) )->renderUser( $user );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-type="user"', $html );
		$this->assertStringContainsString( 'data-collection="group_user"', $html );
		$this->assertStringNotContainsString( 'group_cat', $html );
	}

	/**
	 * User screens carry the edit and all forms with the role.
	 */
	public function test_user_screens_carry_role(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$list = ObjectFormScreens::userScreens( $user );
		$this->assertSame( 'edit', $list[0]['user_form'] );
		$this->assertSame( 'all', $list[1]['user_form'] );
		$this->assertSame( 'author', $list[1]['user_role'] );
	}

	/**
	 * The comment screen prints the comment collection in a meta box.
	 */
	public function test_comment_box_prints_mount(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$comment = self::factory()->comment->create_and_get();
		$screens = new ObjectFormScreens( $this->registry() );
		$screens->register();
		$this->assertNotFalse( has_action( 'add_meta_boxes_comment', array( $screens, 'addCommentBoxes' ) ) );
		global $wp_meta_boxes;
		$screens->addCommentBoxes( $comment );
		$this->assertArrayHasKey( 'nf-comment-group_comment', $wp_meta_boxes['comment']['normal']['default'] );
		$this->assertArrayNotHasKey( 'nf-comment-group_cat', $wp_meta_boxes['comment']['normal']['default'] );
		ob_start();
		$screens->renderCommentBox( $comment, array( 'args' => array( 'collection' => 'group_comment' ) ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-type="comment"', $html );
		$this->assertStringContainsString( 'data-id="' . $comment->comment_ID . '"', $html );
	}
}

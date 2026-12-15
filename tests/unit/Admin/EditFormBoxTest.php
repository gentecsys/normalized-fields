<?php
/**
 * Tests for the edit form meta box.
 *
 * @package NF
 */

declare(strict_types=1);

use NF\Acf\LocalRegistry;
use NF\Admin\EditFormBox;

/**
 * Edit form meta box tests.
 */
class EditFormBoxTest extends WP_UnitTestCase {

	/**
	 * Registry with one collection for pages.
	 *
	 * @param bool $active Whether the collection is active.
	 * @return LocalRegistry
	 */
	private function registry( bool $active = true ): LocalRegistry {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_page',
				'title'    => 'Page',
				'active'   => $active,
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'page',
						),
					),
				),
			)
		);
		return $r;
	}

	/**
	 * Reset the meta box registry and the user.
	 */
	public function tear_down(): void {
		global $wp_meta_boxes;
		$wp_meta_boxes = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Register adds hooks.
	 */
	public function test_register_adds_hooks(): void {
		$box = new EditFormBox( $this->registry() );
		$box->register();
		$this->assertNotFalse( has_action( 'add_meta_boxes', array( $box, 'addBox' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $box, 'enqueue' ) ) );
	}

	/**
	 * A post type with a matching collection gets the box.
	 */
	public function test_adds_box_for_matching_post_type(): void {
		global $wp_meta_boxes;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post = get_post( self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		( new EditFormBox( $this->registry() ) )->addBox( 'page', $post );
		$this->assertArrayHasKey( EditFormBox::BOX_ID, $wp_meta_boxes['page']['normal']['high'] );
	}

	/**
	 * Other post types, inactive collections and users who cannot edit get no box.
	 */
	public function test_no_box_when_nothing_applies(): void {
		global $wp_meta_boxes;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page = get_post( self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		$post = get_post( self::factory()->post->create() );
		( new EditFormBox( $this->registry() ) )->addBox( 'post', $post );
		( new EditFormBox( $this->registry( false ) ) )->addBox( 'page', $page );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		( new EditFormBox( $this->registry() ) )->addBox( 'page', $page );
		$this->assertEmpty( $wp_meta_boxes );
	}

	/**
	 * The generic action also fires for comments; that must not fatal or add a box.
	 */
	public function test_ignores_non_post_objects(): void {
		global $wp_meta_boxes;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$box = new EditFormBox( $this->registry() );
		$box->register();
		$comment = get_comment( self::factory()->comment->create() );
		do_action( 'add_meta_boxes', 'comment', $comment );
		$this->assertEmpty( $wp_meta_boxes );
	}

	/**
	 * The mount point carries the type and the escaped ID.
	 */
	public function test_render_prints_mount_point(): void {
		$post = get_post( self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		ob_start();
		( new EditFormBox( $this->registry() ) )->render( $post );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="nf-edit-form-root"', $html );
		$this->assertStringContainsString( 'data-type="post"', $html );
		$this->assertStringContainsString( 'data-id="' . $post->ID . '"', $html );
	}

	/**
	 * Scripts load only on post edit screens.
	 */
	public function test_enqueue_ignores_other_screens(): void {
		( new EditFormBox( $this->registry() ) )->enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( EditFormBox::HANDLE, 'enqueued' ) );
	}
}

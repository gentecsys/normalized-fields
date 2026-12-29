<?php
/**
 * Tests for the edit form meta box.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Acf\LocalRegistry;
use NFields\Admin\EditFormBox;

/**
 * Edit form meta box tests.
 */
class EditFormBoxTest extends WP_UnitTestCase {

	/**
	 * Registry with one collection for pages.
	 *
	 * @param bool                $active Whether the collection is active.
	 * @param array<string,mixed> $look   Presentation keys.
	 * @return LocalRegistry
	 */
	private function registry( bool $active = true, array $look = array() ): LocalRegistry {
		$r = new LocalRegistry();
		$r->addGroup(
			$look + array(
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
		remove_all_filters( 'use_block_editor_for_post' );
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
		$box = $wp_meta_boxes['page']['normal']['default'][ EditFormBox::boxId( 'group_page' ) ];
		$this->assertSame( 'Page', $box['title'] );
		$this->assertSame( 'group_page', $box['args']['collection'] );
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
		( new EditFormBox( $this->registry() ) )->render(
			$post,
			array(
				'args' => array(
					'collection' => 'group_page',
					'look'       => array( 'label_placement' => 'left' ),
				),
			)
		);
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'class="nfields-edit-form-mount"', $html );
		$this->assertStringContainsString( 'data-collection="group_page"', $html );
		$this->assertStringContainsString( 'data-label="left"', $html );
		$this->assertStringContainsString( 'data-instructions="label"', $html );
		$this->assertStringContainsString( 'data-type="post"', $html );
		$this->assertStringContainsString( 'data-id="' . $post->ID . '"', $html );
	}

	/**
	 * Position picks the context: sidebar, after the title (classic) or the top of the main column (block editor).
	 */
	public function test_position_and_style(): void {
		global $wp_meta_boxes;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page = get_post( self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		$id   = EditFormBox::boxId( 'group_page' );

		( new EditFormBox( $this->registry( true, array( 'position' => 'side' ) ) ) )->addBox( 'page', $page );
		$this->assertArrayHasKey( $id, $wp_meta_boxes['page']['side']['default'] );
		$this->assertSame( array(), apply_filters( 'postbox_classes_page_' . $id, array() ), 'A boxed collection gets no extra classes' );

		$wp_meta_boxes = array();
		( new EditFormBox(
			$this->registry(
				true,
				array(
					'position' => 'side',
					'style'    => 'seamless',
				)
			)
		) )->addBox( 'page', $page );
		$this->assertSame( array( 'nfields-seamless', 'nfields-seamless--side' ), apply_filters( 'postbox_classes_page_' . $id, array() ), 'A seamless sidebar box keeps its spacing' );
		remove_all_filters( 'postbox_classes_page_' . $id );

		$wp_meta_boxes = array();
		add_filter( 'use_block_editor_for_post', '__return_false' );
		( new EditFormBox(
			$this->registry(
				true,
				array(
					'position' => 'acf_after_title',
					'style'    => 'seamless',
				)
			)
		) )->addBox( 'page', $page );
		$this->assertArrayHasKey( $id, $wp_meta_boxes['page'][ EditFormBox::AFTER_TITLE ]['high'] );
		$this->assertContains( 'nfields-seamless', apply_filters( 'postbox_classes_page_' . $id, array() ) );

		$wp_meta_boxes = array();
		remove_all_filters( 'use_block_editor_for_post' );
		add_filter( 'use_block_editor_for_post', '__return_true' );
		( new EditFormBox( $this->registry( true, array( 'position' => 'acf_after_title' ) ) ) )->addBox( 'page', $page );
		$this->assertArrayHasKey( $id, $wp_meta_boxes['page']['normal']['high'] );
	}

	/**
	 * Hidden screen elements become a style rule with known selectors only.
	 */
	public function test_hide_on_screen_styles(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page = get_post( self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		$box  = new EditFormBox( $this->registry( true, array( 'hide_on_screen' => array( 'the_content', 'bogus' ) ) ) );
		$box->addBox( 'page', $page );
		ob_start();
		$box->hideStyles();
		$css = (string) ob_get_clean();
		$this->assertStringContainsString( '#postdivrich', $css );
		$this->assertStringNotContainsString( 'bogus', $css );

		// Selectors with quotes stay valid CSS (a <style> element does not decode entities).
		wp_styles()->remove( 'nfields-hide-on-screen' );
		wp_styles()->done = array(); // A page prints a style once.
		$box              = new EditFormBox( $this->registry( true, array( 'hide_on_screen' => array( 'excerpt' ) ) ) );
		$box->addBox( 'page', $page );
		ob_start();
		$box->hideStyles();
		$css = (string) ob_get_clean();
		$this->assertStringContainsString( 'label[for="postexcerpt-hide"]', $css );
		$this->assertStringNotContainsString( '&quot;', $css );
	}

	/**
	 * Scripts load only on post edit screens.
	 */
	public function test_enqueue_ignores_other_screens(): void {
		( new EditFormBox( $this->registry() ) )->enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( EditFormBox::HANDLE, 'enqueued' ) );
	}

	/**
	 * The AI fill panel is offered only to administrators, with AI on, the post type allowed and a provider connected.
	 */
	public function test_ai_fill_only_when_every_condition_holds(): void {
		$yes = static fn(): bool => true;
		$no  = static fn(): bool => false;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		$this->assertFalse( EditFormBox::aiFill( 'post', $yes ), 'AI off' );
		( new \NFields\Ai\AiSettings() )->update(
			array(
				'enabled'    => '1',
				'post_types' => array( 'post' ),
			)
		);
		$this->assertTrue( EditFormBox::aiFill( 'post', $yes ) );
		$this->assertFalse( EditFormBox::aiFill( 'page', $yes ), 'post type not allowed' );
		$this->assertFalse( EditFormBox::aiFill( 'post', $no ), 'no provider' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( EditFormBox::aiFill( 'post', $yes ), 'not an administrator' );
		wp_set_current_user( 0 );
	}
}

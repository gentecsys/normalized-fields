<?php
/**
 * Tests for the term and user edit screens.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Acf\LocalRegistry;
use NFields\Admin\ObjectFormScreens;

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
	 * A menu's screen carries its ID and each theme location it is assigned to.
	 */
	public function test_menu_screens_carry_id_and_locations(): void {
		$menu_id = (int) wp_create_nav_menu( 'Main' );
		register_nav_menu( 'primary', 'Primary' );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu_id ) );
		$this->assertSame(
			array( array( 'nav_menu' => array( (string) $menu_id, 'location/primary' ) ) ),
			ObjectFormScreens::menuScreens( $menu_id )
		);
		$this->assertSame( array( array( 'nav_menu' => array( '99999' ) ) ), ObjectFormScreens::menuScreens( 99999 ) );
	}

	/**
	 * A menu item's screen carries the menu's ID and theme locations under `nav_menu_item`; an item with no menu takes the hint.
	 */
	public function test_menu_item_screens_and_menu_of_item(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$menu_id = (int) wp_create_nav_menu( 'Items' );
		register_nav_menu( 'secondary', 'Secondary' );
		set_theme_mod( 'nav_menu_locations', array( 'secondary' => $menu_id ) );
		$this->assertSame(
			array( array( 'nav_menu_item' => array( (string) $menu_id, 'location/secondary' ) ) ),
			ObjectFormScreens::menuItemScreens( $menu_id )
		);
		$in_menu = (int) wp_update_nav_menu_item(
			$menu_id,
			0,
			array(
				'menu-item-title'  => 'In menu',
				'menu-item-url'    => 'https://example.com/',
				'menu-item-status' => 'publish',
			)
		);
		$loose   = (int) wp_update_nav_menu_item(
			0,
			0,
			array(
				'menu-item-title'  => 'Loose',
				'menu-item-url'    => 'https://example.com/loose',
				'menu-item-status' => 'draft',
			)
		);
		$this->assertSame( $menu_id, ObjectFormScreens::menuOfItem( $in_menu ) );
		$this->assertSame( 0, ObjectFormScreens::menuOfItem( $loose ) );
		$this->assertSame( $menu_id, ObjectFormScreens::menuOfItem( $loose, $menu_id ) );
		$this->assertSame( 0, ObjectFormScreens::menuOfItem( $loose, 99999 ) );
	}

	/**
	 * The item panel hook prints a mount for each matching collection, inside the item's wrapper.
	 */
	public function test_menu_item_panel_prints_mount(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$menu_id = (int) wp_create_nav_menu( 'Panel' );
		$item_id = (int) wp_update_nav_menu_item(
			$menu_id,
			0,
			array(
				'menu-item-title'  => 'Panel item',
				'menu-item-url'    => 'https://example.com/',
				'menu-item-status' => 'publish',
			)
		);
		$r       = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_item',
				'title'    => 'Item fields',
				'location' => array(
					array(
						array(
							'param'    => 'nav_menu_item',
							'operator' => '==',
							'value'    => (string) $menu_id,
						),
					),
				),
			)
		);
		$screens = new ObjectFormScreens( $r );
		ob_start();
		$screens->renderMenuItem( $item_id );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-type="post"', $html );
		$this->assertStringContainsString( 'data-id="' . $item_id . '"', $html );
		$this->assertStringContainsString( 'data-collection="group_item"', $html );
		$this->assertStringContainsString( 'data-menu="' . $menu_id . '"', $html );
		$this->assertStringContainsString( '<h4>Item fields</h4>', $html );

		$other = (int) wp_create_nav_menu( 'Other' );
		$stray = (int) wp_update_nav_menu_item(
			$other,
			0,
			array(
				'menu-item-title'  => 'Other item',
				'menu-item-url'    => 'https://example.com/o',
				'menu-item-status' => 'publish',
			)
		);
		ob_start();
		$screens->renderMenuItem( $stray );
		$this->assertSame( '', (string) ob_get_clean() );
	}

	/**
	 * The Appearance > Menus screen prints a mount for the selected menu's collections, and none without a menu or on the Manage Locations tab.
	 */
	public function test_menu_screen_prints_mount_for_selected_menu(): void {
		global $nav_menu_selected_id, $locations_screen;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$menu_id = (int) wp_create_nav_menu( 'Footer' );
		$r       = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_menu',
				'title'    => 'Menu fields',
				'location' => array(
					array(
						array(
							'param'    => 'nav_menu',
							'operator' => '==',
							'value'    => (string) $menu_id,
						),
					),
				),
			)
		);
		$screens = new ObjectFormScreens( $r );

		$nav_menu_selected_id = $menu_id;
		ob_start();
		$screens->renderMenu();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-type="term"', $html );
		$this->assertStringContainsString( 'data-id="' . $menu_id . '"', $html );
		$this->assertStringContainsString( 'data-collection="group_menu"', $html );
		$this->assertStringContainsString( 'id="nfields-menu-fields"', $html );

		$locations_screen = true;
		ob_start();
		$screens->renderMenu();
		$this->assertSame( '', (string) ob_get_clean() );
		$locations_screen = false;

		$nav_menu_selected_id = 0;
		ob_start();
		$screens->renderMenu();
		$this->assertSame( '', (string) ob_get_clean() );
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
		$this->assertArrayHasKey( 'nfields-comment-group_comment', $wp_meta_boxes['comment']['normal']['default'] );
		$this->assertArrayNotHasKey( 'nfields-comment-group_cat', $wp_meta_boxes['comment']['normal']['default'] );
		ob_start();
		$screens->renderCommentBox( $comment, array( 'args' => array( 'collection' => 'group_comment' ) ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-type="comment"', $html );
		$this->assertStringContainsString( 'data-id="' . $comment->comment_ID . '"', $html );
	}

	/**
	 * Registry and controller with an Add New User collection; writes land in `$this->written`.
	 *
	 * @return array{0:ObjectFormScreens,1:\NFields\Rest\AdminObjectFormController}
	 */
	private function newUserScreens(): array {
		$r = $this->registry();
		$r->addGroup(
			array(
				'key'      => 'group_add',
				'title'    => 'New user fields',
				'location' => array(
					array(
						array(
							'param'    => 'user_form',
							'operator' => '==',
							'value'    => 'add',
						),
					),
				),
				'fields'   => array(
					array(
						'key'      => 'field_nu',
						'name'     => 'nu',
						'type'     => 'text',
						'required' => 1,
					),
				),
			)
		);
		$this->written = array();
		$write         = function ( string $key, mixed $value, mixed $id ): bool {
			$this->written[ $id . '|' . $key ] = $value;
			return true;
		};
		$controller    = new \NFields\Rest\AdminObjectFormController( $r, new \NFields\Rest\Headers(), null, $write );
		return array( new ObjectFormScreens( $r, $controller ), $controller );
	}

	/**
	 * Values written by the controller.
	 *
	 * @var array<string,mixed>
	 */
	private array $written = array();

	/**
	 * The Add New User screen prints a mount whose `data-id` is `new`, for the add collection only.
	 */
	public function test_add_user_screen_prints_mount(): void {
		list( $screens ) = $this->newUserScreens();
		$screens->register();
		$this->assertNotFalse( has_action( 'user_new_form', array( $screens, 'renderNewUser' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$screens->renderNewUser();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-id="new"', $html );
		$this->assertStringContainsString( 'data-collection="group_add"', $html );
		$this->assertStringNotContainsString( 'group_user', $html );
		ob_start();
		$screens->renderNewUser( 'add-existing-user' );
		$this->assertSame( '', (string) ob_get_clean() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		$screens->renderNewUser();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	/**
	 * The values and errors printed for a refused user.
	 *
	 * @param string $html Screen HTML.
	 * @return array<string,mixed>
	 */
	private function refusedState( string $html ): array {
		$this->assertSame( 1, preg_match( '/id="nfields-refused-values" data-state="([^"]*)"/', $html, $m ) );
		return json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true );
	}

	/**
	 * Posted values are written to the new user; invalid ones add an error and write nothing.
	 */
	public function test_add_user_saves_posted_values(): void {
		list( $screens ) = $this->newUserScreens();
		set_current_screen( 'user-new' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST[ ObjectFormScreens::NEW_VALUES_FIELD ] = wp_json_encode( array( 'field_nu' => 'hello' ) );

		$errors = new WP_Error();
		$screens->checkNewUser( $errors, false );
		$this->assertFalse( $errors->has_errors() );
		$screens->saveNewUser( 77 );
		$this->assertSame( array( 'user_77|field_nu' => 'hello' ), $this->written );

		// WordPress refused the user: the screen prints the typed values again.
		ob_start();
		$screens->renderNewUser();
		$this->assertSame(
			array(
				'values' => array( 'field_nu' => 'hello' ),
				'errors' => array(),
			),
			$this->refusedState( (string) ob_get_clean() )
		);

		// A required field sent empty is refused, with its message.
		$_POST[ ObjectFormScreens::NEW_VALUES_FIELD ] = wp_json_encode( array( 'field_nu' => '' ) );

		$errors = new WP_Error();
		$screens->checkNewUser( $errors, false );
		$this->assertTrue( $errors->has_errors() );
		ob_start();
		$screens->renderNewUser();
		$state = $this->refusedState( (string) ob_get_clean() );
		$this->assertArrayHasKey( 'field_nu', $state['errors'] );

		$this->written                                = array();
		$_POST[ ObjectFormScreens::NEW_VALUES_FIELD ] = wp_json_encode( array( 'field_unknown' => 'x' ) );

		$errors = new WP_Error();
		$screens->checkNewUser( $errors, false );
		$this->assertTrue( $errors->has_errors() );
		$screens->saveNewUser( 78 );
		$this->assertSame( array(), $this->written );
		unset( $_POST[ ObjectFormScreens::NEW_VALUES_FIELD ] );
	}

	/**
	 * Registry and screens with a required field on category terms; writes land in `$this->written`.
	 *
	 * @return ObjectFormScreens
	 */
	private function newTermScreens(): ObjectFormScreens {
		$r = $this->registry();
		$r->addGroup(
			array(
				'key'      => 'group_term_add',
				'title'    => 'Term add fields',
				'location' => array(
					array(
						array(
							'param'    => 'taxonomy',
							'operator' => '==',
							'value'    => 'post_tag',
						),
					),
				),
				'fields'   => array(
					array(
						'key'      => 'field_tt',
						'name'     => 'tt',
						'type'     => 'text',
						'required' => 1,
					),
				),
			)
		);
		$this->written = array();
		$write         = function ( string $key, mixed $value, mixed $id ): bool {
			$this->written[ $id . '|' . $key ] = $value;
			return true;
		};
		$controller    = new \NFields\Rest\AdminObjectFormController( $r, new \NFields\Rest\Headers(), null, $write );
		return new ObjectFormScreens( $r, $controller );
	}

	/**
	 * The Add New Tag form prints a mount with `data-id="new-post_tag"`, only for users who can manage the taxonomy.
	 */
	public function test_add_term_form_prints_mount(): void {
		$screens = $this->newTermScreens();
		set_current_screen( 'edit-tags' );
		$screens->addTermHooks();
		$this->assertNotFalse( has_action( 'post_tag_add_form_fields', array( $screens, 'renderNewTerm' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$screens->renderNewTerm( 'post_tag' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-id="new-post_tag"', $html );
		$this->assertStringContainsString( 'data-collection="group_term_add"', $html );
		$this->assertStringNotContainsString( 'group_cat', $html );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		ob_start();
		$screens->renderNewTerm( 'post_tag' );
		$this->assertSame( '', (string) ob_get_clean() );
	}

	/**
	 * With the NF schema behind, the values still go to the writer, which keeps them in meta, and the list of objects
	 * waiting for a re-sync is left alone.
	 */
	public function test_add_term_saves_while_schema_is_behind(): void {
		$screens = $this->newTermScreens();
		$waiting = array(
			'since'    => 1,
			'objects'  => array( '12' ),
			'overflow' => false,
		);
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION - 1 );
		update_option( \NFields\Install\Upgrader::NEEDS_RESYNC, $waiting, false );
		set_current_screen( 'edit-tags' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['action'] = 'add-tag';

		$_POST[ ObjectFormScreens::NEW_VALUES_FIELD ] = wp_json_encode( array( 'field_tt' => 'hello' ) );
		$screens->saveNewTerm( 57, 57, 'post_tag' );
		unset( $_POST['action'], $_POST[ ObjectFormScreens::NEW_VALUES_FIELD ] );
		$this->assertSame( array( 'term_57|field_tt' => 'hello' ), $this->written );
		$this->assertSame( $waiting, get_option( \NFields\Install\Upgrader::NEEDS_RESYNC ) );
	}

	/**
	 * Posted values are written to the new term; an invalid value refuses the term and writes nothing.
	 */
	public function test_add_term_saves_posted_values(): void {
		$screens = $this->newTermScreens();
		set_current_screen( 'edit-tags' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['action'] = 'add-tag';

		$_POST[ ObjectFormScreens::NEW_VALUES_FIELD ] = wp_json_encode( array( 'field_tt' => 'hello' ) );
		$this->assertSame( 'Name', $screens->checkNewTerm( 'Name', 'post_tag' ) );
		$screens->saveNewTerm( 55, 55, 'post_tag' );
		$this->assertSame( array( 'term_55|field_tt' => 'hello' ), $this->written );

		$this->written                                = array();
		$_POST[ ObjectFormScreens::NEW_VALUES_FIELD ] = wp_json_encode( array( 'field_tt' => '' ) );
		$refused                                      = $screens->checkNewTerm( 'Name', 'post_tag' );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'nfields_field_invalid', $refused->get_error_code() );
		$this->assertStringContainsString( 'Normalized Fields', $refused->get_error_message() );

		// Not the Add New form: nothing is checked or written.
		$_POST['action'] = 'editedtag';
		$this->assertSame( 'Name', $screens->checkNewTerm( 'Name', 'post_tag' ) );
		$screens->saveNewTerm( 56, 56, 'post_tag' );
		$this->assertSame( array(), $this->written );
		unset( $_POST['action'], $_POST[ ObjectFormScreens::NEW_VALUES_FIELD ] );
	}
}

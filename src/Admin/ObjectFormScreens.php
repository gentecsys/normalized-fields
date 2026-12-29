<?php
/**
 * The NF edit form on the term, user profile and comment edit screens.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

use NFields\Acf\LocalRegistry;
use NFields\Rest\AdminObjectFormController;

defined( 'ABSPATH' ) || exit;

/**
 * Prints a mount point per matching collection on the term edit screen and on the profile and edit-user screens, and
 * loads the form script there. The form reads and saves through the `nfields/v1/admin/objects` routes and holds the
 * screen's own submit until the fields are saved, as it does on the post screen.
 */
final class ObjectFormScreens {

	/**
	 * Name of the hidden input that carries the values of a user or term being added.
	 */
	public const NEW_VALUES_FIELD = 'nfields_new_values';

	/**
	 * Values and field errors of a refused new user, so the screen can show them again.
	 *
	 * @var array{values:array<string,mixed>,errors:array<string,string>}|null
	 */
	private ?array $refused = null;

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry                  $registry   Collection registry.
	 * @param AdminObjectFormController|null $controller Validates and writes values for the Add New User screen.
	 */
	public function __construct(
		private readonly LocalRegistry $registry,
		private readonly ?AdminObjectFormController $controller = null
	) {}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'addTermHooks' ) );
		add_action( 'show_user_profile', array( $this, 'renderUser' ) );
		add_action( 'edit_user_profile', array( $this, 'renderUser' ) );
		add_action( 'user_new_form', array( $this, 'renderNewUser' ) );
		add_filter( 'pre_insert_term', array( $this, 'checkNewTerm' ), 10, 2 );
		add_action( 'created_term', array( $this, 'saveNewTerm' ), 10, 3 );
		add_action( 'user_profile_update_errors', array( $this, 'checkNewUser' ), 10, 2 );
		add_action( 'user_register', array( $this, 'saveNewUser' ) );
		add_action( 'add_meta_boxes_comment', array( $this, 'addCommentBoxes' ) );
		add_action( 'admin_footer', array( $this, 'renderMenu' ) ); // `admin_footer-nav-menus.php` runs after the scripts.
		add_action( 'wp_nav_menu_item_custom_fields', array( $this, 'renderMenuItem' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Location params of a menu: its ID and `location/<slug>` for every theme location it is assigned to.
	 *
	 * @param int    $menu_id Menu (nav_menu term) ID.
	 * @param string $param   Location param to carry the values (`nav_menu` or `nav_menu_item`).
	 * @return array<int,array<string,string[]>>
	 */
	public static function menuScreens( int $menu_id, string $param = 'nav_menu' ): array {
		$values = array( (string) $menu_id );
		foreach ( get_nav_menu_locations() as $slug => $assigned ) {
			if ( (int) $assigned === $menu_id ) {
				$values[] = 'location/' . $slug;
			}
		}
		return array( array( $param => $values ) );
	}

	/**
	 * Location params of a menu item: the ID and theme locations of the menu it belongs to.
	 *
	 * @param int $menu_id Menu (nav_menu term) ID, 0 when the item is in no menu.
	 * @return array<int,array<string,string[]>>
	 */
	public static function menuItemScreens( int $menu_id ): array {
		return self::menuScreens( $menu_id, 'nav_menu_item' );
	}

	/**
	 * The menu a menu item belongs to. An item added on the menu screen is not in a menu until the menu is saved, so the
	 * menu being edited (or the one named by core's add-item request) stands in for it.
	 *
	 * @param int $item_id Menu item (post) ID.
	 * @param int $hint    Menu the caller says the item is added to (the form route's `menu` parameter).
	 * @return int Menu ID, 0 when unknown.
	 */
	public static function menuOfItem( int $item_id, int $hint = 0 ): int {
		$ids = wp_get_object_terms( $item_id, 'nav_menu', array( 'fields' => 'ids' ) );
		if ( is_array( $ids ) && isset( $ids[0] ) ) {
			return (int) $ids[0];
		}
		if ( $hint > 0 && current_user_can( 'edit_term', $hint ) && term_exists( $hint, 'nav_menu' ) ) {
			return $hint;
		}
		$menu_id = self::selectedMenu();
		if ( $menu_id < 1 && wp_doing_ajax() && isset( $_POST['menu'] ) && check_ajax_referer( 'add-menu_item', 'menu-settings-column-nonce', false ) ) {
			$posted  = absint( wp_unslash( $_POST['menu'] ) );
			$menu_id = ( $posted > 0 && current_user_can( 'edit_term', $posted ) ) ? $posted : 0;
		}
		return $menu_id;
	}

	/**
	 * Print the mounts of one menu item inside its panel, also for items added without a reload (core runs the same
	 * walker for them).
	 *
	 * @param int|string $item_id Menu item ID.
	 * @return void
	 */
	public function renderMenuItem( $item_id ): void {
		$item_id = absint( $item_id );
		if ( $item_id < 1 || ! current_user_can( 'edit_post', $item_id ) ) {
			return;
		}
		$menu_id = self::menuOfItem( $item_id );
		$screens = self::menuItemScreens( $menu_id );
		if ( array() === $this->collections( $screens ) ) {
			return;
		}
		printf( '<div class="nfields-menu-item-fields" data-menu="%d">', (int) $menu_id );
		$this->mounts( 'post', $item_id, $screens, '', 'h4' );
		echo '</div>';
	}

	/**
	 * The menu being edited on Appearance > Menus, or 0 when none is saved yet or the Manage Locations tab is open (it has
	 * no menu form).
	 *
	 * @return int
	 */
	private static function selectedMenu(): int {
		global $nav_menu_selected_id, $locations_screen;
		if ( ! empty( $locations_screen ) ) {
			return 0;
		}
		$menu_id = absint( $nav_menu_selected_id ?? 0 );
		return ( $menu_id > 0 && term_exists( $menu_id, 'nav_menu' ) && current_user_can( 'edit_term', $menu_id ) ) ? $menu_id : 0;
	}

	/**
	 * Print the menu's mount points on Appearance > Menus, before the footer scripts. Core has no hook inside the menu
	 * form, so the script moves the wrapper above the form's save bar, where saving the menu saves the fields first.
	 * Other screens have no selected menu and print nothing.
	 *
	 * @return void
	 */
	public function renderMenu(): void {
		$menu_id = self::selectedMenu();
		if ( $menu_id < 1 || array() === $this->collections( self::menuScreens( $menu_id ) ) ) {
			return;
		}
		echo '<div id="nfields-menu-fields" class="nfields-menu-fields" hidden>';
		$this->mounts( 'term', $menu_id, self::menuScreens( $menu_id ) );
		echo '</div>';
	}

	/**
	 * Hook the edit-term action of every taxonomy.
	 *
	 * @return void
	 */
	public function addTermHooks(): void {
		foreach ( get_taxonomies() as $taxonomy ) {
			add_action( $taxonomy . '_edit_form', array( $this, 'renderTerm' ) );
			add_action( $taxonomy . '_add_form_fields', array( $this, 'renderNewTerm' ) );
		}
	}

	/**
	 * Print the mount points on the term edit screen.
	 *
	 * @param \WP_Term $term Term being edited.
	 * @return void
	 */
	public function renderTerm( \WP_Term $term ): void {
		if ( ! current_user_can( 'edit_term', $term->term_id ) ) {
			return;
		}
		$this->mounts( 'term', $term->term_id, array( array( 'taxonomy' => $term->taxonomy ) ) );
	}

	/**
	 * Print the mount points on the Add New Category / Tag form. The values travel in a hidden input of that form.
	 *
	 * @param string $taxonomy Taxonomy of the form.
	 * @return void
	 */
	public function renderNewTerm( string $taxonomy ): void {
		$object = get_taxonomy( $taxonomy );
		if ( ! $object instanceof \WP_Taxonomy || ! current_user_can( $object->cap->edit_terms ) ) {
			return;
		}
		$this->mounts( 'term', 0, array( array( 'taxonomy' => $taxonomy ) ), 'new-' . $taxonomy );
	}

	/**
	 * Refuse the new term when a submitted field value is invalid.
	 *
	 * @param string|\WP_Error $term     Term name, or an error from an earlier filter.
	 * @param string           $taxonomy Taxonomy.
	 * @return string|\WP_Error
	 */
	public function checkNewTerm( $term, string $taxonomy ) {
		if ( $term instanceof \WP_Error || ! $this->isAddTermRequest() ) {
			return $term;
		}
		$ok = $this->checkTermValues( $taxonomy );
		if ( $ok instanceof \WP_Error ) {
			$data   = $ok->get_error_data();
			$errors = is_array( $data ) && is_array( $data['errors'] ?? null ) ? $data['errors'] : array();
			$list   = implode( ' ', array_map( 'strval', array_values( $errors ) ) );
			return new \WP_Error(
				'nfields_field_invalid',
				esc_html( trim( __( 'Some Normalized Fields values are invalid.', 'normalized-fields' ) . ' ' . $list ) )
			);
		}
		return $term;
	}

	/**
	 * Save the submitted field values to the term just created.
	 *
	 * @param int    $term_id  New term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function saveNewTerm( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( ! $this->isAddTermRequest() ) {
			return;
		}
		$ok = $this->checkTermValues( $taxonomy );
		if ( is_array( $ok ) && null !== $this->controller ) {
			$this->controller->write( $ok, 'term_' . $term_id );
		}
	}

	/**
	 * Whether this request is the Add New Category / Tag form of the admin (core checked its nonce and capability).
	 *
	 * @return bool
	 */
	private function isAddTermRequest(): bool {
		return is_admin() && null !== $this->controller && isset( $_POST['action'] ) && 'add-tag' === $_POST['action'] && array() !== $this->submittedValues(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Check the posted values against the taxonomy's collections.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<string,mixed>|\WP_Error|null Values to write, the error, or null when nothing can be checked.
	 */
	private function checkTermValues( string $taxonomy ): array|\WP_Error|null {
		$target = null === $this->controller ? null : $this->controller->target( 'term', 'new-' . $taxonomy );
		return null === $target ? null : $this->controller?->check( $target, $this->submittedValues() );
	}

	/**
	 * Print the mount points on the profile and edit-user screens.
	 *
	 * @param \WP_User $user User being edited.
	 * @return void
	 */
	public function renderUser( \WP_User $user ): void {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$this->mounts( 'user', $user->ID, self::userScreens( $user ) );
	}

	/**
	 * Print the mount points on the Add New User screen. The values travel in a hidden input of the create-user form.
	 *
	 * @param string $form Which form fires the action: `add-new-user`, or `add-existing-user` on multisite (skipped).
	 * @return void
	 */
	public function renderNewUser( string $form = 'add-new-user' ): void {
		if ( 'add-new-user' !== $form || ! current_user_can( 'create_users' ) ) {
			return;
		}
		$this->mounts( 'user', 0, self::newUserScreens(), 'new' );
		if ( null !== $this->refused ) {
			// The hex flags leave nothing for esc_attr() to change, so typed entities such as &amp; survive.
			$json = wp_json_encode( $this->refused, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
			printf( '<div hidden id="nfields-refused-values" data-state="%s"></div>', esc_attr( (string) $json ) );
		}
	}

	/**
	 * Refuse the new user when a submitted field value is invalid.
	 *
	 * @param \WP_Error $errors Errors collected by `edit_user()`.
	 * @param bool      $update Whether the user is being updated.
	 * @return void
	 */
	public function checkNewUser( \WP_Error $errors, bool $update ): void {
		if ( $update || null === $this->controller ) {
			return;
		}
		$in = $this->submittedValues();
		if ( array() === $in ) {
			return;
		}
		$target = $this->controller->target( 'user', 'new' );
		$ok     = null === $target ? null : $this->controller->check( $target, $in );
		// Shown again only when the user is refused, here or by WordPress; a created user redirects away.
		$this->refused = array(
			'values' => $in,
			'errors' => array(),
		);
		if ( $ok instanceof \WP_Error ) {
			$data = $ok->get_error_data();

			$this->refused['errors'] = is_array( $data ) && is_array( $data['errors'] ?? null ) ? $data['errors'] : array();
			$errors->add( 'nfields_field_invalid', esc_html__( 'Some Normalized Fields values are invalid. Check the fields and try again.', 'normalized-fields' ) );
		}
	}

	/**
	 * Save the submitted field values to the user just created.
	 *
	 * @param int $user_id New user ID.
	 * @return void
	 */
	public function saveNewUser( int $user_id ): void {
		if ( null === $this->controller || ! is_admin() || ! current_user_can( 'create_users' ) ) {
			return;
		}
		$in = $this->submittedValues();
		if ( array() === $in ) {
			return;
		}
		$target = $this->controller->target( 'user', 'new' );
		$ok     = null === $target ? null : $this->controller->check( $target, $in );
		if ( is_array( $ok ) ) {
			$this->controller->write( $ok, 'user_' . $user_id );
		}
	}

	/**
	 * The field values posted by the Add New User form (the nonce is checked by `user-new.php` before the hooks run).
	 *
	 * @return array<string,mixed>
	 */
	private function submittedValues(): array {
		if ( ! isset( $_POST[ self::NEW_VALUES_FIELD ] ) || ! is_string( $_POST[ self::NEW_VALUES_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return array();
		}
		$decoded = json_decode( wp_unslash( $_POST[ self::NEW_VALUES_FIELD ] ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return ( is_array( $decoded ) && ! array_is_list( $decoded ) ) ? $decoded : array();
	}

	/**
	 * Location params of the Add New User screen.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function newUserScreens(): array {
		return array(
			array( 'user_form' => 'add' ),
			array( 'user_form' => 'all' ),
		);
	}

	/**
	 * Add a meta box per active collection matching comments on the comment edit screen.
	 *
	 * @param \WP_Comment $comment Comment being edited.
	 * @return void
	 */
	public function addCommentBoxes( \WP_Comment $comment ): void {
		if ( ! current_user_can( 'edit_comment', (int) $comment->comment_ID ) ) {
			return;
		}
		foreach ( $this->collections( self::commentScreens() ) as $group ) {
			add_meta_box(
				'nfields-comment-' . sanitize_key( (string) $group['key'] ),
				(string) ( $group['title'] ?? '' ),
				array( $this, 'renderCommentBox' ),
				'comment',
				'normal',
				'default',
				array( 'collection' => (string) $group['key'] )
			);
		}
	}

	/**
	 * Print the mount point inside a comment meta box.
	 *
	 * @param \WP_Comment         $comment Comment being edited.
	 * @param array<string,mixed> $box     Meta box arguments.
	 * @return void
	 */
	public function renderCommentBox( \WP_Comment $comment, array $box ): void {
		printf(
			'<div class="nfields-edit-form-mount" data-type="comment" data-id="%1$s" data-collection="%2$s" data-label="top" data-instructions="label"></div>',
			esc_attr( (string) absint( $comment->comment_ID ) ),
			esc_attr( (string) ( $box['args']['collection'] ?? '' ) )
		);
	}

	/**
	 * Location params of a comment.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function commentScreens(): array {
		return array( array( 'comment' => 'comment' ) );
	}

	/**
	 * Location params of a user: the edit form and every form, for the user's role.
	 *
	 * @param \WP_User $user User.
	 * @return array<int,array<string,string>>
	 */
	public static function userScreens( \WP_User $user ): array {
		$role = (string) ( $user->roles[0] ?? '' );
		return array(
			array(
				'user_form' => 'edit',
				'user_role' => $role,
			),
			array(
				'user_form' => 'all',
				'user_role' => $role,
			),
		);
	}

	/**
	 * Print a titled mount per active collection matching one of the screens.
	 *
	 * @param string                                   $type    Object type (`term` or `user`).
	 * @param int                                      $id      Object ID.
	 * @param array<int,array<string,string|string[]>> $screens Location params.
	 * @param string                                   $id_attr Value of `data-id` when it is not the number (`new`).
	 * @param string                                   $heading Tag of the collection title.
	 * @return void
	 */
	private function mounts( string $type, int $id, array $screens, string $id_attr = '', string $heading = 'h2' ): void {
		foreach ( $this->collections( $screens ) as $group ) {
			printf(
				'<%5$s>%1$s</%5$s><div class="nfields-edit-form-mount" data-type="%2$s" data-id="%3$s" data-collection="%4$s" data-label="top" data-instructions="label"></div>',
				esc_html( (string) ( $group['title'] ?? '' ) ),
				esc_attr( $type ),
				esc_attr( '' !== $id_attr ? $id_attr : (string) absint( $id ) ),
				esc_attr( (string) $group['key'] ),
				tag_escape( $heading )
			);
		}
	}

	/**
	 * Active collections matching any of the screens, each once.
	 *
	 * @param array<int,array<string,string|string[]>> $screens Location params.
	 * @return array<int,array<string,mixed>>
	 */
	private function collections( array $screens ): array {
		$out = array();
		foreach ( $screens as $screen ) {
			foreach ( $this->registry->groups( $screen ) as $group ) {
				if ( ( isset( $group['active'] ) && ! $group['active'] ) || isset( $out[ (string) $group['key'] ] ) ) {
					continue;
				}
				$out[ (string) $group['key'] ] = $group;
			}
		}
		return array_values( $out );
	}

	/**
	 * Load the form script on the term, user and comment edit screens that carry a mount.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue( string $hook ): void {
		if ( ! in_array( $hook, array( 'nav-menus.php', 'term.php', 'profile.php', 'user-edit.php', 'user-new.php', 'edit-tags.php', 'comment.php' ), true ) ) {
			return;
		}
		if ( 'nav-menus.php' === $hook ) {
			$menu_id = self::selectedMenu();
			if ( $menu_id < 1 ) {
				return;
			}
			$screens = array_merge( self::menuScreens( $menu_id ), self::menuItemScreens( $menu_id ) );
		} elseif ( 'comment.php' === $hook ) {
			$screens = self::commentScreens();
		} elseif ( 'user-new.php' === $hook ) {
			$screens = self::newUserScreens();
		} elseif ( 'edit-tags.php' === $hook ) {
			$screens = array( array( 'taxonomy' => isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : 'post_tag' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( 'term.php' === $hook ) {
			$term_id = isset( $_GET['tag_ID'] ) ? absint( wp_unslash( $_GET['tag_ID'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$term    = $term_id > 0 ? get_term( $term_id ) : null;
			if ( ! $term instanceof \WP_Term ) {
				return;
			}
			$screens = array( array( 'taxonomy' => $term->taxonomy ) );
		} else {
			$user_id = 'profile.php' === $hook ? get_current_user_id() : ( isset( $_GET['user_id'] ) ? absint( wp_unslash( $_GET['user_id'] ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$user    = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User ) {
				return;
			}
			$screens = self::userScreens( $user );
		}
		if ( array() === $this->collections( $screens ) ) {
			return;
		}
		EditFormBox::enqueueAssets();
	}
}

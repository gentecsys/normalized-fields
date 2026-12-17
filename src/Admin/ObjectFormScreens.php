<?php
/**
 * The NF edit form on the term, user profile and comment edit screens.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Admin;

use NF\Acf\LocalRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Prints a mount point per matching collection on the term edit screen and on the profile and edit-user screens, and
 * loads the form script there. The form reads and saves through the `nf/v1/admin/objects` routes and holds the
 * screen's own submit until the fields are saved, as it does on the post screen.
 */
final class ObjectFormScreens {

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry $registry Collection registry.
	 */
	public function __construct( private readonly LocalRegistry $registry ) {}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'addTermHooks' ) );
		add_action( 'show_user_profile', array( $this, 'renderUser' ) );
		add_action( 'edit_user_profile', array( $this, 'renderUser' ) );
		add_action( 'add_meta_boxes_comment', array( $this, 'addCommentBoxes' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Hook the edit-term action of every taxonomy.
	 *
	 * @return void
	 */
	public function addTermHooks(): void {
		foreach ( get_taxonomies() as $taxonomy ) {
			add_action( $taxonomy . '_edit_form', array( $this, 'renderTerm' ) );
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
				'nf-comment-' . sanitize_key( (string) $group['key'] ),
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
			'<div class="nf-edit-form-mount" data-type="comment" data-id="%1$s" data-collection="%2$s" data-label="top" data-instructions="label"></div>',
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
	 * @param string                          $type    Object type (`term` or `user`).
	 * @param int                             $id      Object ID.
	 * @param array<int,array<string,string>> $screens Location params.
	 * @return void
	 */
	private function mounts( string $type, int $id, array $screens ): void {
		foreach ( $this->collections( $screens ) as $group ) {
			printf(
				'<h2>%1$s</h2><div class="nf-edit-form-mount" data-type="%2$s" data-id="%3$s" data-collection="%4$s" data-label="top" data-instructions="label"></div>',
				esc_html( (string) ( $group['title'] ?? '' ) ),
				esc_attr( $type ),
				esc_attr( (string) absint( $id ) ),
				esc_attr( (string) $group['key'] )
			);
		}
	}

	/**
	 * Active collections matching any of the screens, each once.
	 *
	 * @param array<int,array<string,string>> $screens Location params.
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
		if ( ! in_array( $hook, array( 'term.php', 'profile.php', 'user-edit.php', 'comment.php' ), true ) ) {
			return;
		}
		if ( 'comment.php' === $hook ) {
			$screens = self::commentScreens();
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

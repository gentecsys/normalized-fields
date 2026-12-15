<?php
/**
 * The NF edit form on the post edit screen: a meta box with the React form's mount point.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Admin;

use NF\Acf\LocalRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Adds one "Fields" meta box to a post type that has a matching collection, and loads the form script there.
 * The form reads and saves through the `nf/v1/admin/objects` routes, so this class does no field work.
 */
final class EditFormBox {

	public const HANDLE = 'nf-edit-form';
	public const BOX_ID = 'nf-edit-form';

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
		add_action( 'add_meta_boxes', array( $this, 'addBox' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the meta box when an active collection matches the post type.
	 *
	 * @param string $post_type Post type (the action also fires for comments and links).
	 * @param mixed  $post      Object being edited; anything but a post is ignored.
	 * @return void
	 */
	public function addBox( string $post_type, mixed $post = null ): void {
		if ( ! $post instanceof \WP_Post || ! $this->hasCollection( $post_type, $post ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		add_meta_box(
			self::BOX_ID,
			__( 'Fields', 'normalized-fields' ),
			array( $this, 'render' ),
			$post_type,
			'normal',
			'high'
		);
	}

	/**
	 * Print the mount point.
	 *
	 * @param \WP_Post $post Post being edited.
	 * @return void
	 */
	public function render( \WP_Post $post ): void {
		echo '<div id="nf-edit-form-root" data-type="post" data-id="' . esc_attr( (string) absint( $post->ID ) ) . '"></div>';
	}

	/**
	 * Load the form script and styles on the post edit screens that carry the box.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( null === $screen || '' === $screen->post_type || ! $this->hasCollection( $screen->post_type ) ) {
			return;
		}
		$dir       = dirname( __DIR__, 2 ) . '/admin/build/';
		$assetFile = $dir . 'edit-form.asset.php';
		if ( ! is_readable( $assetFile ) ) {
			return;
		}
		$asset = require $assetFile;
		$url   = plugins_url( 'admin/build/', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		wp_enqueue_script( self::HANDLE, $url . 'edit-form.js', $asset['dependencies'], (string) $asset['version'], true );
		wp_set_script_translations( self::HANDLE, 'normalized-fields' );
		if ( is_readable( $dir . 'edit-form.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'edit-form.css', array( 'wp-components' ), (string) $asset['version'] );
		}
	}

	/**
	 * Whether an active collection applies to the post type.
	 *
	 * @param string        $post_type Post type.
	 * @param \WP_Post|null $post      Post being edited, for the post and status rules; null matches on type only.
	 * @return bool
	 */
	private function hasCollection( string $post_type, ?\WP_Post $post = null ): bool {
		$screen = array( 'post_type' => $post_type );
		if ( null !== $post ) {
			$screen['post']        = (string) $post->ID;
			$screen['post_status'] = $post->post_status;
		}
		foreach ( $this->registry->groups( $screen ) as $group ) {
			if ( ! isset( $group['active'] ) || $group['active'] ) {
				return true;
			}
		}
		return false;
	}
}

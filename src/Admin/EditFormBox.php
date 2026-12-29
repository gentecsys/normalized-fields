<?php
/**
 * The NF edit form on the post edit screen: a meta box with the React form's mount point.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

use NFields\Acf\LocalRegistry;
use NFields\Collections\Presentation;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a meta box per matching collection, titled by the collection and placed by its presentation settings
 * (after the title, in the main column or in the sidebar; boxed or seamless; ordered by `menu_order`), and loads the
 * form script there. One form drives every box; it reads and saves through the `nfields/v1/admin/objects` routes, so this
 * class does no field work.
 */
final class EditFormBox {

	public const HANDLE = 'nfields-edit-form';
	public const BOX_ID = 'nfields-edit-form';

	/** Meta box context printed right after the title in the classic editor. */
	public const AFTER_TITLE = 'nfields_after_title';

	/**
	 * Hidden screen elements of the collections on this screen (classic editor).
	 *
	 * @var string[]
	 */
	private array $hide = array();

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
		add_action( 'edit_form_after_title', array( $this, 'afterTitle' ) );
		add_action( 'admin_head', array( $this, 'hideStyles' ) );
	}

	/**
	 * Add a box per active collection matching the post, in `menu_order`.
	 *
	 * @param string $post_type Post type (the action also fires for comments and links).
	 * @param mixed  $post      Object being edited; anything but a post is ignored.
	 * @return void
	 */
	public function addBox( string $post_type, mixed $post = null ): void {
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$block = function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post );
		foreach ( Presentation::sort( $this->collections( $post_type, $post ) ) as $group ) {
			$look = Presentation::of( $group );
			$id   = self::boxId( (string) $group['key'] );
			// The block editor shows only its own areas; "after title" becomes the top of the main column there.
			$context = match ( $look['position'] ) {
				'side'            => 'side',
				'acf_after_title' => $block ? 'normal' : self::AFTER_TITLE,
				default           => 'normal',
			};
			add_meta_box(
				$id,
				(string) ( $group['title'] ?? '' ),
				array( $this, 'render' ),
				$post_type,
				$context,
				'acf_after_title' === $look['position'] ? 'high' : 'default',
				array(
					'collection' => (string) $group['key'],
					'look'       => $look,
				)
			);
			if ( 'seamless' === $look['style'] ) {
				// In the sidebar, and in the block editor's main column (a plain white panel), a seamless box keeps
				// its inner spacing, so fields do not touch the edges.
				$extra = match ( true ) {
					'side' === $context => array( 'nfields-seamless', 'nfields-seamless--side' ),
					$block              => array( 'nfields-seamless', 'nfields-seamless--inset' ),
					default             => array( 'nfields-seamless' ),
				};
				add_filter(
					'postbox_classes_' . $post_type . '_' . $id,
					static fn( array $classes ): array => array_merge( $classes, $extra )
				);
			}
			$this->hide = array_values( array_unique( array_merge( $this->hide, $look['hide_on_screen'] ) ) );
		}
	}

	/**
	 * Meta box id of a collection.
	 *
	 * @param string $key Collection key.
	 * @return string
	 */
	public static function boxId( string $key ): string {
		return self::BOX_ID . '-' . sanitize_key( $key );
	}

	/**
	 * Print the boxes placed after the title (classic editor).
	 *
	 * @param \WP_Post $post Post being edited.
	 * @return void
	 */
	public function afterTitle( \WP_Post $post ): void {
		echo '<div id="nfields-after-title" class="nfields-after-title">';
		do_meta_boxes( get_current_screen(), self::AFTER_TITLE, $post );
		echo '</div>';
	}

	/**
	 * Hide the screen elements the collections ask to hide (classic editor; the block editor has no such slots).
	 *
	 * @return void
	 */
	public function hideStyles(): void {
		if ( array() === $this->hide ) {
			return;
		}
		$selectors = array_map( static fn( string $item ): string => Presentation::HIDE[ $item ], $this->hide );
		// Fixed selectors from Presentation::HIDE only.
		wp_register_style( 'nfields-hide-on-screen', false, array(), NFIELDS_VERSION );
		wp_add_inline_style( 'nfields-hide-on-screen', implode( ', ', $selectors ) . ' { display: none !important; }' );
		wp_print_styles( array( 'nfields-hide-on-screen' ) );
	}

	/**
	 * Print a collection's mount point; the form draws the collection's fields into it.
	 *
	 * @param \WP_Post            $post Post being edited.
	 * @param array<string,mixed> $box  Meta box, with the collection key and presentation in `args`.
	 * @return void
	 */
	public function render( \WP_Post $post, array $box = array() ): void {
		$args = (array) ( $box['args'] ?? array() );
		$look = (array) ( $args['look'] ?? array() );
		printf(
			'<div class="nfields-edit-form-mount" data-type="post" data-id="%1$s" data-collection="%2$s" data-label="%3$s" data-instructions="%4$s"></div>',
			esc_attr( (string) absint( $post->ID ) ),
			esc_attr( (string) ( $args['collection'] ?? '' ) ),
			esc_attr( (string) ( $look['label_placement'] ?? 'top' ) ),
			esc_attr( (string) ( $look['instruction_placement'] ?? 'label' ) )
		);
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
		self::enqueueAssets( $screen->post_type );
	}

	/**
	 * Whether the AI fill panel may show on this post type's edit form: the user may use the AI features, they are on,
	 * the post type is allowed and a provider is connected. The route checks all of this again.
	 *
	 * @param string        $post_type Post type being edited.
	 * @param \Closure|null $connected Whether a provider is connected: fn(): bool. Defaults to core's AI client.
	 * @return bool
	 */
	public static function aiFill( string $post_type, ?\Closure $connected = null ): bool {
		if ( ! current_user_can( \NFields\Rest\AdminCollectionsController::CAPABILITY ) ) {
			return false;
		}
		if ( ! ( new \NFields\Ai\FieldGuard( new \NFields\Ai\AiSettings() ) )->allowsPostType( $post_type ) ) {
			return false;
		}
		return null !== $connected ? $connected() : \NFields\Ai\CoreModel::connected();
	}

	/**
	 * Enqueue the form script and styles (shared with the term and user screens).
	 *
	 * @param string|null $post_type Post type on a post edit screen; the AI fill panel is only offered there.
	 * @return void
	 */
	public static function enqueueAssets( ?string $post_type = null ): void {
		$dir       = dirname( __DIR__, 2 ) . '/admin/build/';
		$assetFile = $dir . 'edit-form.asset.php';
		if ( ! is_readable( $assetFile ) ) {
			return;
		}
		$asset = require $assetFile;
		$url   = plugins_url( 'admin/build/', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		wp_enqueue_media();
		wp_enqueue_editor();
		wp_enqueue_script( self::HANDLE, $url . 'edit-form.js', $asset['dependencies'], (string) $asset['version'], true );
		wp_add_inline_script(
			self::HANDLE,
			'window.nfieldsAdmin = window.nfieldsAdmin || {}; window.nfieldsAdmin.site = Object.assign( window.nfieldsAdmin.site || {}, { dateFormats: ' . wp_json_encode( ( new \NFields\Core\PluginSettings() )->effective() ) . ' } ); window.nfieldsAdmin.aiFill = ' . wp_json_encode( null !== $post_type && self::aiFill( $post_type ) ) . ';',
			'before'
		);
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
		return array() !== $this->collections( $post_type, $post );
	}

	/**
	 * Active collections matching the post type (and the post, when given).
	 *
	 * @param string        $post_type Post type.
	 * @param \WP_Post|null $post      Post being edited, for the post and status rules; null matches on type only.
	 * @return array<int,array<string,mixed>>
	 */
	private function collections( string $post_type, ?\WP_Post $post = null ): array {
		$screen = array( 'post_type' => $post_type );
		if ( null !== $post ) {
			$screen['post']        = (string) $post->ID;
			$screen['post_status'] = $post->post_status;
		}
		$out = array();
		foreach ( $this->registry->groups( $screen ) as $group ) {
			if ( ! isset( $group['active'] ) || $group['active'] ) {
				$out[ (string) $group['key'] ] = $group;
			}
		}
		return array_values( $out );
	}
}

<?php
/**
 * Admin shell: the top-level Normalized Fields menu and its React app.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the admin menu page and loads the built script on that page only.
 *
 * The page does no database work on load: the screens fetch their data through nf/v1.
 */
final class AdminPage {

	public const SLUG       = 'nf';
	public const CAPABILITY = 'manage_options';
	public const HANDLE     = 'nf-admin';

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the top-level menu entry.
	 *
	 * @return void
	 */
	public function addMenu(): void {
		add_menu_page(
			__( 'Normalized Fields', 'normalized-fields' ),
			__( 'Normalized Fields', 'normalized-fields' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-database',
			80
		);
	}

	/**
	 * Print the mount point for the app.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		echo '<div class="wrap"><h1 class="screen-reader-text">' . esc_html__( 'Normalized Fields', 'normalized-fields' ) . '</h1><div id="nf-admin-root"></div></div>';
	}

	/**
	 * Load the built script and styles on the NF page.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue( string $hook ): void {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		$dir       = dirname( __DIR__, 2 ) . '/admin/build/';
		$assetFile = $dir . 'index.asset.php';
		if ( ! is_readable( $assetFile ) ) {
			add_action( 'admin_notices', array( $this, 'missingBuildNotice' ) );
			return;
		}
		$asset = require $assetFile;
		$url   = plugins_url( 'admin/build/', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		wp_enqueue_script( self::HANDLE, $url . 'index.js', $asset['dependencies'], (string) $asset['version'], true );
		wp_set_script_translations( self::HANDLE, 'normalized-fields' );
		if ( is_readable( $dir . 'style-index.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'style-index.css', array( 'wp-components' ), (string) $asset['version'] );
		}
		wp_add_inline_script(
			self::HANDLE,
			'window.nfAdmin = ' . wp_json_encode( array( 'restRoot' => esc_url_raw( rest_url( 'nf/v1/' ) ) ) ) . ';',
			'before'
		);
	}

	/**
	 * Tell an administrator the JavaScript build is missing.
	 *
	 * @return void
	 */
	public function missingBuildNotice(): void {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The Normalized Fields admin script is not built. Run npm run build in the plugin folder.', 'normalized-fields' ) . '</p></div>';
	}
}

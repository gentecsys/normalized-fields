<?php
/**
 * Network admin page for pushing definitions to other sites.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a page under Settings in the network admin and loads its script there only. The page does no database work on
 * load; the script fetches everything through `nfields/v1/admin/network-sync`.
 */
final class NetworkSyncPage {

	public const SLUG       = 'nfields-network-sync';
	public const CAPABILITY = 'manage_network';
	public const HANDLE     = 'nfields-network-sync';

	/**
	 * Hook name WordPress gave the page (`settings_page_<slug>`); empty until the menu is added.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Add the hooks. Multisite only; the page is never added on a single site.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'network_admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the page under Settings in the network admin.
	 *
	 * @return void
	 */
	public function addMenu(): void {
		$this->hook = (string) add_submenu_page(
			'settings.php',
			__( 'Normalized Fields network sync', 'normalized-fields' ),
			__( 'NF sync', 'normalized-fields' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Print the heading and the mount point for the script.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		echo '<div class="wrap nfields-wrap"><h1 class="nfields-admin-heading">' . esc_html__( 'Normalized Fields network sync', 'normalized-fields' ) . '</h1>'
			. '<hr class="wp-header-end" /><div id="nfields-network-sync-root"></div></div>';
	}

	/**
	 * Load the built script and styles on this page.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue( string $hook ): void {
		if ( '' === $this->hook || $this->hook !== $hook || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$dir       = dirname( __DIR__, 2 ) . '/admin/build/';
		$assetFile = $dir . 'network-sync.asset.php';
		if ( ! is_readable( $assetFile ) ) {
			add_action( 'network_admin_notices', array( $this, 'missingBuildNotice' ) );
			return;
		}
		$asset = require $assetFile;
		$url   = plugins_url( 'admin/build/', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		wp_enqueue_script( self::HANDLE, $url . 'network-sync.js', $asset['dependencies'], (string) $asset['version'], true );
		// The script calls the REST API of the main site: that is the site the definitions are read from.
		wp_add_inline_script(
			self::HANDLE,
			'window.nfieldsNetworkSync = ' . wp_json_encode(
				array(
					'root'  => esc_url_raw( rest_url() ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				)
			) . ';',
			'before'
		);
		wp_set_script_translations( self::HANDLE, 'normalized-fields' );
		// The admin styles are one shared file, built with the main admin script.
		if ( is_readable( $dir . 'style-index.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'style-index.css', array( 'wp-components' ), (string) $asset['version'] );
		}
	}

	/**
	 * Tell a network administrator the JavaScript build is missing.
	 *
	 * @return void
	 */
	public function missingBuildNotice(): void {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The Normalized Fields admin script is not built. Run npm run build in the plugin folder.', 'normalized-fields' ) . '</p></div>';
	}
}

<?php
/**
 * NF's ACF API loaded before other plugins when ACF is not active (D-07, WP 3.16).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins written for ACF often check `class_exists( 'ACF' )` or `function_exists( 'get_field' )` when their own
 * file is included, and register nothing without it. NF keeps itself first in `active_plugins` (and in the
 * network-active list), and loads its ACF class and function API when its own file is included, so those checks
 * pass with ACF switched off.
 *
 * Never loaded when ACF or SCF is active or network-active (any active plugin whose main file is `acf.php` or
 * `secure-custom-fields.php`), when an `ACF` class already exists (ACF as a must-use plugin), or when
 * `NFIELDS_EARLY_SHIM` is defined false. ACF loaded later (from a theme) finds the class and stays inactive, as it did
 * before: NF already served the ACF API on such sites.
 */
final class EarlyShim {

	/**
	 * Main files of ACF, ACF PRO and SCF, whatever their folder.
	 */
	private const ACF_FILES = array( 'acf.php', 'secure-custom-fields.php' );

	/**
	 * Load the ACF class and API now when nothing else provides them.
	 *
	 * @return bool Whether they were loaded.
	 */
	public static function load(): bool {
		if ( defined( 'NFIELDS_EARLY_SHIM' ) && ! constant( 'NFIELDS_EARLY_SHIM' ) ) {
			return false;
		}
		if ( ! self::shouldLoad( self::activePlugins(), class_exists( 'ACF', false ) ) ) {
			return false;
		}
		require_once dirname( __DIR__ ) . '/functions/acf.php';
		require_once dirname( __DIR__ ) . '/functions/acf-class.php';
		require_once dirname( __DIR__ ) . '/functions/acf-field.php';
		return true;
	}

	/**
	 * Whether to load: no ACF class yet and no ACF or SCF among the active plugins.
	 *
	 * @param string[] $plugins     Active plugin basenames (site and network).
	 * @param bool     $classExists Whether an `ACF` class is already declared.
	 * @return bool
	 */
	public static function shouldLoad( array $plugins, bool $classExists ): bool {
		if ( $classExists ) {
			return false;
		}
		foreach ( $plugins as $plugin ) {
			if ( in_array( basename( (string) $plugin ), self::ACF_FILES, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Keep NF first in the plugin lists from now on, and put it first on sites where it is not yet.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'pre_update_option_active_plugins', array( self::class, 'first' ) );
		add_filter( 'pre_update_site_option_active_sitewide_plugins', array( self::class, 'firstSitewide' ) );
		add_action( 'admin_init', array( self::class, 'repair' ) );
	}

	/**
	 * Filter: NF first in a site's active plugins.
	 *
	 * @param mixed $plugins Basenames.
	 * @return mixed
	 */
	public static function first( mixed $plugins ): mixed {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}
		$me  = self::basename();
		$pos = array_search( $me, $plugins, true );
		if ( false === $pos || 0 === $pos ) {
			return $plugins;
		}
		unset( $plugins[ $pos ] );
		array_unshift( $plugins, $me );
		return array_values( $plugins );
	}

	/**
	 * Filter: NF first among network-active plugins (basename => activation time).
	 *
	 * @param mixed $plugins Network-active plugins.
	 * @return mixed
	 */
	public static function firstSitewide( mixed $plugins ): mixed {
		$me = self::basename();
		if ( ! is_array( $plugins ) || ! isset( $plugins[ $me ] ) || array_key_first( $plugins ) === $me ) {
			return $plugins;
		}
		$time = $plugins[ $me ];
		unset( $plugins[ $me ] );
		return array( $me => $time ) + $plugins;
	}

	/**
	 * In the admin, for a user who manages plugins: move NF first if it is not (sites that activated NF earlier).
	 *
	 * @return void
	 */
	public static function repair(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$plugins = get_option( 'active_plugins', array() );
		if ( is_array( $plugins ) && in_array( self::basename(), $plugins, true ) && self::first( $plugins ) !== $plugins ) {
			update_option( 'active_plugins', $plugins ); // The pre_update filter moves NF first.
		}
	}

	/**
	 * Active plugins of the site and the network.
	 *
	 * @return string[]
	 */
	private static function activePlugins(): array {
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_map( 'strval', $plugins );
	}

	/**
	 * NF's plugin basename.
	 *
	 * @return string
	 */
	private static function basename(): string {
		return plugin_basename( defined( 'NFIELDS_FILE' ) ? (string) constant( 'NFIELDS_FILE' ) : dirname( __DIR__, 2 ) . '/normalized-fields.php' );
	}
}

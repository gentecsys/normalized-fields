<?php
/**
 * Registers the stored post types on `init`.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the compiled arguments (one option) and registers each type before collections load; flushes the rewrite rules once when stale.
 */
final class PostTypeRegistrar {

	/**
	 * Hook the registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'registerTypes' ), 0 );
		add_action( 'init', array( $this, 'flushOnce' ), 99 );
	}

	/**
	 * Register every compiled type that nothing else registered first.
	 *
	 * @return void
	 */
	public function registerTypes(): void {
		foreach ( PostTypeRegistry::compiled() as $key => $args ) {
			$key = (string) $key;
			if ( is_array( $args ) && ! post_type_exists( $key ) ) {
				register_post_type( $key, $args );
			}
		}
	}

	/**
	 * Flush the rewrite rules once, in an admin request, after a URL-affecting change.
	 *
	 * @return void
	 */
	public function flushOnce(): void {
		if ( is_admin() && get_option( PostTypeRegistry::FLUSH ) ) {
			delete_option( PostTypeRegistry::FLUSH );
			flush_rewrite_rules( false );
		}
	}
}

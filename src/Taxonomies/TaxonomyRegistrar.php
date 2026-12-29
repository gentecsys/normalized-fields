<?php
/**
 * Registers the stored taxonomies on `init`, after the NF post types.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Taxonomies;

use NFields\Definitions\CodeRegistrations;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the compiled arguments (one option) and registers each taxonomy; flushes the rewrite rules once when stale.
 */
final class TaxonomyRegistrar {

	/**
	 * Hook the registration. Priority 1 runs after the post types (priority 0), so a taxonomy can attach to them.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'registerTaxonomies' ), 1 );
		add_action( 'init', array( $this, 'registerFallbacks' ), 98 );
		add_action( 'init', array( $this, 'flushOnce' ), 99 );
	}

	/**
	 * Register every compiled taxonomy that nothing else registered first.
	 *
	 * @return void
	 */
	public function registerTaxonomies(): void {
		foreach ( TaxonomyRegistry::compiled() as $key => $entry ) {
			$key = (string) $key;
			if ( ! is_array( $entry ) || ! isset( $entry['args'] ) || ! is_array( $entry['args'] ) || taxonomy_exists( $key ) || CodeRegistrations::marked( 'taxonomies', $key ) ) {
				continue;
			}
			$objects = array_values( array_map( 'strval', (array) ( $entry['object_types'] ?? array() ) ) );
			register_taxonomy( $key, $objects, $entry['args'] );
		}
	}

	/**
	 * Register the taxonomies marked as registered in code that no code registered, so a missing theme file never loses a taxonomy.
	 *
	 * @return void
	 */
	public function registerFallbacks(): void {
		foreach ( TaxonomyRegistry::compiled() as $key => $entry ) {
			$key = (string) $key;
			if ( ! is_array( $entry ) || ! isset( $entry['args'] ) || ! is_array( $entry['args'] ) || ! CodeRegistrations::marked( 'taxonomies', $key ) || taxonomy_exists( $key ) ) {
				continue;
			}
			register_taxonomy( $key, array_values( array_map( 'strval', (array) ( $entry['object_types'] ?? array() ) ) ), $entry['args'] );
			CodeRegistrations::fellBack( 'taxonomies', $key );
		}
	}

	/**
	 * Flush the rewrite rules once, on the next request of any kind, after a URL-affecting change.
	 *
	 * @return void
	 */
	public function flushOnce(): void {
		// Read from the autoloaded options: get_option() on a missing, not autoloaded option costs a query per request.
		$loaded = wp_load_alloptions();
		if ( ! empty( $loaded[ TaxonomyRegistry::FLUSH ] ) ) {
			delete_option( TaxonomyRegistry::FLUSH );
			flush_rewrite_rules( false );
		}
	}
}

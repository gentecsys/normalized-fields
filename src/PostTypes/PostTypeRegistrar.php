<?php
/**
 * Registers the stored post types on `init`.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\PostTypes;

use NFields\Definitions\CodeRegistrations;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the compiled arguments (one option) and registers each type before collections load; flushes the rewrite rules once when stale.
 */
final class PostTypeRegistrar {

	/**
	 * Keys this request registered.
	 *
	 * @var array<string,bool>
	 */
	private static array $ours = array();

	/**
	 * Keys left alone because something else had registered them first.
	 *
	 * @var array<string,bool>
	 */
	private static array $skipped = array();

	/**
	 * Hook the registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'registerTypes' ), 0 );
		add_action( 'init', array( $this, 'registerFallbacks' ), 98 );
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
			if ( ! is_array( $args ) ) {
				continue;
			}
			if ( CodeRegistrations::marked( 'post_types', $key ) ) {
				// Registered by theme code; `registerFallbacks()` steps in when that code is missing.
				continue;
			}
			if ( post_type_exists( $key ) ) {
				self::$skipped[ $key ] = true;
				continue;
			}
			register_post_type( $key, $args );
			self::$ours[ $key ] = true;
		}
	}

	/**
	 * Register the types marked as registered in code that no code registered, so a missing theme file never loses a type.
	 *
	 * @return void
	 */
	public function registerFallbacks(): void {
		foreach ( PostTypeRegistry::compiled() as $key => $args ) {
			$key = (string) $key;
			if ( ! is_array( $args ) || ! CodeRegistrations::marked( 'post_types', $key ) || post_type_exists( $key ) ) {
				continue;
			}
			register_post_type( $key, $args );
			self::$ours[ $key ] = true;
			CodeRegistrations::fellBack( 'post_types', $key );
		}
	}

	/**
	 * Whether a stored type is registered by NF now, and if not, why.
	 *
	 * @param array<string,mixed> $def Stored definition (`key`, `plural`, `active`).
	 * @return array{state:string,cause:string} `nfields`, `code` (another registration won) or `none`; `cause` is a short sentence.
	 */
	public static function state( array $def ): array {
		$key = (string) ( $def['key'] ?? '' );
		if ( empty( $def['active'] ) ) {
			return array(
				'state' => 'none',
				'cause' => __( 'The type is inactive.', 'normalized-fields' ),
			);
		}
		$object = get_post_type_object( $key );
		if ( null === $object ) {
			return array(
				'state' => 'none',
				'cause' => __( 'The type is not registered yet; it is registered on the next page load.', 'normalized-fields' ),
			);
		}
		if ( CodeRegistrations::marked( 'post_types', $key ) ) {
			return isset( self::$ours[ $key ] )
				? array(
					'state' => 'nfields',
					'cause' => __( 'Moved to code, but no theme or plugin code registered it, so Normalized Fields registered it.', 'normalized-fields' ),
				)
				: array(
					'state' => 'code',
					'cause' => __( 'Moved to code: the theme or plugin code registers it.', 'normalized-fields' ),
				);
		}
		if ( isset( self::$skipped[ $key ] ) ) {
			return array(
				'state' => 'code',
				'cause' => __( 'A theme or plugin registered this key first, so its settings are used.', 'normalized-fields' ),
			);
		}
		if ( isset( self::$ours[ $key ] ) && (string) ( $def['plural'] ?? '' ) !== (string) $object->label ) {
			return array(
				'state' => 'code',
				'cause' => __( 'A theme or plugin registered this key again after Normalized Fields, so its settings are used.', 'normalized-fields' ),
			);
		}
		if ( ! isset( self::$ours[ $key ] ) ) {
			return array(
				'state' => 'code',
				'cause' => __( 'This key was registered by something other than Normalized Fields.', 'normalized-fields' ),
			);
		}
		return array(
			'state' => 'nfields',
			'cause' => '',
		);
	}

	/**
	 * Flush the rewrite rules once, on the next request of any kind, after a URL-affecting change.
	 *
	 * @return void
	 */
	public function flushOnce(): void {
		// Any request, not only the admin: a type saved over REST must have working URLs on the next page view.
		// Read from the autoloaded options: get_option() on a missing, not autoloaded option costs a query per request.
		$loaded = wp_load_alloptions();
		if ( ! empty( $loaded[ PostTypeRegistry::FLUSH ] ) ) {
			delete_option( PostTypeRegistry::FLUSH );
			flush_rewrite_rules( false );
		}
	}
}

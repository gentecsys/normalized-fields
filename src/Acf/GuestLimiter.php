<?php
/**
 * Per-address rate limit for anonymous form submissions.
 *
 * @package NF
 */

declare( strict_types=1 );

namespace NFields\Acf;

use NFields\Rest\ClientIp;

/**
 * Counts guest submissions per client address in the object cache or APCu, never in a table or file.
 */
final class GuestLimiter {

	/**
	 * Counter callback, or null for the object cache and APCu.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $counter;

	/**
	 * Constructor.
	 *
	 * @param \Closure|null $counter fn( string $key, int $ttl ): int|null returning the new total, or null when unavailable.
	 */
	public function __construct( ?\Closure $counter = null ) {
		$this->counter = $counter;
	}

	/**
	 * Whether the site has a store for the counters: an external object cache or APCu (or a test counter).
	 *
	 * @return bool
	 */
	public function hasStore(): bool {
		return null !== $this->counter || self::available();
	}

	/**
	 * Whether an external object cache or APCu is available for the counters.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) || self::apcu();
	}

	/**
	 * Whether APCu is loaded and enabled.
	 *
	 * @return bool
	 */
	private static function apcu(): bool {
		return function_exists( 'apcu_inc' ) && function_exists( 'apcu_add' ) && filter_var( ini_get( 'apc.enabled' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Count one submission for an address.
	 *
	 * @param string $ip Client address.
	 * @return bool False over the limit, or when there is no counter store (the guest write is refused).
	 */
	public function allow( string $ip ): bool {
		$packed = inet_pton( ClientIp::unmap( $ip ) );
		if ( false === $packed ) {
			return false;
		}
		$limits = apply_filters(
			'nfields/acf_form/guest_limit', // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			array(
				'max'    => 5,
				'window' => 600,
			)
		);
		$max    = max( 1, (int) ( $limits['max'] ?? 5 ) );
		$window = max( 1, (int) ( $limits['window'] ?? 600 ) );
		$total  = $this->increment( 'nfields_guest_form_' . md5( $packed ), $window );
		return null !== $total && $total <= $max;
	}

	/**
	 * Increase a counter.
	 *
	 * @param string $key Counter key.
	 * @param int    $ttl Lifetime in seconds.
	 * @return int|null New total, or null without a counter store.
	 */
	private function increment( string $key, int $ttl ): ?int {
		if ( null !== $this->counter ) {
			return ( $this->counter )( $key, $ttl );
		}
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'nfields_guest_form', $ttl );
			$total = wp_cache_incr( $key, 1, 'nfields_guest_form' );
			return is_int( $total ) ? $total : null;
		}
		if ( self::apcu() ) {
			apcu_add( $key, 0, $ttl );
			$total = apcu_inc( $key );
			return is_int( $total ) ? $total : null;
		}
		return null;
	}
}

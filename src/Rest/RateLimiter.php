<?php
/**
 * Per-prefix cold-cost budgets (contracts/rest.md, "Per-prefix limits").
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Counters live in an external object cache or APCu only. Without either, nothing is limited and nothing is stored.
 */
final class RateLimiter {

	/**
	 * Counter callback.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $counter;

	/**
	 * Constructor.
	 *
	 * @param \Closure|null $counter fn( string $key, int $cost, int $ttl ): int|null returning the new total, or null when unavailable. Null uses the object cache or APCu.
	 */
	public function __construct( ?\Closure $counter = null ) {
		$this->counter = $counter;
	}

	/**
	 * Charge a cold cost against the tight and loose prefix of an address.
	 *
	 * @param string $ip   Client address.
	 * @param int    $cost Cold cost.
	 * @return bool False when a budget is exceeded.
	 */
	public function charge( string $ip, int $cost ): bool {
		$packed = inet_pton( ClientIp::unmap( $ip ) );
		if ( false === $packed ) {
			return true;
		}
		$defaults = array(
			'tight'  => 30,
			'loose'  => 120,
			'window' => 60,
		);
		$budget   = apply_filters( 'nfields/rest/cost_budget', $defaults ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$budget   = is_array( $budget ) ? $budget : array();
		$tight    = max( 1, (int) ( $budget['tight'] ?? 30 ) );
		$loose    = max( 1, (int) ( $budget['loose'] ?? 120 ) );
		$window   = max( 1, (int) ( $budget['window'] ?? 60 ) );

		if ( 16 === strlen( $packed ) ) {
			$first  = max( 1, min( 128, (int) apply_filters( 'nfields/rest/ipv6_prefix', 64 ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$bits   = array( $first, min( 48, $first ) );
			$family = 6;
		} else {
			$bits   = array( 32, 24 );
			$family = 4;
		}
		$slot = (int) floor( time() / $window );
		foreach ( array( $tight, $loose ) as $i => $limit ) {
			if ( $i > 0 && $bits[1] === $bits[0] ) {
				break; // Same prefix: charge once, against the tight budget.
			}
			$key   = 'nfields_rl_' . $family . '_' . $bits[ $i ] . '_' . md5( ClientIp::masked( $packed, $bits[ $i ] ) ) . '_' . $slot;
			$total = $this->increment( $key, max( 1, $cost ), $window * 2 );
			if ( null !== $total && $total > $limit ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Add to a counter.
	 *
	 * @param string $key  Counter key.
	 * @param int    $cost Amount.
	 * @param int    $ttl  Lifetime in seconds.
	 * @return int|null New total, or null without a counter store.
	 */
	private function increment( string $key, int $cost, int $ttl ): ?int {
		if ( null !== $this->counter ) {
			return ( $this->counter )( $key, $cost, $ttl );
		}
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'nfields_rest_limit', $ttl );
			$total = wp_cache_incr( $key, $cost, 'nfields_rest_limit' );
			return is_int( $total ) ? $total : null;
		}
		if ( function_exists( 'apcu_inc' ) && function_exists( 'apcu_add' ) && filter_var( ini_get( 'apc.enabled' ), FILTER_VALIDATE_BOOLEAN ) ) {
			apcu_add( $key, 0, $ttl );
			$total = apcu_inc( $key, $cost );
			return is_int( $total ) ? $total : null;
		}
		return null;
	}
}

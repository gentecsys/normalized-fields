<?php
/**
 * Breaker state in the object cache.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the breaker in the WordPress object cache (global group, so all sites of a network share one breaker: they
 * share one database). Without a persistent object cache it only lasts for the request; the breaker then still stops
 * repeated attempts within that request.
 */
final class CacheBreakerStore implements BreakerStoreInterface {

	/**
	 * Cache group.
	 */
	public const GROUP = 'nfields_backend';

	/**
	 * Cache key.
	 */
	private const KEY = 'pgsql_breaker';

	/**
	 * Read.
	 *
	 * @return array{failures:int,first:int,opened:int,probing:int}
	 */
	public function load(): array {
		$raw = wp_cache_get( self::KEY, self::GROUP );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'failures' => (int) ( $raw['failures'] ?? 0 ),
			'first'    => (int) ( $raw['first'] ?? 0 ),
			'opened'   => (int) ( $raw['opened'] ?? 0 ),
			'probing'  => (int) ( $raw['probing'] ?? 0 ),
		);
	}

	/**
	 * Write.
	 *
	 * @param array{failures:int,first:int,opened:int,probing:int} $state State.
	 * @param int                                                  $ttl   Seconds to keep it.
	 * @return void
	 */
	public function save( array $state, int $ttl ): void {
		wp_cache_set( self::KEY, $state, self::GROUP, $ttl );
	}
}

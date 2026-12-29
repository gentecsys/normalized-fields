<?php
/**
 * Where the circuit breaker keeps its counters.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * Shared state for the breaker. Implementations use an object cache or APCu, never a table or a file.
 */
interface BreakerStoreInterface {

	/**
	 * Read the state.
	 *
	 * @return array{failures:int,first:int,opened:int,probing:int} Zeros when nothing is stored.
	 */
	public function load(): array;

	/**
	 * Store the state.
	 *
	 * @param array{failures:int,first:int,opened:int,probing:int} $state State.
	 * @param int                                                  $ttl   Seconds to keep it.
	 * @return void
	 */
	public function save( array $state, int $ttl ): void;
}

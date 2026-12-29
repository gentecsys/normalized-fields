<?php
/**
 * Per-request breaker state.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend\Pgsql;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the state in memory for one request. Used when no shared cache is available, and in tests.
 */
final class ArrayBreakerStore implements BreakerStoreInterface {

	/**
	 * State.
	 *
	 * @var array{failures:int,first:int,opened:int,probing:int}
	 */
	private array $state = array(
		'failures' => 0,
		'first'    => 0,
		'opened'   => 0,
		'probing'  => 0,
	);

	/**
	 * Read.
	 *
	 * @return array{failures:int,first:int,opened:int,probing:int}
	 */
	public function load(): array {
		return $this->state;
	}

	/**
	 * Write.
	 *
	 * @param array{failures:int,first:int,opened:int,probing:int} $state State.
	 * @param int                                                  $ttl   Ignored.
	 * @return void
	 */
	public function save( array $state, int $ttl ): void {
		unset( $ttl );
		$this->state = $state;
	}
}

<?php
/**
 * Circuit breaker for the PostgreSQL connection.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Backend\Pgsql;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Closed: calls go through, failures are counted in a window. After `threshold` failures within `window` seconds it
 * opens and refuses calls for `cooldown` seconds, so a database that is down costs nothing per request. After the
 * cooldown one caller at a time is let through as a probe (half-open); a success closes it, a failure re-opens it.
 */
final class CircuitBreaker {

	/**
	 * Clock, in seconds.
	 *
	 * @var Closure
	 */
	private Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param BreakerStoreInterface $store     State store.
	 * @param int                   $threshold Failures that open the breaker.
	 * @param int                   $window    Seconds in which the failures must fall.
	 * @param int                   $cooldown  Seconds the breaker stays open.
	 * @param Closure|null          $clock     Returns the time in seconds; null for time().
	 */
	public function __construct(
		private readonly BreakerStoreInterface $store,
		private readonly int $threshold = 3,
		private readonly int $window = 30,
		private readonly int $cooldown = 10,
		?Closure $clock = null
	) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Whether a call may go to the database now. A true answer after the cooldown claims the probe.
	 *
	 * @return bool
	 */
	public function allow(): bool {
		$state = $this->store->load();
		$now   = ( $this->clock )();
		if ( 0 === $state['opened'] ) {
			return true;
		}
		if ( $now < $state['opened'] + $this->cooldown ) {
			return false;
		}
		// Half-open: one probe at a time; a probe that never reported back expires after the cooldown.
		if ( 0 !== $state['probing'] && $now < $state['probing'] + $this->cooldown ) {
			return false;
		}
		$state['probing'] = $now;
		$this->store->save( $state, $this->ttl() );
		return true;
	}

	/**
	 * A call worked: close the breaker.
	 *
	 * @return void
	 */
	public function recordSuccess(): void {
		$state = $this->store->load();
		if ( 0 === $state['failures'] && 0 === $state['opened'] ) {
			return;
		}
		$this->store->save(
			array(
				'failures' => 0,
				'first'    => 0,
				'opened'   => 0,
				'probing'  => 0,
			),
			$this->ttl()
		);
	}

	/**
	 * A call failed because the database is unreachable or too slow.
	 *
	 * @return void
	 */
	public function recordFailure(): void {
		$state = $this->store->load();
		$now   = ( $this->clock )();
		if ( 0 !== $state['opened'] ) {
			// A failed probe re-opens it for a fresh cooldown.
			$state['opened']  = $now;
			$state['probing'] = 0;
		} else {
			if ( 0 === $state['first'] || $now - $state['first'] > $this->window ) {
				$state['first']    = $now;
				$state['failures'] = 0;
			}
			++$state['failures'];
			if ( $state['failures'] >= $this->threshold ) {
				$state['opened']  = $now;
				$state['probing'] = 0;
			}
		}
		$this->store->save( $state, $this->ttl() );
	}

	/**
	 * Whether the breaker is open right now (cooldown not over).
	 *
	 * @return bool
	 */
	public function isOpen(): bool {
		$state = $this->store->load();
		return 0 !== $state['opened'];
	}

	/**
	 * Breaker state for the status screen.
	 *
	 * @return array{open:bool,failures:int,retry_in:int} Seconds until the next probe (0 when closed or due).
	 */
	public function status(): array {
		$state = $this->store->load();
		$now   = ( $this->clock )();
		return array(
			'open'     => 0 !== $state['opened'],
			'failures' => $state['failures'],
			'retry_in' => 0 === $state['opened'] ? 0 : max( 0, $state['opened'] + $this->cooldown - $now ),
		);
	}

	/**
	 * How long to keep the state.
	 *
	 * @return int
	 */
	private function ttl(): int {
		return max( $this->window, $this->cooldown ) * 4;
	}
}

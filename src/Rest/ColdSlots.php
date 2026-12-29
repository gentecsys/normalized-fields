<?php
/**
 * Cold-query slots (contracts/rest.md, "Anonymous access and load control").
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * A small fixed number of named non-blocking locks per kind of cold work. No table, option or transient is written.
 */
final class ColdSlots {

	public const COUNT = 'count';
	public const LIST  = 'list';

	/**
	 * Lock callback.
	 *
	 * @var \Closure
	 */
	private \Closure $lock;

	/**
	 * Unlock callback.
	 *
	 * @var \Closure
	 */
	private \Closure $unlock;

	/**
	 * Constructor.
	 *
	 * @param \Closure|null $lock   fn( string $name ): bool; defaults to the backend lock.
	 * @param \Closure|null $unlock fn( string $name ): void; defaults to the backend unlock.
	 */
	public function __construct( ?\Closure $lock = null, ?\Closure $unlock = null ) {
		$this->lock   = $lock ?? static fn( string $name ): bool => nfields_db()->tryLock( $name );
		$this->unlock = $unlock ?? static function ( string $name ): void {
			nfields_db()->unlock( $name );
		};
	}

	/**
	 * Number of slots for a kind (filter `nfields/rest/cold_slots`: 2 count, 4 list).
	 *
	 * @param string $kind Slot kind.
	 * @return int
	 */
	public function size( string $kind ): int {
		$default = array(
			self::COUNT => 2,
			self::LIST  => 4,
		);
		$slots   = apply_filters( 'nfields/rest/cold_slots', $default ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$value   = is_array( $slots ) && isset( $slots[ $kind ] ) ? (int) $slots[ $kind ] : $default[ $kind ];
		return max( 0, $value );
	}

	/**
	 * How many slots one client may use (filter `nfields/rest/slot_share`): half of them, at least one.
	 *
	 * @param string $kind Slot kind.
	 * @return int
	 */
	public function share( string $kind ): int {
		$size  = $this->size( $kind );
		$share = (int) apply_filters( 'nfields/rest/slot_share', max( 1, intdiv( $size, 2 ) ), $kind ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return min( $size, max( 1, $share ) );
	}

	/**
	 * Take a free slot without waiting.
	 *
	 * With a client key the client only tries its own window of slots (a start taken from the key, wrapping), so one client
	 * cannot hold every slot. This needs no shared counter.
	 *
	 * @param string      $kind   Slot kind.
	 * @param string|null $client Client key (address); null tries every slot.
	 * @return string|null The held lock name, or null when every usable slot is busy.
	 */
	public function take( string $kind, ?string $client = null ): ?string {
		$n     = $this->size( $kind );
		$count = null === $client || '' === $client ? $n : $this->share( $kind );
		$start = null === $client || '' === $client || $n < 1 ? 0 : (int) ( hexdec( substr( md5( $client ), 0, 6 ) ) % $n );
		for ( $j = 0; $j < $count; $j++ ) {
			$i    = ( $start + $j ) % $n;
			$name = 'rest_' . $kind . '_' . $i;
			if ( ( $this->lock )( $name ) ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Release a held slot.
	 *
	 * @param string $name Name returned by take().
	 * @return void
	 */
	public function release( string $name ): void {
		( $this->unlock )( $name );
	}
}

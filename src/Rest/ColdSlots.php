<?php
/**
 * Cold-query slots (contracts/rest.md, "Anonymous access and load control").
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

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
		$this->lock   = $lock ?? static fn( string $name ): bool => nf_db()->tryLock( $name );
		$this->unlock = $unlock ?? static function ( string $name ): void {
			nf_db()->unlock( $name );
		};
	}

	/**
	 * Number of slots for a kind (filter `nf/rest/cold_slots`: 2 count, 4 list).
	 *
	 * @param string $kind Slot kind.
	 * @return int
	 */
	public function size( string $kind ): int {
		$default = array(
			self::COUNT => 2,
			self::LIST  => 4,
		);
		$slots   = apply_filters( 'nf/rest/cold_slots', $default ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$value   = is_array( $slots ) && isset( $slots[ $kind ] ) ? (int) $slots[ $kind ] : $default[ $kind ];
		return max( 0, $value );
	}

	/**
	 * Take a free slot without waiting.
	 *
	 * @param string $kind Slot kind.
	 * @return string|null The held lock name, or null when every slot is busy.
	 */
	public function take( string $kind ): ?string {
		for ( $i = 0, $n = $this->size( $kind ); $i < $n; $i++ ) {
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

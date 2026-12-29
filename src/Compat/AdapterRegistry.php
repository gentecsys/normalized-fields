<?php
/**
 * Registry that switches third-party adapters on.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Registers each adapter whose target plugin is active and which is not switched off.
 */
final class AdapterRegistry {

	/**
	 * Option holding the adapter ids the admin switched off.
	 */
	public const DISABLED_OPTION = 'nfields_compat_disabled_adapters';

	/**
	 * Adapters, keyed by id.
	 *
	 * @var array<string,AdapterInterface>
	 */
	private array $adapters = array();

	/**
	 * Adapter ids registered by register().
	 *
	 * @var string[]
	 */
	private array $active = array();

	/**
	 * Whether register() already ran.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Constructor.
	 *
	 * @param AdapterInterface[] $adapters Built-in adapters.
	 */
	public function __construct( array $adapters = array() ) {
		foreach ( $adapters as $adapter ) {
			$this->add( $adapter );
		}
	}

	/**
	 * Add an adapter. A later adapter with the same id replaces an earlier one.
	 *
	 * @param AdapterInterface $adapter Adapter.
	 */
	public function add( AdapterInterface $adapter ): void {
		$this->adapters[ $adapter->id() ] = $adapter;
	}

	/**
	 * Ids of every known adapter.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		return array_keys( $this->adapters );
	}

	/**
	 * Ids of the adapters switched on by register().
	 *
	 * @return string[]
	 */
	public function active(): array {
		return $this->active;
	}

	/**
	 * Whether the admin switched an adapter off.
	 *
	 * @param string $id Adapter id.
	 */
	public function isDisabled( string $id ): bool {
		$off = get_option( self::DISABLED_OPTION, array() );
		return is_array( $off ) && in_array( $id, $off, true );
	}

	/**
	 * Register every adapter that is enabled and whose target plugin is active.
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;
		/**
		 * Adapters added by other code. Fires once, during NF's boot on plugins_loaded, so hook it earlier.
		 *
		 * @param AdapterInterface[] $adapters Adapters.
		 */
		$extra = apply_filters( 'nfields/compat/adapters', array() ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		foreach ( is_array( $extra ) ? $extra : array() as $adapter ) {
			if ( $adapter instanceof AdapterInterface ) {
				$this->add( $adapter );
			}
		}
		$this->active = array();
		foreach ( $this->adapters as $id => $adapter ) {
			if ( $this->isDisabled( $id ) || ! $adapter->targetActive() ) {
				continue;
			}
			$adapter->register();
			$this->active[] = $id;
		}
	}
}

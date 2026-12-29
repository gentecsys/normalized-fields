<?php
/**
 * Adapter registry.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

use NFields\Compat\AdapterInterface;
use NFields\Compat\AdapterRegistry;

/**
 * Adapters switch on only when the target is active and not disabled.
 *
 * @covers \NFields\Compat\AdapterRegistry
 */
class AdapterRegistryTest extends WP_UnitTestCase {

	private function adapter( string $id, bool $active ): AdapterInterface {
		return new class( $id, $active ) implements AdapterInterface {
			/**
			 * Times register() ran.
			 *
			 * @var int
			 */
			public int $registered = 0;
			public function __construct( private string $id, private bool $active ) {}
			public function id(): string {
				return $this->id;
			}
			public function targetActive(): bool {
				return $this->active;
			}
			public function register(): void {
				++$this->registered;
			}
		};
	}

	public function test_only_active_targets_register(): void {
		$on  = $this->adapter( 'a', true );
		$off = $this->adapter( 'b', false );
		$reg = new AdapterRegistry( array( $on, $off ) );
		$reg->register();
		$this->assertSame( array( 'a' ), $reg->active() );
		$this->assertSame( 1, $on->registered );
		$this->assertSame( 0, $off->registered );
	}

	public function test_disabled_adapter_is_skipped(): void {
		update_option( AdapterRegistry::DISABLED_OPTION, array( 'a' ) );
		$on  = $this->adapter( 'a', true );
		$reg = new AdapterRegistry( array( $on ) );
		$reg->register();
		$this->assertSame( array(), $reg->active() );
		$this->assertSame( 0, $on->registered );
	}

	public function test_filter_adds_adapters(): void {
		$extra = $this->adapter( 'x', true );
		add_filter( 'nfields/compat/adapters', static fn(): array => array( $extra, 'junk' ) );
		$reg = new AdapterRegistry();
		$reg->register();
		$this->assertSame( array( 'x' ), $reg->active() );
	}
}

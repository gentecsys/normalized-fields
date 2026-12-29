<?php
/**
 * Cold slots, prefix budgets and degradation (WP 3.9e).
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, PEAR.Functions.FunctionCallSignature, Generic.Formatting.MultipleStatementAlignment, WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Rest\ColdSlots;
use NFields\Rest\LoadControl;
use NFields\Rest\RateLimiter;

/**
 * Slot exhaustion, budgets and the response shapes; locks and counters are stubbed.
 */
class LoadControlTest extends WP_UnitTestCase {

	/**
	 * Held lock names.
	 *
	 * @var string[]
	 */
	private array $held = array();

	/**
	 * Counter totals.
	 *
	 * @var array<string,int>
	 */
	private array $totals = array();

	private function slots(): ColdSlots {
		return new ColdSlots(
			function ( string $name ): bool {
				if ( in_array( $name, $this->held, true ) ) {
					return false;
				}
				$this->held[] = $name;
				return true;
			},
			function ( string $name ): void {
				$this->held = array_values( array_diff( $this->held, array( $name ) ) );
			}
		);
	}

	private function limiter(): RateLimiter {
		return new RateLimiter(
			function ( string $key, int $cost ): int {
				$this->totals[ $key ] = ( $this->totals[ $key ] ?? 0 ) + $cost;
				return $this->totals[ $key ];
			}
		);
	}

	public function test_default_slot_sizes_and_filter(): void {
		$slots = $this->slots();
		$this->assertSame( 2, $slots->size( ColdSlots::COUNT ) );
		$this->assertSame( 4, $slots->size( ColdSlots::LIST ) );
		add_filter( 'nfields/rest/cold_slots', static fn(): array => array( 'count' => 1 ) );
		$this->assertSame( 1, $slots->size( ColdSlots::COUNT ) );
		$this->assertSame( 4, $slots->size( ColdSlots::LIST ) );
	}

	public function test_one_client_cannot_hold_every_slot(): void {
		$slots = $this->slots();
		$this->assertSame( 2, $slots->share( ColdSlots::LIST ) );
		$this->assertNotNull( $slots->take( ColdSlots::LIST, '203.0.113.9' ) );
		$this->assertNotNull( $slots->take( ColdSlots::LIST, '203.0.113.9' ) );
		$this->assertNull( $slots->take( ColdSlots::LIST, '203.0.113.9' ), 'the third request of one client is refused' );
		$this->assertCount( 2, $this->held );
		$this->assertNotNull( $slots->take( ColdSlots::LIST ), 'a caller without a client key tries every slot' );
		add_filter( 'nfields/rest/slot_share', static fn(): int => 4 );
		$this->held = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertNotNull( $slots->take( ColdSlots::LIST, '203.0.113.9' ) );
		}
	}

	public function test_slots_run_release_and_saturate(): void {
		$load = new LoadControl( $this->slots(), $this->limiter(), static fn(): string => '203.0.113.9' );
		$seen = null;
		list( $free, $value ) = $load->run( ColdSlots::COUNT, function () use ( &$seen ) {
			$seen = $this->held;
			return 42;
		} );
		$this->assertTrue( $free );
		$this->assertSame( 42, $value );
		$this->assertCount( 1, $seen );
		$this->assertSame( array(), $this->held, 'released after the work' );

		$this->held = array( 'rest_count_0', 'rest_count_1' );
		list( $free, $value ) = $load->run( ColdSlots::COUNT, static fn(): int => 1 );
		$this->assertFalse( $free );
		$this->assertNull( $value );
	}

	public function test_slot_is_released_when_the_work_throws(): void {
		$load = new LoadControl( $this->slots(), $this->limiter(), static fn(): string => '203.0.113.9' );
		try {
			$load->run( ColdSlots::LIST, static function (): void {
				throw new \LogicException( 'x' );
			} );
		} catch ( \LogicException ) {
			$this->assertSame( array(), $this->held );
			return;
		}
		$this->fail( 'Expected exception.' );
	}

	public function test_budget_refuses_with_429_and_groups_by_prefix(): void {
		add_filter( 'nfields/rest/cost_budget', static fn(): array => array( 'tight' => 3, 'loose' => 100, 'window' => 60 ) );
		$ip   = '203.0.113.9';
		$load = new LoadControl( $this->slots(), $this->limiter(), function () use ( &$ip ): string {
			return $ip;
		} );
		$this->assertNull( $load->admit( 2 ) );
		$over = $load->admit( 2 );
		$this->assertInstanceOf( WP_REST_Response::class, $over );
		$this->assertSame( 429, $over->get_status() );
		$this->assertSame( 'nfields_rest_rate_limited', $over->get_data()['code'] );
		$this->assertSame( 'private, no-store', $over->get_headers()['Cache-Control'] );
		$ip = '203.0.113.77'; // Same /24, other /32: tight budget is separate.
		$this->assertNull( $load->admit( 2 ) );
	}

	public function test_loose_prefix_budget_covers_the_neighbourhood(): void {
		add_filter( 'nfields/rest/cost_budget', static fn(): array => array( 'tight' => 100, 'loose' => 3, 'window' => 60 ) );
		$ip   = '203.0.113.9';
		$load = new LoadControl( $this->slots(), $this->limiter(), function () use ( &$ip ): string {
			return $ip;
		} );
		$this->assertNull( $load->admit( 2 ) );
		$ip = '203.0.113.200';
		$this->assertSame( 429, $load->admit( 2 )?->get_status() );
		$ip = '198.51.100.1';
		$this->assertNull( $load->admit( 2 ) );
	}

	public function test_without_a_counter_store_nothing_is_limited(): void {
		$limiter = new RateLimiter( static fn(): ?int => null );
		$this->assertTrue( $limiter->charge( '203.0.113.9', 1000 ) );
	}

	public function test_busy_response_shape(): void {
		$busy = LoadControl::busy();
		$this->assertSame( 503, $busy->get_status() );
		$this->assertSame( 'nfields_rest_busy', $busy->get_data()['code'] );
		$this->assertSame( 'private, no-store', $busy->get_headers()['Cache-Control'] );
		$this->assertArrayHasKey( 'Retry-After', $busy->get_headers() );
	}
}

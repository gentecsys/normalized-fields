<?php
/**
 * Tests for the number and range limits.
 *
 * @package NF
 */

use NF\Rest\NumberLimits;

/**
 * Numeric, minimum and maximum checks.
 */
class NumberLimitsTest extends WP_UnitTestCase {

	/**
	 * Field definition with limits 1 to 10.
	 *
	 * @param string $type Field type.
	 * @return array<string,mixed>
	 */
	private function field( string $type = 'number' ): array {
		return array(
			'type' => $type,
			'min'  => 1,
			'max'  => 10,
		);
	}

	/**
	 * Below the minimum is refused.
	 */
	public function test_below_minimum(): void {
		$this->assertSame( 'Value must be equal to or higher than 1', NumberLimits::error( $this->field(), 0 ) );
	}

	/**
	 * Above the maximum is refused, for number and range.
	 */
	public function test_above_maximum(): void {
		$this->assertSame( 'Value must be equal to or lower than 10', NumberLimits::error( $this->field(), '99' ) );
		$this->assertSame( 'Value must be equal to or lower than 10', NumberLimits::error( $this->field( 'range' ), 10.5 ) );
	}

	/**
	 * Text and arrays are not numbers.
	 */
	public function test_not_numeric(): void {
		$this->assertSame( 'Value must be a number', NumberLimits::error( $this->field(), 'abc' ) );
		$this->assertSame( 'Value must be a number', NumberLimits::error( $this->field(), array( 5 ) ) );
	}

	/**
	 * Empty values and values within the limits pass; other types are ignored.
	 */
	public function test_valid_and_empty(): void {
		$this->assertNull( NumberLimits::error( $this->field(), '' ) );
		$this->assertNull( NumberLimits::error( $this->field(), null ) );
		$this->assertNull( NumberLimits::error( $this->field(), '1' ) );
		$this->assertNull( NumberLimits::error( $this->field(), 10 ) );
		$this->assertNull( NumberLimits::error( array( 'type' => 'text', 'min' => 1 ), 'x' ) ); // phpcs:ignore Universal.Arrays.DisallowShortArraySyntax
		$this->assertNull( NumberLimits::error( array( 'type' => 'number' ), -5 ) );
	}
}

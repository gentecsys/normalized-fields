<?php
/**
 * Bitmask slot conversion (WP 5.7b).
 *
 * @package NF
 */

use NFields\Migration\Backend\SlotValue;

/**
 * Unsigned and signed 64-bit text keep the same bits.
 */
class SlotValueTest extends WP_UnitTestCase {

	/**
	 * Values below 2^63 are unchanged; the rest wrap.
	 */
	public function test_to_signed(): void {
		$this->assertSame( '0', SlotValue::toSigned( '0' ) );
		$this->assertSame( '5', SlotValue::toSigned( '5' ) );
		$this->assertSame( '9223372036854775807', SlotValue::toSigned( '9223372036854775807' ) );
		$this->assertSame( '-9223372036854775808', SlotValue::toSigned( '9223372036854775808' ) );
		$this->assertSame( '-1', SlotValue::toSigned( '18446744073709551615' ) );
		$this->assertSame( '-9223372036854775807', SlotValue::toSigned( '9223372036854775809' ) );
	}

	/**
	 * The way back restores the unsigned text.
	 */
	public function test_to_unsigned(): void {
		$this->assertSame( '0', SlotValue::toUnsigned( '0' ) );
		$this->assertSame( '7', SlotValue::toUnsigned( '7' ) );
		$this->assertSame( '18446744073709551615', SlotValue::toUnsigned( '-1' ) );
		$this->assertSame( '9223372036854775808', SlotValue::toUnsigned( '-9223372036854775808' ) );
	}

	/**
	 * Round trip over edge values.
	 */
	public function test_round_trip(): void {
		foreach ( array( '0', '1', '4611686018427387904', '9223372036854775807', '9223372036854775808', '12345678901234567890', '18446744073709551615' ) as $v ) {
			$this->assertSame( $v, SlotValue::toUnsigned( SlotValue::toSigned( $v ) ) );
		}
	}
}

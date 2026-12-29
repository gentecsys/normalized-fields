<?php
/**
 * Bitmask slot values between unsigned and signed 64-bit columns.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration\Backend;

defined( 'ABSPATH' ) || exit;

/**
 * MySQL keeps `m` slots as BIGINT UNSIGNED and PostgreSQL as signed BIGINT, so bit 63 is the sign there. The same
 * 64 bits are kept; only the decimal text differs: a value at or above 2^63 is the same bits as that value minus 2^64.
 * Decimal strings are used because PHP integers are signed.
 */
final class SlotValue {

	private const TWO_63 = '9223372036854775808';
	private const TWO_64 = '18446744073709551616';

	/**
	 * A slot value as the target backend stores it: bit 63 set reads as negative on PostgreSQL's signed BIGINT.
	 * Values between two backends of the same kind pass through.
	 *
	 * @param string $value Value as the source returned it.
	 * @param string $from  Source backend name.
	 * @param string $to    Target backend name.
	 * @return string
	 */
	public static function convert( string $value, string $from, string $to ): string {
		if ( 'pgsql' === $to && 'pgsql' !== $from ) {
			return self::toSigned( $value );
		}
		if ( 'pgsql' === $from && 'pgsql' !== $to ) {
			return self::toUnsigned( $value );
		}
		return $value;
	}

	/**
	 * Unsigned decimal text to the signed text PostgreSQL stores.
	 *
	 * @param string $value Unsigned value, 0 to 2^64 - 1.
	 * @return string
	 */
	public static function toSigned( string $value ): string {
		$value = ltrim( $value, '0' );
		if ( '' === $value ) {
			return '0';
		}
		if ( strlen( $value ) < 19 || ( 19 === strlen( $value ) && strcmp( $value, self::TWO_63 ) < 0 ) ) {
			return $value;
		}
		return '-' . self::subtract( self::TWO_64, $value );
	}

	/**
	 * Signed decimal text from PostgreSQL to the unsigned text MySQL stores.
	 *
	 * @param string $value Signed value.
	 * @return string
	 */
	public static function toUnsigned( string $value ): string {
		if ( '-' !== substr( $value, 0, 1 ) ) {
			return '' === ltrim( $value, '0' ) ? '0' : ltrim( $value, '0' );
		}
		return self::subtract( self::TWO_64, ltrim( substr( $value, 1 ), '0' ) );
	}

	/**
	 * Decimal subtraction of two non-negative strings, $a >= $b.
	 *
	 * @param string $a Larger.
	 * @param string $b Smaller.
	 * @return string
	 */
	private static function subtract( string $a, string $b ): string {
		$b      = str_pad( $b, strlen( $a ), '0', STR_PAD_LEFT );
		$out    = '';
		$borrow = 0;
		for ( $i = strlen( $a ) - 1; $i >= 0; $i-- ) {
			$d = (int) $a[ $i ] - (int) $b[ $i ] - $borrow;
			if ( $d < 0 ) {
				$d     += 10;
				$borrow = 1;
			} else {
				$borrow = 0;
			}
			$out = $d . $out;
		}
		$out = ltrim( $out, '0' );
		return '' === $out ? '0' : $out;
	}
}

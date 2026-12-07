<?php
/**
 * Client IP resolution for anonymous load control (contracts/rest.md, "Client IP").
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

/**
 * `REMOTE_ADDR`, or a configured header when the request comes from a trusted proxy. Never `X-Forwarded-For` by default.
 */
final class ClientIp {

	/**
	 * Resolve the client address.
	 *
	 * @param array<string,mixed> $server  Server variables.
	 * @param string              $header  Trusted header name such as `HTTP_CF_CONNECTING_IP`; empty to ignore headers.
	 * @param string[]            $proxies Trusted proxy addresses or CIDR ranges.
	 * @return string A valid IP, or `0.0.0.0` when none is available.
	 */
	public static function resolve( array $server, string $header = '', array $proxies = array() ): string {
		$remote = isset( $server['REMOTE_ADDR'] ) && is_string( $server['REMOTE_ADDR'] ) ? trim( $server['REMOTE_ADDR'] ) : '';
		if ( false === filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return '0.0.0.0';
		}
		if ( '' === $header || array() === $proxies || ! self::trusted( $remote, $proxies ) ) {
			return $remote;
		}
		$value = $server[ $header ] ?? '';
		if ( ! is_string( $value ) || '' === $value ) {
			return $remote;
		}
		$parts = array_reverse( array_map( 'trim', explode( ',', $value ) ) );
		foreach ( $parts as $candidate ) {
			if ( false === filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				return $remote;
			}
			if ( ! self::trusted( $candidate, $proxies ) ) {
				return $candidate;
			}
		}
		return $remote;
	}

	/**
	 * Whether an address is in the list of addresses and CIDR ranges.
	 *
	 * @param string   $ip     Address.
	 * @param string[] $ranges Addresses or CIDR ranges.
	 * @return bool
	 */
	public static function trusted( string $ip, array $ranges ): bool {
		$bin = inet_pton( $ip );
		if ( false === $bin ) {
			return false;
		}
		foreach ( $ranges as $range ) {
			$range = trim( (string) $range );
			$bits  = null;
			if ( str_contains( $range, '/' ) ) {
				list( $range, $len ) = explode( '/', $range, 2 );
				$bits                = (int) $len;
			}
			$net = inet_pton( $range );
			if ( false === $net || strlen( $net ) !== strlen( $bin ) ) {
				continue;
			}
			if ( self::masked( $bin, $bits ?? strlen( $bin ) * 8 ) === self::masked( $net, $bits ?? strlen( $net ) * 8 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The first `$bits` bits of a packed address, rest zeroed.
	 *
	 * @param string $packed Packed address from inet_pton().
	 * @param int    $bits   Prefix length.
	 * @return string
	 */
	public static function masked( string $packed, int $bits ): string {
		$bits = max( 0, min( $bits, strlen( $packed ) * 8 ) );
		$out  = '';
		for ( $i = 0, $n = strlen( $packed ); $i < $n; $i++ ) {
			$keep = max( 0, min( 8, $bits - 8 * $i ) );
			$out .= chr( ord( $packed[ $i ] ) & ( 0xFF << ( 8 - $keep ) & 0xFF ) );
		}
		return $out;
	}
}

<?php
/**
 * Client IP resolution (WP 3.9e). Pure PHP: no WordPress needed.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, WordPress.Arrays.ArrayDeclarationSpacing, WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray

declare(strict_types=1);

use NFields\Rest\ClientIp;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/src/Rest/ClientIp.php';

/**
 * Trusted proxy handling and prefix masking.
 *
 * @covers \NFields\Rest\ClientIp
 */
class ClientIpTest extends TestCase {

	public function test_remote_addr_is_used_by_default(): void {
		$server = array( 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1' );
		$this->assertSame( '203.0.113.9', ClientIp::resolve( $server ) );
		$this->assertSame( '203.0.113.9', ClientIp::resolve( $server, 'HTTP_X_FORWARDED_FOR' ) );
	}

	public function test_header_is_ignored_from_untrusted_peer(): void {
		$server = array( 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1' );
		$this->assertSame( '203.0.113.9', ClientIp::resolve( $server, 'HTTP_CF_CONNECTING_IP', array( '10.0.0.0/8' ) ) );
	}

	public function test_header_is_used_from_trusted_proxy(): void {
		$server = array( 'REMOTE_ADDR' => '10.1.2.3', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1' );
		$this->assertSame( '198.51.100.1', ClientIp::resolve( $server, 'HTTP_CF_CONNECTING_IP', array( '10.0.0.0/8' ) ) );
	}

	public function test_chain_skips_trusted_hops_from_the_right(): void {
		$server = array( 'REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7, 10.9.9.9' );
		$this->assertSame( '198.51.100.7', ClientIp::resolve( $server, 'HTTP_X_FORWARDED_FOR', array( '10.0.0.0/8' ) ) );
	}

	public function test_invalid_values_fall_back(): void {
		$server = array( 'REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => 'not-an-ip' );
		$this->assertSame( '10.1.2.3', ClientIp::resolve( $server, 'HTTP_X_FORWARDED_FOR', array( '10.0.0.1/8' ) ) );
		$this->assertSame( '0.0.0.0', ClientIp::resolve( array( 'REMOTE_ADDR' => 'x' ) ) );
		$this->assertSame( '0.0.0.0', ClientIp::resolve( array() ) );
	}

	public function test_malformed_cidr_never_trusts_everyone(): void {
		foreach ( array( '10.0.0.0/abc', '/', '10.0.0.0/', '10.0.0.0/33', 'proxy.example' ) as $bad ) {
			$this->assertFalse( ClientIp::trusted( '203.0.113.9', array( $bad ) ), $bad );
		}
	}

	public function test_ipv4_mapped_addresses_are_normalised(): void {
		$this->assertSame( '203.0.113.9', ClientIp::resolve( array( 'REMOTE_ADDR' => '::ffff:203.0.113.9' ) ) );
		$this->assertTrue( ClientIp::trusted( '::ffff:10.1.1.1', array( '10.0.0.0/8' ) ) );
	}

	public function test_ipv6_ranges_and_masks(): void {
		$this->assertTrue( ClientIp::trusted( '2001:db8::5', array( '2001:db8::/32' ) ) );
		$this->assertFalse( ClientIp::trusted( '2001:db9::5', array( '2001:db8::/32' ) ) );
		$this->assertFalse( ClientIp::trusted( '10.0.0.1', array( '2001:db8::/32' ) ) );
		$a = ClientIp::masked( (string) inet_pton( '2001:db8:1:2:aaaa::1' ), 64 );
		$b = ClientIp::masked( (string) inet_pton( '2001:db8:1:2:bbbb::9' ), 64 );
		$c = ClientIp::masked( (string) inet_pton( '2001:db8:1:3::1' ), 64 );
		$this->assertSame( $a, $b );
		$this->assertNotSame( $a, $c );
		$this->assertSame( ClientIp::masked( (string) inet_pton( '192.0.2.1' ), 24 ), ClientIp::masked( (string) inet_pton( '192.0.2.200' ), 24 ) );
	}
}

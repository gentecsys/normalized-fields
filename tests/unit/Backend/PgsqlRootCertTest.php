<?php
/**
 * CA setting handed to libpq when none is configured.
 *
 * @package NF
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName,WordPress.WP.AlternativeFunctions -- config properties are camelCase; a temp file stands in for a CA bundle.

use NFields\Backend\Pgsql\PgsqlConfig;
use PHPUnit\Framework\TestCase;

/**
 * Choice between the configured path, `system` and an operating system bundle.
 */
class PgsqlRootCertTest extends TestCase {

	/**
	 * Config with a mode and CA path.
	 *
	 * @param string $mode SSL mode.
	 * @param string $cert CA path.
	 * @return PgsqlConfig
	 */
	private function config( string $mode, string $cert = '' ): PgsqlConfig {
		return new PgsqlConfig( 'verify-full' === $mode || 'verify-ca' === $mode ? 'db.example.com' : '127.0.0.1', 'nfields', 'u', 'p', 5432, $mode, $cert );
	}

	/**
	 * An explicit path is used as given, on any libpq.
	 */
	public function test_configured_path_wins(): void {
		$c = $this->config( 'verify-full', '/etc/my-ca.pem' );
		$this->assertSame( '/etc/my-ca.pem', $c->effectiveRootCert( 17, array() ) );
		$this->assertSame( 'configured', $c->rootCertSource( 17, array() ) );
		$this->assertStringContainsString( 'sslrootcert=/etc/my-ca.pem', $c->dsn() );
	}

	/**
	 * Modes that do not verify the server leave the setting alone.
	 */
	public function test_non_verifying_modes_add_nothing(): void {
		foreach ( array( 'disable', 'require', 'prefer' ) as $mode ) {
			$c = $this->config( $mode );
			$this->assertSame( '', $c->effectiveRootCert( 17, array( '/etc/ssl/cert.pem' ) ) );
			$this->assertSame( 'not needed', $c->rootCertSource( 17, array() ) );
			$this->assertStringNotContainsString( 'sslrootcert', $c->dsn() );
		}
	}

	/**
	 * The system store is used on libpq 16 and newer.
	 */
	public function test_system_store_on_libpq_16(): void {
		foreach ( array( 'verify-ca', 'verify-full' ) as $mode ) {
			$c = $this->config( $mode );
			$this->assertSame( 'system', $c->effectiveRootCert( 16, array() ) );
			$this->assertSame( 'system', $c->rootCertSource( 18, array() ) );
		}
	}

	/**
	 * Older libpq uses the first readable bundle, and says so when there is none.
	 */
	public function test_bundle_on_older_libpq(): void {
		$file = tempnam( sys_get_temp_dir(), 'nfca' );
		$c    = $this->config( 'verify-full' );
		$this->assertSame( $file, $c->effectiveRootCert( 15, array( '/nonexistent/ca.pem', $file, '/etc/ssl/cert.pem' ) ) );
		$this->assertSame( $file, $c->rootCertSource( 0, array( $file ) ) );
		$this->assertSame( '', $c->effectiveRootCert( 15, array( '/nonexistent/ca.pem' ) ) );
		$this->assertSame( 'none found', $c->rootCertSource( 15, array( '/nonexistent/ca.pem' ) ) );
		unlink( $file );
	}
}

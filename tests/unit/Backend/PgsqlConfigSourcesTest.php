<?php
/**
 * PostgreSQL settings from constants, the environment and NFIELDS_PGSQL_URL.
 *
 * @package NF
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName,WordPress.PHP.DiscouragedPHPFunctions,WordPress.PHP.DevelopmentFunctions -- config properties are camelCase; putenv() drives the environment source.

use NFields\Backend\Pgsql\PgsqlConfig;
use PHPUnit\Framework\TestCase;

/**
 * Precedence, URL parsing and password redaction.
 */
class PgsqlConfigSourcesTest extends TestCase {

	/**
	 * Lookup over a fixed map.
	 *
	 * @param array<string,string> $map Settings.
	 * @return callable
	 */
	private function lookup( array $map ): callable {
		return static fn( string $name ): ?string => $map[ $name ] ?? null;
	}

	/**
	 * Nothing set: not configured.
	 */
	public function test_unset_is_null(): void {
		$this->assertNull( PgsqlConfig::fromLookup( $this->lookup( array() ) ) );
	}

	/**
	 * A URL carries every connection setting.
	 */
	public function test_url_parts(): void {
		$c = PgsqlConfig::fromLookup(
			$this->lookup( array( 'NFIELDS_PGSQL_URL' => 'postgresql://nfields_user:p%40ss%2Fw%3Ard@db.example.com:6543/nfdata?sslmode=verify-ca&sslrootcert=/etc/ca.pem&connect_timeout=5&schema=nfields' ) )
		);
		$this->assertNotNull( $c );
		$this->assertSame( 'db.example.com', $c->host );
		$this->assertSame( 6543, $c->port );
		$this->assertSame( 'nfdata', $c->dbname );
		$this->assertSame( 'nfields_user', $c->user );
		$this->assertSame( 'p@ss/w:rd', $c->password() );
		$this->assertSame( 'verify-ca', $c->sslmode );
		$this->assertSame( '/etc/ca.pem', $c->sslrootcert );
		$this->assertSame( 5, $c->connectTimeout );
		$this->assertSame( 'nfields', $c->schema );
	}

	/**
	 * Single settings win over URL parts; the rest of the URL still applies.
	 */
	public function test_single_settings_win_over_url(): void {
		$c = PgsqlConfig::fromLookup(
			$this->lookup(
				array(
					'NFIELDS_PGSQL_URL'      => 'postgres://u:pw@urlhost/urldb',
					'NFIELDS_PGSQL_HOST'     => 'single.example.com',
					'NFIELDS_PGSQL_PASSWORD' => 'secret',
				)
			)
		);
		$this->assertSame( 'single.example.com', $c->host );
		$this->assertSame( 'urldb', $c->dbname );
		$this->assertSame( 'u', $c->user );
		$this->assertSame( 'secret', $c->password() );
		$this->assertSame( 'verify-full', $c->sslmode );
	}

	/**
	 * Optional values from single settings, with defaults when unset.
	 */
	public function test_optional_settings_and_defaults(): void {
		$base = array(
			'NFIELDS_PGSQL_HOST'     => 'h.example.com',
			'NFIELDS_PGSQL_DBNAME'   => 'd',
			'NFIELDS_PGSQL_USER'     => 'u',
			'NFIELDS_PGSQL_PASSWORD' => 'p',
		);
		$c    = PgsqlConfig::fromLookup( $this->lookup( $base ) );
		$this->assertSame( 5432, $c->port );
		$this->assertFalse( $c->persistent );
		$this->assertSame( 2, $c->connectAttempts );
		$c = PgsqlConfig::fromLookup(
			$this->lookup(
				$base + array(
					'NFIELDS_PGSQL_PERSISTENT'           => 'true',
					'NFIELDS_PGSQL_STATEMENT_TIMEOUT_MS' => '5000',
					'NFIELDS_PGSQL_CONNECT_ATTEMPTS'     => '3',
				)
			)
		);
		$this->assertTrue( $c->persistent );
		$this->assertSame( 5000, $c->statementTimeoutMs );
		$this->assertSame( 3, $c->connectAttempts );
	}

	/**
	 * The remote-host SSL rule applies to a URL too.
	 */
	public function test_url_remote_host_needs_verified_ssl(): void {
		$this->expectException( InvalidArgumentException::class );
		PgsqlConfig::fromLookup( $this->lookup( array( 'NFIELDS_PGSQL_URL' => 'postgresql://u:p@db.example.com/d?sslmode=disable' ) ) );
	}

	/**
	 * A loopback URL may skip TLS, as with single settings.
	 */
	public function test_url_loopback_may_skip_ssl(): void {
		$c = PgsqlConfig::fromLookup( $this->lookup( array( 'NFIELDS_PGSQL_URL' => 'postgresql://u:p@[::1]:5433/d?sslmode=disable' ) ) );
		$this->assertSame( '::1', $c->host );
		$this->assertSame( 'disable', $c->sslmode );
	}

	/**
	 * Errors from a bad URL or number never contain the password or the string.
	 *
	 * @dataProvider bad_inputs
	 * @param array<string,string> $map Settings.
	 */
	public function test_errors_do_not_leak_the_password( array $map ): void {
		try {
			PgsqlConfig::fromLookup( $this->lookup( $map ) );
			$this->fail( 'Expected an exception.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringNotContainsString( 'hunter2', $e->getMessage() );
			$this->assertStringNotContainsString( 'db.example.com', $e->getMessage() );
			$this->assertStringNotContainsString( 'hunter2', $e->getTraceAsString() );
		}
	}

	/**
	 * Unusable inputs that include a password.
	 *
	 * @return array<string,array<int,array<string,string>>>
	 */
	public static function bad_inputs(): array {
		$host = 'postgresql://u:hunter2@db.example.com/d';
		return array(
			'wrong scheme' => array( array( 'NFIELDS_PGSQL_URL' => 'mysql://u:hunter2@db.example.com/d' ) ),
			'no host'      => array( array( 'NFIELDS_PGSQL_URL' => 'postgresql://u:hunter2@:5432/d' ) ),
			'no database'  => array( array( 'NFIELDS_PGSQL_URL' => 'postgresql://u:hunter2@db.example.com' ) ),
			'bad sslmode'  => array( array( 'NFIELDS_PGSQL_URL' => $host . '?sslmode=nope' ) ),
			'bad port'     => array(
				array(
					'NFIELDS_PGSQL_URL'  => $host,
					'NFIELDS_PGSQL_PORT' => 'abc',
				),
			),
		);
	}

	/**
	 * The password stays out of dumps for URL-built settings.
	 */
	public function test_dump_hides_url_password(): void {
		$c = PgsqlConfig::fromLookup( $this->lookup( array( 'NFIELDS_PGSQL_URL' => 'postgresql://u:hunter2@db.example.com/d' ) ) );
		$this->assertStringNotContainsString( 'hunter2', print_r( $c, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- redaction check.
		$this->assertStringNotContainsString( 'hunter2', $c->dsn() );
	}

	/**
	 * Constant beats environment; the environment fills what no constant defines.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_constant_beats_environment(): void {
		define( 'NFIELDS_PGSQL_HOST', 'const.example.com' );
		putenv( 'NFIELDS_PGSQL_HOST=env.example.com' );
		putenv( 'NFIELDS_PGSQL_DBNAME=envdb' );
		putenv( 'NFIELDS_PGSQL_USER=envuser' );
		putenv( 'NFIELDS_PGSQL_PASSWORD=envpass' );
		$c = PgsqlConfig::fromConstants();
		$this->assertSame( 'const.example.com', $c->host );
		$this->assertSame( 'envdb', $c->dbname );
		$this->assertSame( 'envpass', $c->password() );
	}

	/**
	 * The URL can come from the environment alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_url_from_environment(): void {
		putenv( 'NFIELDS_PGSQL_URL=postgresql://eu:ep@env.example.com/envdb' );
		$c = PgsqlConfig::fromConstants();
		$this->assertSame( 'env.example.com', $c->host );
		$this->assertSame( 'ep', $c->password() );
	}

	/**
	 * Settings with the release candidates' names still connect the site; today's name wins.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_release_candidate_names_still_work(): void {
		define( 'NF_PGSQL_URL', 'postgresql://eu:ep@old.example.com/envdb' );
		$this->assertSame( 'old.example.com', PgsqlConfig::fromConstants()->host );
		putenv( 'NFIELDS_PGSQL_URL=postgresql://eu:ep@new.example.com/envdb' );
		$this->assertSame( 'new.example.com', PgsqlConfig::fromConstants()->host );
	}

	/**
	 * Empty environment values count as unset.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_empty_environment_is_unset(): void {
		putenv( 'NFIELDS_PGSQL_HOST=' );
		$this->assertNull( PgsqlConfig::fromConstants() );
	}
}

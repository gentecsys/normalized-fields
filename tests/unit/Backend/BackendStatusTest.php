<?php
/**
 * Backend status report, provider presets and snippet.
 *
 * @package NF
 */

use NFields\Backend\BackendStatus;
use NFields\Backend\Pgsql\ArrayBreakerStore;
use NFields\Backend\Pgsql\CircuitBreaker;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Backend\ProviderPresets;
use PHPUnit\Framework\TestCase;

/**
 * Sources, redaction, breaker state and snippets.
 */
class BackendStatusTest extends TestCase {

	/**
	 * A status service over fixed constants and environment.
	 *
	 * @param array<string,string> $constants Constants.
	 * @param array<string,string> $env       Environment.
	 * @param Closure|null         $connection Connection factory.
	 * @return BackendStatus
	 */
	private function makeStatus( array $constants, array $env = array(), ?Closure $connection = null ): BackendStatus {
		return new BackendStatus(
			static fn( string $n ): ?string => $constants[ $n ] ?? null,
			static fn( string $n ): ?string => $env[ $n ] ?? null,
			$connection ?? static fn(): ?PgsqlConnection => null,
			static fn(): string => 'ok'
		);
	}

	/**
	 * Nothing set: MySQL, nothing to show.
	 */
	public function test_mysql_when_unset(): void {
		$report = $this->makeStatus( array() )->report();
		$this->assertSame( 'mysql', $report['backend'] );
		$this->assertFalse( $report['configured'] );
		$this->assertSame( 'default', $report['settings']['host']['source'] );
		$this->assertNotSame( '', $report['fpm_note'], 'The PHP-FPM note matters most when NF sees no settings.' );
	}

	/**
	 * Each setting names where it came from.
	 */
	public function test_sources(): void {
		$report = $this->makeStatus(
			array(
				'NFIELDS_PGSQL_HOST' => 'db.example.com',
				'NFIELDS_PGSQL_URL'  => 'postgresql://u:secret@ignored.example.com:6543/nfdb?sslmode=verify-ca',
			),
			array( 'NFIELDS_PGSQL_USER' => 'env_user' )
		)->report();
		$s      = $report['settings'];
		$this->assertSame( 'pgsql', $report['backend'] );
		$this->assertSame( 'constant', $s['host']['source'] );
		$this->assertSame( 'db.example.com', $s['host']['value'] );
		$this->assertSame( 'environment', $s['user']['source'] );
		$this->assertSame( 'env_user', $s['user']['value'] );
		$this->assertSame( 'url', $s['dbname']['source'] );
		$this->assertSame( 'nfdb', $s['dbname']['value'] );
		$this->assertSame( 'url', $s['port']['source'] );
		$this->assertSame( 'url', $s['sslmode']['source'] );
		$this->assertSame( 'default', $s['schema']['source'] );
		$this->assertSame( 'constant', $s['url']['source'] );
	}

	/**
	 * The password and the URL never appear in the report, whatever the source.
	 */
	public function test_password_and_url_never_shown(): void {
		$report = $this->makeStatus(
			array(
				'NFIELDS_PGSQL_PASSWORD' => 'hunter2-secret',
				'NFIELDS_PGSQL_URL'      => 'postgresql://u:url-secret-pw@db.example.com/nfdb?sslmode=verify-full',
			)
		)->report();
		$json   = $this->json( $report );
		$this->assertStringNotContainsString( 'hunter2-secret', $json );
		$this->assertStringNotContainsString( 'url-secret-pw', $json );
		$this->assertStringNotContainsString( 'postgresql://', $json );
		$this->assertNull( $report['settings']['password']['value'] );
		$this->assertSame( 'constant', $report['settings']['password']['source'] );
	}

	/**
	 * An unusable setting is reported without repeating it.
	 */
	public function test_error_is_redacted(): void {
		$report = $this->makeStatus(
			array(
				'NFIELDS_PGSQL_HOST'     => 'db.example.com',
				'NFIELDS_PGSQL_DBNAME'   => 'nfields',
				'NFIELDS_PGSQL_USER'     => 'u',
				'NFIELDS_PGSQL_PASSWORD' => 'pw-secret-1',
				'NFIELDS_PGSQL_SSLMODE'  => 'disable',
			)
		)->report();
		$this->assertTrue( $report['configured'] );
		$this->assertNotSame( '', $report['error'] );
		$this->assertStringNotContainsString( 'pw-secret-1', $this->json( $report ) );
	}

	/**
	 * The breaker state comes through the connection.
	 */
	public function test_breaker_state(): void {
		$config     = new PgsqlConfig( '127.0.0.1', 'nfields', 'u', 'p', 5432, 'disable' );
		$connection = new PgsqlConnection( $config, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) );
		$constants  = array(
			'NFIELDS_PGSQL_HOST'     => '127.0.0.1',
			'NFIELDS_PGSQL_DBNAME'   => 'nfields',
			'NFIELDS_PGSQL_USER'     => 'u',
			'NFIELDS_PGSQL_PASSWORD' => 'p',
			'NFIELDS_PGSQL_SSLMODE'  => 'disable',
		);
		$report     = $this->makeStatus( $constants, array(), static fn(): PgsqlConnection => $connection )->report();
		$this->assertSame(
			array(
				'open'     => false,
				'failures' => 0,
				'retry_in' => 0,
			),
			$report['breaker']
		);
	}

	/**
	 * The test button on MySQL has nothing to connect to.
	 */
	public function test_connection_test_on_mysql(): void {
		$result = $this->makeStatus( array() )->test();
		$this->assertTrue( $result['ok'] );
		$this->assertNull( $result['latency_ms'] );
	}

	/**
	 * Breaker status counts down the cooldown.
	 */
	public function test_breaker_status_cooldown(): void {
		$now     = 1000;
		$clock   = static function () use ( &$now ): int {
			return $now;
		};
		$breaker = new CircuitBreaker( new ArrayBreakerStore(), 2, 30, 10, $clock );
		$breaker->recordFailure();
		$breaker->recordFailure();
		$this->assertSame(
			array(
				'open'     => true,
				'failures' => 2,
				'retry_in' => 10,
			),
			$breaker->status()
		);
		$now = 1004;
		$this->assertSame( 6, $breaker->status()['retry_in'] );
		$now = 1020;
		$this->assertSame( 0, $breaker->status()['retry_in'] );
	}

	/**
	 * Presets: MySQL needs nothing; Neon and Supabase turn persistence off and verify the server.
	 */
	public function test_presets(): void {
		$all = ProviderPresets::all();
		$this->assertSame( array( 'mysql', 'neon', 'supabase', 'rds', 'other' ), array_keys( $all ) );
		$this->assertFalse( $all['mysql']['pgsql'] );
		foreach ( array( 'neon', 'supabase', 'rds', 'other' ) as $id ) {
			$this->assertSame( 'verify-full', $all[ $id ]['sslmode'] );
			$this->assertFalse( $all[ $id ]['persistent'] );
		}
		$this->assertStringContainsString( '-pooler', $all['neon']['host'] );
		$this->assertSame( '', $all['other']['host'] );
	}

	/**
	 * Snippets carry no password and read it from the environment.
	 */
	public function test_snippet(): void {
		$snippet = ProviderPresets::snippet(
			'other',
			array(
				'host'        => 'db.example.com',
				'port'        => '5433',
				'sslrootcert' => '/etc/ca.pem',
			)
		);
		$this->assertStringContainsString( "define( 'NFIELDS_PGSQL_HOST', 'db.example.com' );", $snippet );
		$this->assertStringContainsString( "define( 'NFIELDS_PGSQL_PORT', 5433 );", $snippet );
		$this->assertStringContainsString( "define( 'NFIELDS_PGSQL_SSLROOTCERT', '/etc/ca.pem' );", $snippet );
		$this->assertStringNotContainsString( "define( 'NFIELDS_PGSQL_PASSWORD'", $snippet, 'A password define would hide the environment and the URL.' );
		$this->assertStringContainsString( '// NFIELDS_PGSQL_PASSWORD: set it in the server environment', $snippet );
		$this->assertStringContainsString( "'verify-full'", $snippet );
		$this->assertStringNotContainsString( 'NFIELDS_PGSQL_URL', $snippet );
		$this->assertStringContainsString( 'Remove every NFIELDS_PGSQL_*', ProviderPresets::snippet( 'mysql' ) );
	}

	/**
	 * Anything that could break out of the quoted string is refused.
	 */
	public function test_snippet_refuses_unsafe_values(): void {
		foreach ( array( "x');evil();//", 'a b', 'a"b', 'a\\b', 'a$b', 'a;b' ) as $bad ) {
			try {
				ProviderPresets::snippet( 'other', array( 'host' => $bad ) );
				$this->fail( 'Accepted: ' . $bad );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
		$this->expectException( InvalidArgumentException::class );
		ProviderPresets::snippet( 'other', array( 'port' => '99999' ) );
	}

	/**
	 * Unknown provider.
	 */
	public function test_unknown_provider(): void {
		$this->expectException( InvalidArgumentException::class );
		ProviderPresets::snippet( 'nope' );
	}

	/**
	 * JSON for the redaction checks.
	 *
	 * @param mixed $data Data.
	 * @return string
	 */
	private function json( mixed $data ): string {
		return (string) json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}

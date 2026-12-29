<?php
/**
 * PostgreSQL connection layer (WP 5.3): config, circuit breaker, outage and timeout drills.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Formatting,WordPress.Arrays,WordPress.NamingConventions.ValidVariableName,WordPress.PHP.DevelopmentFunctions,WordPress.DB.RestrictedClasses -- these tests talk to a PostgreSQL server directly.

use NFields\Backend\Pgsql\ArrayBreakerStore;
use NFields\Backend\Pgsql\CircuitBreaker;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Backend\Pgsql\PgsqlUnavailableException;
use PHPUnit\Framework\TestCase;

/**
 * Config and breaker tests always run. The drills need a PostgreSQL server in NFIELDS_PGSQL_DSN, NFIELDS_PGSQL_USER and
 * NFIELDS_PGSQL_PASSWORD (the same variables as PgsqlMigratorTest) and are skipped without one.
 */
class PgsqlConnectionLayerTest extends TestCase {

	/**
	 * Fake time, in seconds.
	 *
	 * @var int
	 */
	private int $now = 1000;

	/**
	 * A breaker on a fake clock.
	 *
	 * @return CircuitBreaker
	 */
	private function breaker(): CircuitBreaker {
		return new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10, fn(): int => $this->now );
	}

	/**
	 * Config for a host, with the test server's settings by default.
	 *
	 * @param array<string,mixed> $over Overrides.
	 * @return PgsqlConfig
	 */
	private function config( array $over = array() ): PgsqlConfig {
		$a = array_merge(
			array(
				'host'               => '127.0.0.1',
				'dbname'             => 'nftest',
				'user'               => 'nfields',
				'password'           => 'secret',
				'port'               => 5432,
				'sslmode'            => 'disable',
				'statementTimeoutMs' => 2000,
			),
			$over
		);
		return new PgsqlConfig( $a['host'], $a['dbname'], $a['user'], $a['password'], $a['port'], $a['sslmode'], '', 1, $a['statementTimeoutMs'], false, 'public', 2 );
	}

	/**
	 * Config built from the CI variables, or a skip.
	 *
	 * @param array<string,mixed> $over Overrides.
	 * @return PgsqlConfig
	 */
	private function liveConfig( array $over = array() ): PgsqlConfig {
		$dsn = getenv( 'NFIELDS_PGSQL_DSN' );
		if ( ! $dsn || ! extension_loaded( 'pdo_pgsql' ) ) {
			$this->markTestSkipped( 'No PostgreSQL server configured (NFIELDS_PGSQL_DSN).' );
		}
		preg_match( '/host=([^;]+)/', $dsn, $h );
		preg_match( '/port=(\d+)/', $dsn, $p );
		preg_match( '/dbname=([^;]+)/', $dsn, $d );
		return $this->config(
			array_merge(
				array(
					'host'     => $h[1] ?? '127.0.0.1',
					'port'     => (int) ( $p[1] ?? 5432 ),
					'dbname'   => $d[1] ?? 'nftest',
					'user'     => (string) getenv( 'NFIELDS_PGSQL_USER' ),
					'password' => (string) getenv( 'NFIELDS_PGSQL_PASSWORD' ),
				),
				$over
			)
		);
	}

	public function test_config_defaults_to_verified_tls_and_hides_the_password(): void {
		$c = new PgsqlConfig( 'db.example.test', 'nfields', 'nfields', 'hunter2' );
		$this->assertSame( 'verify-full', $c->sslmode );
		$this->assertStringNotContainsString( 'hunter2', $c->dsn() );
		$this->assertStringNotContainsString( 'hunter2', print_r( $c, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		$this->assertStringContainsString( 'sslmode=verify-full', $c->dsn() );
		$this->assertStringContainsString( 'connect_timeout=3', $c->dsn() );
	}

	public function test_config_refuses_unencrypted_remote_hosts(): void {
		$this->expectException( InvalidArgumentException::class );
		new PgsqlConfig( 'db.example.test', 'nfields', 'nfields', 'x', 5432, 'disable' );
	}

	public function test_config_allows_unencrypted_loopback(): void {
		$this->assertSame( 'disable', ( new PgsqlConfig( '127.0.0.1', 'nfields', 'nfields', 'x', 5432, 'disable' ) )->sslmode );
	}

	/**
	 * @dataProvider unsafeValues
	 * @param array<int,mixed> $args Constructor arguments.
	 */
	public function test_config_refuses_unsafe_values( array $args ): void {
		$this->expectException( InvalidArgumentException::class );
		new PgsqlConfig( ...$args );
	}

	/**
	 * Unsafe constructor arguments.
	 *
	 * @return array<string,array<int,array<int,mixed>>>
	 */
	public static function unsafeValues(): array {
		return array(
			'dsn injection in host'   => array( array( 'h;sslmode=disable', 'd', 'u', 'p' ) ),
			'space in dbname'         => array( array( 'h', 'd user=root', 'u', 'p' ) ),
			'bad port'                => array( array( 'h', 'd', 'u', 'p', 70000 ) ),
			'bad sslmode'             => array( array( 'h', 'd', 'u', 'p', 5432, 'nope' ) ),
			'bad schema'              => array( array( 'h', 'd', 'u', 'p', 5432, 'verify-full', '', 3, 2000, false, 'a;drop' ) ),
			'statement timeout small' => array( array( 'h', 'd', 'u', 'p', 5432, 'verify-full', '', 3, 1 ) ),
			'too many attempts'       => array( array( 'h', 'd', 'u', 'p', 5432, 'verify-full', '', 3, 2000, false, 'public', 9 ) ),
		);
	}

	public function test_breaker_opens_after_the_threshold_and_probes_after_the_cooldown(): void {
		$b = $this->breaker();
		$this->assertTrue( $b->allow() );
		$b->recordFailure();
		$b->recordFailure();
		$this->assertTrue( $b->allow(), 'Two failures do not open it.' );
		$b->recordFailure();
		$this->assertFalse( $b->allow(), 'Open after three.' );
		$this->now += 9;
		$this->assertFalse( $b->allow() );
		$this->now += 2;
		$this->assertTrue( $b->allow(), 'First caller after the cooldown is the probe.' );
		$this->assertFalse( $b->allow(), 'Others wait while the probe runs.' );
		$b->recordFailure();
		$this->assertFalse( $b->allow(), 'A failed probe re-opens it.' );
		$this->now += 11;
		$this->assertTrue( $b->allow() );
		$b->recordSuccess();
		$this->assertTrue( $b->allow() );
		$this->assertFalse( $b->isOpen() );
	}

	public function test_breaker_forgets_old_failures(): void {
		$b = $this->breaker();
		$b->recordFailure();
		$b->recordFailure();
		$this->now += 31;
		$b->recordFailure();
		$this->assertTrue( $b->allow(), 'The first two fell outside the window.' );
	}

	public function test_a_lost_probe_does_not_block_forever(): void {
		$b = $this->breaker();
		array_map( fn() => $b->recordFailure(), array( 1, 2, 3 ) );
		$this->now += 11;
		$this->assertTrue( $b->allow() );
		$this->now += 11;
		$this->assertTrue( $b->allow(), 'A probe that never reported expires.' );
	}

	public function test_unreachable_server_opens_the_breaker_and_then_fails_without_connecting(): void {
		$calls = 0;
		$conn  = new PgsqlConnection(
			$this->config(),
			$this->breaker(),
			function () use ( &$calls ): PDO {
				++$calls;
				throw new PDOException( 'SQLSTATE[08006] [7] connection to server failed: Connection refused' );
			},
			static function (): void {}
		);
		for ( $i = 0; $i < 3; $i++ ) {
			try {
				$conn->transaction( static fn() => 1 );
				$this->fail( 'Expected an outage.' );
			} catch ( PgsqlUnavailableException $e ) {
				$this->assertFalse( $e->circuitOpen );
			}
		}
		$this->assertSame( 6, $calls, 'Two attempts per call.' );
		try {
			$conn->transaction( static fn() => 1 );
			$this->fail( 'Expected the breaker to refuse.' );
		} catch ( PgsqlUnavailableException $e ) {
			$this->assertTrue( $e->circuitOpen );
		}
		$this->assertSame( 6, $calls, 'An open breaker does not connect.' );
		$this->assertFalse( $conn->ping() );
	}

	public function test_a_wrong_password_is_not_retried_and_the_message_hides_the_host(): void {
		$calls = 0;
		$conn  = new PgsqlConnection(
			$this->config( array( 'host' => '10.9.8.7', 'sslmode' => 'verify-full' ) ),
			$this->breaker(),
			function () use ( &$calls ): PDO {
				++$calls;
				throw new PDOException( 'SQLSTATE[08006] [7] connection to server at "10.9.8.7" failed: FATAL: password authentication failed for user "nfields"' );
			},
			static function (): void {}
		);
		try {
			$this->assertFalse( $conn->ping() );
			$conn->transaction( static fn() => 1 );
			$this->fail( 'Expected an outage.' );
		} catch ( PgsqlUnavailableException $e ) {
			$this->assertStringNotContainsString( '10.9.8.7', $e->getMessage() );
			$this->assertStringNotContainsString( 'secret', $e->getMessage() );
		}
		$this->assertSame( 2, $calls, 'One attempt per call.' );
	}

	public function test_a_bad_statement_is_not_an_outage(): void {
		$c = $this->liveConfig();
		$b = $this->breaker();
		$conn = new PgsqlConnection( $c, $b );
		try {
			$conn->transaction( static fn( PDO $pdo ) => $pdo->query( 'SELEC 1' ) );
			$this->fail( 'Expected a syntax error.' );
		} catch ( PDOException $e ) {
			$this->assertSame( '42601', $e->errorInfo[0] ?? '' );
		}
		$b->recordFailure();
		$b->recordFailure();
		$this->assertTrue( $b->allow(), 'The syntax error was not counted.' );
		$this->assertTrue( $conn->ping(), 'The connection is still usable.' );
	}

	public function test_reads_and_rolls_back_inside_a_transaction(): void {
		$conn = new PgsqlConnection( $this->liveConfig(), $this->breaker() );
		$this->assertSame( 5, $conn->transaction( static fn( PDO $pdo ) => (int) $pdo->query( 'SELECT 5' )->fetchColumn() ) );
		try {
			$conn->transaction(
				static function ( PDO $pdo ): void {
					$pdo->exec( 'CREATE TEMP TABLE nfields_conn_t (a int)' );
					throw new RuntimeException( 'boom' );
				}
			);
		} catch ( RuntimeException ) {
			$this->assertSame( 0, $conn->transaction( static fn( PDO $pdo ) => (int) $pdo->query( "SELECT count(*) FROM pg_tables WHERE tablename = 'nfields_conn_t'" )->fetchColumn() ) );
		}
		$this->assertNotNull( $conn->latencyMs() );
	}

	public function test_session_settings_are_local_to_the_transaction(): void {
		$conn = new PgsqlConnection( $this->liveConfig( array( 'statementTimeoutMs' => 1234 ) ), $this->breaker() );
		$in   = $conn->transaction( static fn( PDO $pdo ) => (string) $pdo->query( 'SHOW statement_timeout' )->fetchColumn() );
		$this->assertSame( '1234ms', $in );
		$out = $conn->transaction(
			static function ( PDO $pdo ): string {
				return (string) $pdo->query( "SELECT current_setting('search_path')" )->fetchColumn();
			}
		);
		$this->assertStringStartsWith( 'public', $out );
	}

	public function test_statement_timeout_drill(): void {
		$b    = $this->breaker();
		$conn = new PgsqlConnection( $this->liveConfig( array( 'statementTimeoutMs' => 100 ) ), $b );
		$t    = microtime( true );
		try {
			$conn->transaction( static fn( PDO $pdo ) => $pdo->query( 'SELECT pg_sleep(3)' ) );
			$this->fail( 'Expected a timeout.' );
		} catch ( PgsqlUnavailableException $e ) {
			$this->assertFalse( $e->circuitOpen );
		}
		$this->assertLessThan( 1.5, microtime( true ) - $t, 'The statement was cut at the timeout.' );
		$this->assertTrue( $conn->ping(), 'A timeout leaves a working connection after reconnecting.' );
		$b2 = $this->breaker();
		$c2 = new PgsqlConnection( $this->liveConfig( array( 'statementTimeoutMs' => 100 ) ), $b2 );
		for ( $i = 0; $i < 3; $i++ ) {
			try {
				$c2->transaction( static fn( PDO $pdo ) => $pdo->query( 'SELECT pg_sleep(1)' ) );
			} catch ( PgsqlUnavailableException ) {
				continue;
			}
		}
		$this->assertFalse( $b2->allow(), 'Repeated timeouts open the breaker.' );
	}

	public function test_killed_connection_drill_reconnects(): void {
		$b     = $this->breaker();
		$conn  = new PgsqlConnection( $this->liveConfig(), $b, null, static function (): void {} );
		$pid   = $conn->transaction( static fn( PDO $pdo ) => (int) $pdo->query( 'SELECT pg_backend_pid()' )->fetchColumn() );
		$cfg   = $this->liveConfig();
		$admin = new PDO( $cfg->dsn(), $cfg->user, $cfg->password(), array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$admin->query( 'SELECT pg_terminate_backend(' . $pid . ')' )->fetchColumn();
		usleep( 100000 );
		// Dropped while idle: nothing had run, so the same call reconnects and the breaker counts nothing.
		$new = $conn->transaction( static fn( PDO $pdo ) => (int) $pdo->query( 'SELECT pg_backend_pid()' )->fetchColumn() );
		$this->assertNotSame( $pid, $new, 'The call opened a new connection.' );
		$b->recordFailure();
		$b->recordFailure();
		$this->assertTrue( $b->allow(), 'The idle drop was not counted: two more failures stay under the threshold.' );
		$b->recordSuccess();
		// Dropped in the middle of work: that surfaces (a retry could run the work twice), and the next call reconnects.
		try {
			$conn->transaction( static fn( PDO $pdo ) => $pdo->query( 'SELECT pg_terminate_backend(pg_backend_pid())' )->fetchColumn() );
			$this->fail( 'Expected the dropped link to surface.' );
		} catch ( PgsqlUnavailableException ) {
			$this->assertTrue( true );
		}
		$this->assertNotSame( $new, $conn->transaction( static fn( PDO $pdo ) => (int) $pdo->query( 'SELECT pg_backend_pid()' )->fetchColumn() ) );
	}

	public function test_nothing_listens_drill_is_fast_and_the_breaker_recovers_when_the_server_returns(): void {
		$live = $this->liveConfig();
		$dead = $this->config( array( 'port' => 1, 'user' => $live->user, 'password' => $live->password() ) );
		$b    = $this->breaker();
		$conn = new PgsqlConnection( $dead, $b, null, static function (): void {} );
		$t    = microtime( true );
		for ( $i = 0; $i < 5; $i++ ) {
			try {
				$conn->ping();
			} catch ( PgsqlUnavailableException ) {
				continue;
			}
		}
		$this->assertLessThan( 3.0, microtime( true ) - $t );
		$this->assertFalse( $b->allow() );
		// The server comes back: a connection on the live config, same breaker, after the cooldown.
		$back = new PgsqlConnection( $live, $b );
		$this->now += 11;
		$this->assertTrue( $back->ping() );
		$this->assertTrue( $b->allow() );
		$this->assertFalse( $b->isOpen() );
	}

	public function test_user_data_in_a_constraint_error_is_not_an_outage(): void {
		$b    = $this->breaker();
		$conn = new PgsqlConnection( $this->liveConfig(), $b );
		$run  = static function ( PDO $pdo ): void {
			$pdo->exec( 'CREATE TEMP TABLE nfields_conn_u (slug text PRIMARY KEY)' );
			$pdo->exec( "INSERT INTO nfields_conn_u VALUES ('terminating connection')" );
			$pdo->exec( "INSERT INTO nfields_conn_u VALUES ('terminating connection')" );
		};
		for ( $i = 0; $i < 4; $i++ ) {
			try {
				$conn->transaction( $run );
				$this->fail( 'Expected a unique violation.' );
			} catch ( PDOException $e ) {
				$this->assertSame( '23505', $e->errorInfo[0] ?? '' );
			}
		}
		$this->assertTrue( $b->allow(), 'SQL errors never open the breaker.' );
	}

	public function test_remote_hosts_need_a_verifying_sslmode(): void {
		$this->expectException( InvalidArgumentException::class );
		new PgsqlConfig( 'db.example.test', 'nfields', 'nfields', 'x', 5432, 'require' );
	}
}

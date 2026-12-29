<?php
/**
 * Cold-work policy: scope, anonymity, timeout setting and error detection (WP 3.9e2).
 *
 * @package NF
 */

use NFields\Query\ColdWork;

/**
 * ColdWork decides who runs under the statement timeout.
 */
class ColdWorkTest extends WP_UnitTestCase {

	/**
	 * Restore detection.
	 */
	public function tear_down(): void {
		ColdWork::forceAnonymous( null );
		parent::tear_down();
	}

	/**
	 * CLI requests are exempt; scope marks a held slot and unwinds on error.
	 *
	 * @throws \RuntimeException Never; the scope's own exception is caught.
	 */
	public function test_scope_and_cli_exemption(): void {
		$this->assertFalse( ColdWork::anonymousWeb() );
		$this->assertSame( 0, ColdWork::timeoutMs() );
		$this->assertFalse( ColdWork::held() );
		$this->assertSame( 250, ColdWork::scope( static fn(): int => ColdWork::timeoutMs() ) );
		try {
			ColdWork::scope( static fn() => throw new \RuntimeException( 'x' ) );
		} catch ( \RuntimeException ) {
			$this->assertFalse( ColdWork::held() );
		}
	}

	/**
	 * Anonymous web requests get the filterable timeout; 0 disables it.
	 */
	public function test_timeout_is_filterable(): void {
		ColdWork::forceAnonymous( true );
		$this->assertSame( 250, ColdWork::timeoutMs() );
		add_filter( 'nfields/rest/statement_timeout_ms', static fn(): int => 80 );
		$this->assertSame( 80, ColdWork::timeoutMs() );
		add_filter( 'nfields/rest/statement_timeout_ms', static fn(): int => 0, 20 );
		$this->assertSame( 0, ColdWork::timeoutMs() );
	}

	/**
	 * MySQL and MariaDB timeout messages are recognised; other errors are not.
	 */
	public function test_is_timeout(): void {
		$this->assertTrue( ColdWork::isTimeout( 'Query execution was interrupted, maximum statement execution time exceeded' ) );
		$this->assertTrue( ColdWork::isTimeout( 'Query execution was interrupted (max_statement_time exceeded)' ) );
		$this->assertFalse( ColdWork::isTimeout( "Table 'x' doesn't exist" ) );
	}
}

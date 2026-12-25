<?php
/**
 * Backend choice for nf_db().
 *
 * @package NF
 */

use NF\Backend\BackendFactory;
use NF\Backend\MysqlBackend;
use NF\Backend\PgsqlBackend;
use PHPUnit\Framework\TestCase;

/**
 * MySQL unless the NF_PGSQL_* constants configure PostgreSQL. Constants cannot be undefined, so the PostgreSQL cases run in their own process.
 */
class BackendFactoryTest extends TestCase {

	/**
	 * Forget the cached choice.
	 */
	protected function setUp(): void {
		BackendFactory::reset();
	}

	/**
	 * No constants: MySQL, and no migrator.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_mysql_without_constants(): void {
		$this->assertFalse( BackendFactory::isPgsql() );
		$this->assertInstanceOf( MysqlBackend::class, BackendFactory::create() );
		$this->assertNull( BackendFactory::migrator() );
	}

	/**
	 * Constants set: the PostgreSQL backend, built without connecting.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_pgsql_with_constants(): void {
		define( 'NF_PGSQL_HOST', '127.0.0.1' );
		define( 'NF_PGSQL_DBNAME', 'nf' );
		define( 'NF_PGSQL_USER', 'nf' );
		define( 'NF_PGSQL_PASSWORD', 'secret' );
		$this->assertTrue( BackendFactory::isPgsql() );
		$backend = BackendFactory::create();
		$this->assertInstanceOf( PgsqlBackend::class, $backend );
		$this->assertSame( 'pgsql', $backend->name() );
	}

	/**
	 * An unsafe setting throws instead of falling back to MySQL.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_bad_setting_throws(): void {
		define( 'NF_PGSQL_HOST', 'db.example.com' );
		define( 'NF_PGSQL_DBNAME', 'nf' );
		define( 'NF_PGSQL_USER', 'nf' );
		define( 'NF_PGSQL_PASSWORD', 'secret' );
		define( 'NF_PGSQL_SSLMODE', 'disable' );
		$this->expectException( InvalidArgumentException::class );
		BackendFactory::create();
	}
}

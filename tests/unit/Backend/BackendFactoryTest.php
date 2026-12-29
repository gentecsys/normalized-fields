<?php
/**
 * Backend choice for nfields_db().
 *
 * @package NF
 */

use NFields\Backend\BackendFactory;
use NFields\Backend\MysqlBackend;
use NFields\Backend\PgsqlBackend;
use PHPUnit\Framework\TestCase;

/**
 * MySQL unless the NFIELDS_PGSQL_* constants configure PostgreSQL. Constants cannot be undefined, so the PostgreSQL cases run in their own process.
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
		define( 'NFIELDS_PGSQL_HOST', '127.0.0.1' );
		define( 'NFIELDS_PGSQL_DBNAME', 'nfields' );
		define( 'NFIELDS_PGSQL_USER', 'nfields' );
		define( 'NFIELDS_PGSQL_PASSWORD', 'secret' );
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
		define( 'NFIELDS_PGSQL_HOST', 'db.example.com' );
		define( 'NFIELDS_PGSQL_DBNAME', 'nfields' );
		define( 'NFIELDS_PGSQL_USER', 'nfields' );
		define( 'NFIELDS_PGSQL_PASSWORD', 'secret' );
		define( 'NFIELDS_PGSQL_SSLMODE', 'disable' );
		$this->expectException( InvalidArgumentException::class );
		BackendFactory::create();
	}
}

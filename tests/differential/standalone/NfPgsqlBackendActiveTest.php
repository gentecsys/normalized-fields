<?php
/**
 * Guards the PostgreSQL differential run: when NFIELDS_DIFF_PGSQL is set, NF's tables must really be on PostgreSQL, so a
 * zero-diff result cannot come from a silent fall back to MySQL.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

use NFields\Backend\PgsqlBackend;
use PHPUnit\Framework\TestCase;

final class NfPgsqlBackendActiveTest extends TestCase {

	public function test_nfields_tables_are_on_postgresql(): void {
		if ( '1' !== getenv( 'NFIELDS_DIFF_PGSQL' ) ) {
			$this->markTestSkipped( 'Not a PostgreSQL differential run.' );
		}
		$this->assertInstanceOf( PgsqlBackend::class, nfields_db() );
		$this->assertTrue( \NFields\Install\Upgrader::isCurrent() );
	}
}

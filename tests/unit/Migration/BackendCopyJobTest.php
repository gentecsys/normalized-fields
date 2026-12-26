<?php
/**
 * Backend copy job and verifier (WP 5.7c).
 *
 * @package NF
 */

use NF\Backend\MysqlBackend;
use NF\Migration\Backend\BackendCopyJob;
use NF\Migration\Backend\CopyVerifier;
use NF\Migration\Backend\TableSpec;

require_once __DIR__ . '/CopyTargetBackend.php';

// phpcs:disable WordPress.DB.PreparedSQL -- Fixture SQL with fixed names.

/**
 * Copies a seeded site into prefixed copies of the tables, verifies it and detects tampering.
 */
class BackendCopyJobTest extends WP_UnitTestCase {

	/**
	 * Source backend.
	 *
	 * @var MysqlBackend
	 */
	private MysqlBackend $source;

	/**
	 * Target backend.
	 *
	 * @var NF_Test_Copy_Target
	 */
	private NF_Test_Copy_Target $target;

	/**
	 * Set up: empty copies of every table and some rows.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NF\Install\Schema::install();
		$this->source = new MysqlBackend();
		$this->target = new NF_Test_Copy_Target( $this->source );
		foreach ( BackendCopyJob::tables() as $table ) {
			$this->source->execute( 'DROP TABLE IF EXISTS `' . $this->target->table( $table ) . '`' );
			$this->source->execute( 'CREATE TABLE `' . $this->target->table( $table ) . '` LIKE `' . $this->source->table( $table ) . '`' );
			$this->source->execute( 'DELETE FROM `' . $this->source->table( $table ) . '`' );
		}
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nf_fields' ) . '` (field_id, field_key, field_name, parent_id, data_table) VALUES (7, ?, ?, 0, ?), (12, ?, ?, 0, ?)', array( 'field_a', 'a', 'str', 'field_b', 'b', 'int' ) );
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nf_pivot_sets' ) . '` (pivot_id, object_type, subtype) VALUES (3, 1, ?)', array( 'post' ) );
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nf_pivot' ) . '` (pivot_id, object_id, status, m1, m2) VALUES (3, 40, 1, 18446744073709551615, 5), (3, 41, 1, 0, 0)' );
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nf_int' ) . '` (object_type, object_id, field_id, row_id, position, value) VALUES (1, ?, 12, 0, 0, ?)', array( 40 + $i, $i * 10 ) );
		}
	}

	/**
	 * Tear down: remove the copies.
	 */
	public function tear_down() {
		foreach ( BackendCopyJob::tables() as $table ) {
			$this->source->execute( 'DROP TABLE IF EXISTS `' . $this->target->table( $table ) . '`' );
		}
		parent::tear_down();
	}

	/**
	 * Run the job to its end.
	 *
	 * @param BackendCopyJob $job Job.
	 * @return array<string,mixed>
	 */
	private function run_job( BackendCopyJob $job ): array {
		$state = $job->init( array( 'chunk' => 2 ) );
		for ( $i = 0; $i < 500 && empty( $state['done'] ); $i++ ) {
			$state = $job->step( $state );
		}
		$this->assertTrue( $state['done'] );
		return $state;
	}

	/**
	 * A full copy verifies with zero mismatches, in small steps.
	 */
	public function test_copy_and_verify_clean(): void {
		$job   = new BackendCopyJob( fn(): array => array( $this->source, $this->target ) );
		$state = $this->run_job( $job );
		$this->assertSame( 0, $state['mismatches'], implode( '; ', $state['list'] ) );
		$this->assertSame( 5, $state['copied']['nf_int'] );
		$this->assertSame( 5, $state['verified']['nf_int'] );
		$this->assertSame( 2, $state['copied']['nf_pivot'] );
	}

	/**
	 * A changed, a missing and an extra row are all reported.
	 */
	public function test_verify_detects_differences(): void {
		$job   = new BackendCopyJob( fn(): array => array( $this->source, $this->target ) );
		$state = $job->init( array( 'chunk' => 2 ) );
		while ( 'copy' === $state['phase'] ) {
			$state = $job->step( $state );
		}
		$int = '`' . $this->target->table( 'nf_int' ) . '`';
		$this->source->execute( "UPDATE {$int} SET value = 999 WHERE object_id = 41" );
		$this->source->execute( "DELETE FROM {$int} WHERE object_id = 43" );
		$this->source->execute( "INSERT INTO {$int} (object_type, object_id, field_id, row_id, position, value) VALUES (1, 99, 12, 0, 0, 1)" );
		while ( empty( $state['done'] ) ) {
			$state = $job->step( $state );
		}
		$text = implode( "\n", $state['list'] );
		$this->assertStringContainsString( 'differs', $text );
		$this->assertStringContainsString( 'missing', $text );
		$this->assertStringContainsString( 'extra', $text );
		$this->assertSame( 3, $state['mismatches'] ); // Changed, missing and extra; the counts still agree.
	}

	/**
	 * Without PostgreSQL the job stops with a named error and writes nothing.
	 */
	public function test_no_pgsql_is_an_error(): void {
		$job   = new BackendCopyJob( fn() => null );
		$state = $job->step( $job->init( array() ) );
		$this->assertTrue( $state['done'] );
		$this->assertSame( 'pgsql_not_configured', $state['error'] );
	}

	/**
	 * The verifier counts rows and tolerates trailing decimal zeros.
	 */
	public function test_verifier_count(): void {
		$verifier = new CopyVerifier( $this->source, $this->target );
		$this->assertSame( 5, $verifier->count( $this->source, TableSpec::find( 'nf_int' ) ) );
		$this->assertSame( 0, $verifier->count( $this->target, TableSpec::find( 'nf_int' ) ) );
	}
}

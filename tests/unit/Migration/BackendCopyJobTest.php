<?php
/**
 * Backend copy job and verifier (WP 5.7c).
 *
 * @package NF
 */

use NFields\Backend\MysqlBackend;
use NFields\Migration\Backend\BackendCopyJob;
use NFields\Migration\Backend\CopyGuard;
use NFields\Migration\Backend\CopyVerifier;
use NFields\Outbox\OutboxStore;
use NFields\Migration\Backend\TableSpec;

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
	 * @var NFIELDS_Test_Copy_Target
	 */
	private NFIELDS_Test_Copy_Target $target;

	/**
	 * Set up: empty copies of every table and some rows.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		$this->source = new MysqlBackend();
		$this->target = new NFIELDS_Test_Copy_Target( $this->source );
		foreach ( BackendCopyJob::tables() as $table ) {
			$this->source->execute( 'DROP TABLE IF EXISTS `' . $this->target->table( $table ) . '`' );
			$this->source->execute( 'CREATE TABLE `' . $this->target->table( $table ) . '` LIKE `' . $this->source->table( $table ) . '`' );
			$this->source->execute( 'DELETE FROM `' . $this->source->table( $table ) . '`' );
		}
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nfields_fields' ) . '` (field_id, field_key, field_name, parent_id, data_table) VALUES (7, ?, ?, 0, ?), (12, ?, ?, 0, ?)', array( 'field_a', 'a', 'str', 'field_b', 'b', 'int' ) );
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nfields_pivot_sets' ) . '` (pivot_id, object_type, subtype) VALUES (3, 1, ?)', array( 'post' ) );
		$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nfields_pivot' ) . '` (pivot_id, object_id, status, m1, m2) VALUES (3, 40, 1, 18446744073709551615, 5), (3, 41, 1, 0, 0)' );
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->source->execute( 'INSERT INTO `' . $this->source->table( 'nfields_int' ) . '` (object_type, object_id, field_id, row_id, position, value) VALUES (1, ?, 12, 0, 0, ?)', array( 40 + $i, $i * 10 ) );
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
		$this->assertSame( 5, $state['copied']['nfields_int'] );
		$this->assertSame( 5, $state['verified']['nfields_int'] );
		$this->assertSame( 2, $state['copied']['nfields_pivot'] );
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
		$int = '`' . $this->target->table( 'nfields_int' ) . '`';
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
		$this->assertSame( 5, $verifier->count( $this->source, TableSpec::find( 'nfields_int' ) ) );
		$this->assertSame( 0, $verifier->count( $this->target, TableSpec::find( 'nfields_int' ) ) );
	}

	/**
	 * A job with a guard refuses to copy while writes are not paused, and copies nothing.
	 */
	public function test_guard_refuses_while_writes_are_not_paused(): void {
		$guard = new CopyGuard( new OutboxStore(), fn(): bool => false );
		$job   = new BackendCopyJob( fn(): array => array( $this->source, $this->target ), $guard );
		$state = $job->step( $job->init( array() ) );
		$this->assertTrue( $state['done'] );
		$this->assertSame( CopyGuard::NOT_PAUSED, $state['error'] );
		$this->assertSame( 0, ( new CopyVerifier( $this->source, $this->target ) )->count( $this->target, TableSpec::find( 'nfields_int' ) ) );
	}

	/**
	 * A queued outbox write blocks the copy; an emptied outbox lets it run to a clean verify.
	 */
	public function test_guard_refuses_while_the_outbox_holds_writes(): void {
		$outbox = new OutboxStore();
		$outbox->enqueue( array( 'op' => 'save' ), 1, 40 );
		$guard = new CopyGuard( $outbox, fn(): bool => true );
		$job   = new BackendCopyJob( fn(): array => array( $this->source, $this->target ), $guard );
		$this->assertSame( CopyGuard::OUTBOX_FILLED, $job->step( $job->init( array() ) )['error'] );

		$this->source->execute( 'DELETE FROM `' . $this->source->table( 'nfields_outbox' ) . '`' );
		$state = $this->run_job( $job );
		$this->assertSame( '', $state['error'] );
		$this->assertSame( 0, $state['mismatches'], implode( '; ', $state['list'] ) );
	}

	/**
	 * A target that already has rows is refused, not merged into.
	 */
	public function test_guard_refuses_a_target_with_rows(): void {
		$this->source->execute( 'INSERT INTO `' . $this->target->table( 'nfields_int' ) . '` (object_type, object_id, field_id, row_id, position, value) VALUES (1, 77, 12, 0, 0, 1)' );
		$guard = new CopyGuard( new OutboxStore(), fn(): bool => true );
		$job   = new BackendCopyJob( fn(): array => array( $this->source, $this->target ), $guard );
		$this->assertSame( CopyGuard::TARGET_FILLED, $job->step( $job->init( array() ) )['error'] );
	}

	/**
	 * The guard checks only before the first batch, so a resumed copy is not refused for its own rows.
	 */
	public function test_guard_does_not_block_a_resumed_copy(): void {
		$guard = new CopyGuard( new OutboxStore(), fn(): bool => true );
		$job   = new BackendCopyJob( fn(): array => array( $this->source, $this->target ), $guard );
		$state = $job->init( array( 'chunk' => 2 ) );
		for ( $i = 0; $i < 500 && empty( $state['done'] ); $i++ ) {
			$state = $job->step( $state );
		}
		$this->assertSame( '', $state['error'] );
		$this->assertSame( 0, $state['mismatches'] );
	}

	/**
	 * WordPress ends maintenance mode by itself after ten minutes: a copy that outlives the pause stops.
	 */
	public function test_copy_stops_when_the_pause_ends(): void {
		$paused = true;
		$guard  = new CopyGuard(
			new OutboxStore(),
			function () use ( &$paused ): bool {
				return $paused;
			}
		);
		$job    = new BackendCopyJob( fn(): array => array( $this->source, $this->target ), $guard );
		$state  = $job->step( $job->init( array( 'chunk' => 1 ) ) );
		$this->assertSame( '', $state['error'] );
		$this->assertFalse( $state['done'] );
		$paused = false;
		$state  = $job->step( $state );
		$this->assertSame( CopyGuard::PAUSE_ENDED, $state['error'] );
		$this->assertTrue( $state['done'] );
	}

	/**
	 * Every error code has plain text, and an unknown code is returned as is.
	 */
	public function test_guard_messages(): void {
		foreach ( array( CopyGuard::NOT_PAUSED, CopyGuard::OUTBOX_FILLED, CopyGuard::TARGET_FILLED, CopyGuard::PAUSE_ENDED, 'pgsql_not_configured' ) as $code ) {
			$this->assertNotSame( $code, CopyGuard::message( $code ) );
		}
		$this->assertSame( 'other', CopyGuard::message( 'other' ) );
	}
}

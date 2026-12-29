<?php
/**
 * Back-fill on demote and wp nfields stage (WP 3.18).
 *
 * @package NF
 */

use NFields\Core\Ownership;
use NFields\Core\Stage;
use NFields\Core\StageCommand;
use NFields\Migration\BackFill;

require_once dirname( __DIR__ ) . '/Core/JobCommandTestCli.php';

/**
 * Moving a collection back to ACF writes NF's values to ACF's rows first, and stores the stage only when clean.
 */
class BackFillTest extends WP_UnitTestCase {

	/**
	 * Ownership: every field is in group_bf.
	 *
	 * @var Ownership
	 */
	private Ownership $owner;

	/**
	 * Values NF answers, by object and field name: [held, value].
	 *
	 * @var array<string,array<string,array{0:bool,1:mixed}>>
	 */
	private array $nf = array();

	/**
	 * Values in ACF's rows, by object and field name: [held, value].
	 *
	 * @var array<string,array<string,array{0:bool,1:mixed}>>
	 */
	private array $acf = array();

	/**
	 * Writes made: "object field".
	 *
	 * @var string[]
	 */
	private array $writes = array();

	/**
	 * Whether writes ran with the bridge paused.
	 *
	 * @var bool
	 */
	private bool $paused = false;

	/**
	 * Bridge site, group_bf at read-nf.
	 */
	public function set_up() {
		parent::set_up();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		update_option( Ownership::MODE_OPTION, 'bridge' );
		update_option( Ownership::STAGES_OPTION, array( 'group_bf' => Stage::ReadNf->value ) );
		$this->owner   = new Ownership( static fn(): string => 'group_bf' );
		$this->nfields = array();
		$this->acf     = array();
		$this->writes  = array();
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		delete_option( Ownership::MODE_OPTION );
		delete_option( Ownership::STAGES_OPTION );
		parent::tear_down();
	}

	/**
	 * A back-fill over closures: reads answer from NF while the collection is owned, from ACF's rows otherwise.
	 *
	 * @param bool $fail Writes throw.
	 * @return BackFill
	 */
	private function backfill( bool $fail = false ): BackFill {
		$fields = array(
			array(
				'key'  => 'field_bf_a',
				'name' => 'a',
			),
			array(
				'key'  => 'field_bf_b',
				'name' => 'b',
			),
			array( 'key' => '' ),
		);
		return new BackFill(
			$this->owner,
			static fn(): array => $fields,
			fn(): array => array_values( array_unique( array_merge( array_keys( $this->nfields ), array_keys( $this->acf ) ) ) ),
			function ( int|string $id, array $field ): array {
				$side = $this->owner->stage( 'group_bf' )->ownsValues() ? $this->nfields : $this->acf;
				return $side[ $id ][ $field['name'] ] ?? array( false, null );
			},
			function ( int|string $id, array $field, mixed $value ) use ( $fail ): void {
				if ( $fail ) {
					throw new RuntimeException( 'write failed' );
				}
				$this->assertTrue( $this->paused, 'Bridge paused.' );
				$this->writes[]                     = $id . ' ' . $field['name'];
				$this->acf[ $id ][ $field['name'] ] = array( true, $value );
			},
			function ( int|string $id, array $field ): void {
				$this->writes[] = $id . ' -' . $field['name'];
				unset( $this->acf[ $id ][ $field['name'] ] );
			},
			function ( Closure $callback ): mixed {
				$this->paused = true;
				try {
					return $callback();
				} finally {
					$this->paused = false;
				}
			}
		);
	}

	/**
	 * Only differing values are written; a clean run stores the stage; a second run finds nothing.
	 */
	public function test_writes_differences_and_moves(): void {
		$this->nfields = array(
			'1'      => array(
				'a' => array( true, 'new' ),
				'b' => array( true, array( 'x' => '1' ) ),
			),
			'term_4' => array( 'a' => array( true, '' ) ),
		);
		$this->acf     = array(
			'1' => array(
				'a' => array( true, 'old' ),
				'b' => array( true, array( 'x' => 1 ) ),
			),
		);
		$dry           = $this->backfill()->run( 'group_bf', Stage::Shadow, true );
		$this->assertSame( 2, $dry['written'] );
		$this->assertFalse( $dry['applied'] );
		$this->assertSame( array(), $this->writes, 'Dry run writes nothing.' );
		$this->assertSame( Stage::ReadNf, $this->owner->stage( 'group_bf' ) );

		$report = $this->backfill()->run( 'group_bf', Stage::Verify );
		$this->assertSame( 2, $report['objects'] );
		$this->assertSame( 4, $report['fields'] );
		$this->assertSame( 2, $report['written'], 'b compares equal (1 and "1").' );
		$this->assertSame( array( '1 a', 'term_4 a' ), $this->writes );
		$this->assertTrue( $report['applied'] );
		$this->assertSame( Stage::Verify, $this->owner->stage( 'group_bf' ) );
		$this->assertSame( array( 'group_bf' => 'verify' ), get_option( Ownership::STAGES_OPTION ) );
		$this->assertSame( 'new', $this->acf['1']['a'][1] );
	}

	/**
	 * A field only in ACF's rows is reported and keeps the stage, unless deleting was asked for.
	 */
	public function test_missing_refuses_unless_deleted(): void {
		$this->nfields = array( '2' => array( 'a' => array( true, 'v' ) ) );
		$this->acf     = array(
			'2' => array(
				'a' => array( true, 'v' ),
				'b' => array( true, 'gone in NF' ),
			),
		);
		$report        = $this->backfill()->run( 'group_bf', Stage::Shadow );
		$this->assertSame( 1, $report['missing'] );
		$this->assertSame( 'missing', $report['list'][0]['kind'] );
		$this->assertFalse( $report['applied'] );
		$this->assertSame( Stage::ReadNf, $this->owner->stage( 'group_bf' ), 'Stage kept, in memory too.' );

		$report = $this->backfill()->run( 'group_bf', Stage::Shadow, false, true );
		$this->assertSame( 1, $report['deleted'] );
		$this->assertTrue( $report['applied'] );
		$this->assertSame( array( '2 -b' ), $this->writes );
	}

	/**
	 * Lists that hold nothing but differ in shape are written back; '' and null in them are the same.
	 */
	public function test_blank_lists_of_another_shape_are_written(): void {
		$this->nfields = array(
			'5' => array(
				'a' => array( true, array( array() ) ),
				'b' => array( true, array( array( 'x' => null ) ) ),
			),
		);
		$this->acf     = array(
			'5' => array(
				'a' => array( true, array( array( 'x' => '' ) ) ),
				'b' => array( true, array( array( 'x' => '' ) ) ),
			),
		);
		$report        = $this->backfill()->run( 'group_bf', Stage::Shadow );
		$this->assertSame( 1, $report['written'] );
		$this->assertSame( array( '5 a' ), $this->writes );
	}

	/**
	 * An empty value in ACF's rows with none in NF reads the same: not missing, nothing written.
	 */
	public function test_blank_acf_value_is_not_missing(): void {
		$this->acf = array(
			'7' => array(
				'a' => array( true, false ),
				'b' => array(
					true,
					array(
						'url'  => '',
						'rows' => array( null ),
					),
				),
			),
			'8' => array( 'a' => array( true, '0' ) ),
		);
		$report    = $this->backfill()->run( 'group_bf', Stage::Shadow );
		$this->assertSame( 1, $report['missing'], "'0' is a value." );
		$this->assertSame( 8, $report['list'][0]['object'] );
		$this->assertSame( array(), $this->writes );
	}

	/**
	 * A failed write keeps the stage.
	 */
	public function test_failure_keeps_stage(): void {
		$this->nfields = array( '3' => array( 'a' => array( true, 'v' ) ) );
		$errors        = 0;
		add_action(
			'nfields/backfill/error',
			static function () use ( &$errors ): void {
				++$errors;
			}
		);
		$report = $this->backfill( true )->run( 'group_bf', Stage::Shadow );
		$this->assertSame( 1, $report['failed'] );
		$this->assertSame( 1, $errors );
		$this->assertFalse( $report['applied'] );
		$this->assertSame( Stage::ReadNf, $this->owner->stage( 'group_bf' ) );
	}

	/**
	 * Which moves need a back-fill.
	 */
	public function test_needed(): void {
		$this->assertTrue( BackFill::needed( Stage::ReadNf, Stage::Shadow ) );
		$this->assertTrue( BackFill::needed( Stage::Standalone, Stage::Verify ) );
		$this->assertFalse( BackFill::needed( Stage::ReadNf, Stage::Standalone ) );
		$this->assertFalse( BackFill::needed( Stage::Shadow, Stage::ReadNf ) );
		$this->assertFalse( BackFill::available(), 'NF serves the ACF API in the test run.' );
	}

	/**
	 * Run the command and return its lines; an error ends it.
	 *
	 * @param string[]            $args  Arguments.
	 * @param array<string,mixed> $assoc Options.
	 * @param bool                $acf   Whether ACF counts as loaded.
	 * @return string[]
	 */
	private function cli( array $args, array $assoc = array(), bool $acf = true ): array {
		WP_CLI::$lines = array();
		$cmd           = new StageCommand( $this->owner, $this->backfill(), static fn(): array => array( 'group_bf', 'group_two' ), static fn(): bool => $acf );
		try {
			$cmd( $args, $assoc );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
		return WP_CLI::$lines;
	}

	/**
	 * Listing, promoting, demoting with and without ACF, --all and the stage check.
	 */
	public function test_stage_command(): void {
		$lines = $this->cli( array() );
		$this->assertSame( 'Site mode: bridge. Write-both: read-nf.', $lines[0] );
		$this->assertSame( 'group_bf  read-nf  ', $lines[1] );
		$this->assertSame( 'group_two  shadow  ', $lines[2] );

		$this->assertStringStartsWith( 'Error: Name a stage', $this->cli( array( 'group_bf', 'nope' ) )[0] );

		$lines = $this->cli( array( 'group_two', 'read-nf' ) );
		$this->assertSame( array( 'group_two: shadow -> read-nf.', 'Success: Done.' ), $lines );
		$this->assertSame( Stage::ReadNf, $this->owner->stage( 'group_two' ) );

		$lines = $this->cli( array( 'group_bf', 'shadow' ), array(), false );
		$this->assertStringStartsWith( 'Warning: group_bf: ACF is not active.', $lines[0] );
		$this->assertSame( 'Error: 1 collection(s) not moved.', $lines[1] );
		$this->assertSame( Stage::ReadNf, $this->owner->stage( 'group_bf' ) );

		$this->nfields = array( '5' => array( 'a' => array( true, 'edit' ) ) );
		$this->acf     = array( '5' => array( 'a' => array( true, 'stale' ) ) );
		$lines         = $this->cli( array( 'shadow' ), array( 'all' => true ) );
		$this->assertContains( '  object 5, field a: written', $lines );
		$this->assertContains( 'group_bf: 1 object(s), 2 value(s) compared, 1 written back to ACF, 0 deleted, 0 only in ACF, 0 failed.', $lines );
		$this->assertContains( 'group_bf: read-nf -> shadow.', $lines );
		$this->assertContains( 'group_two: read-nf -> shadow.', $lines, 'A collection holding nothing moves after an empty back-fill.' );
		$this->assertSame( 'edit', $this->acf['5']['a'][1] );
		$this->assertSame( Stage::Shadow, $this->owner->stage( 'group_bf' ) );

		$this->owner->setStage( 'group_bf', Stage::Standalone );
		$lines = $this->cli( array( 'group_bf', 'verify' ), array( 'skip-backfill' => true ), false );
		$this->assertSame( 'group_bf: standalone -> verify.', $lines[0] );
		$this->assertStringStartsWith( 'Warning: group_bf: moved without a back-fill.', $lines[1] );
	}
}

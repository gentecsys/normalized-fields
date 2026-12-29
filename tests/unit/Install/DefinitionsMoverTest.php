<?php
/**
 * Tests for the upgrade step that moves definitions out of options.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionStore;
use NFields\Install\DefinitionsMover;
use NFields\Install\Upgrader;

/**
 * Copies, verifies, then deletes the options; keeps them when anything fails.
 */
class DefinitionsMoverTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	private const OPTIONS = array(
		'nfields_collections',
		'nfields_post_types',
		'nfields_post_types_compiled',
		'nfields_post_types_flush',
		'nfields_taxonomies',
		'nfields_taxonomies_compiled',
		'nfields_taxonomies_flush',
		'nfields_options_pages',
	);

	/**
	 * Empty table, no options.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		foreach ( self::OPTIONS as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * Empty the table again.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * Remove the upgrade lock; its DDL may have committed it (see UpgraderTest::clear_lock()).
	 */
	private function clear_lock(): void {
		global $wpdb;
		delete_option( Upgrader::LOCK );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Write the options of an earlier version.
	 */
	private function seed(): void {
		update_option(
			'nfields_collections',
			array(
				'group_a' => array(
					'key'    => 'group_a',
					'title'  => 'A',
					'fields' => array(
						array(
							'key'  => 'field_x',
							'type' => 'text',
						),
					),
				),
			),
			false
		);
		update_option(
			'nfields_post_types',
			array(
				'book' => array(
					'active' => true,
					'labels' => array( 'name' => 'Books' ),
				),
				'old'  => array( 'active' => false ),
			),
			false
		);
		update_option( 'nfields_post_types_compiled', array( 'book' => array( 'public' => true ) ), true );
		update_option( 'nfields_post_types_flush', 1, false );
		update_option(
			'nfields_taxonomies',
			array(
				'genre' => array(
					'active'       => true,
					'object_types' => array( 'book' ),
				),
			),
			false
		);
		update_option( 'nfields_taxonomies_compiled', array( 'genre' => array() ), true );
		update_option( 'nfields_options_pages', array( 'site' => array( 'page_title' => 'Site' ) ), false );
	}

	/**
	 * A clean move: every definition arrives unchanged and the options are gone.
	 */
	public function test_clean_move(): void {
		$this->seed();
		$this->assertTrue( DefinitionsMover::pending() );

		$this->assertSame( 5, ( new DefinitionsMover() )->run() );

		$store = new DefinitionStore( nfields_db() );
		$this->assertSame( 'A', $store->get( DefinitionKind::Collection, 'group_a' )['settings']['title'] );
		$this->assertTrue( $store->get( DefinitionKind::PostType, 'book' )['active'] );
		$this->assertFalse( $store->get( DefinitionKind::PostType, 'old' )['active'] );
		$this->assertSame( array( 'book' ), $store->get( DefinitionKind::Taxonomy, 'genre' )['settings']['object_types'] );
		$this->assertSame( 'Site', $store->get( DefinitionKind::OptionsPage, 'site' )['settings']['page_title'] );
		foreach ( self::OPTIONS as $name ) {
			$this->assertFalse( get_option( $name, false ), $name );
		}
		$this->assertFalse( DefinitionsMover::pending() );
	}

	/**
	 * A failed write keeps every option and throws, so the upgrade is recorded as failed.
	 */
	public function test_partial_failure_keeps_the_options(): void {
		$this->seed();
		$options                           = get_option( 'nfields_post_types' );
		$options[ str_repeat( 'k', 192 ) ] = array( 'active' => true );
		update_option( 'nfields_post_types', $options, false );

		try {
			( new DefinitionsMover() )->run();
			$this->fail( 'Expected a RuntimeException.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'post_type', $e->getMessage() );
		}
		foreach ( array( 'nfields_collections', 'nfields_post_types', 'nfields_post_types_compiled', 'nfields_taxonomies', 'nfields_options_pages' ) as $name ) {
			$this->assertNotFalse( get_option( $name, false ), $name );
		}
	}

	/**
	 * After a failure is fixed, the next run finishes the job and a third run does nothing.
	 */
	public function test_rerun_finishes_and_is_idempotent(): void {
		$this->seed();
		$options                           = get_option( 'nfields_post_types' );
		$options[ str_repeat( 'k', 192 ) ] = array( 'active' => true );
		update_option( 'nfields_post_types', $options, false );
		try {
			( new DefinitionsMover() )->run();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		unset( $options[ str_repeat( 'k', 192 ) ] );
		update_option( 'nfields_post_types', $options, false );

		( new DefinitionsMover() )->run();
		$this->assertFalse( DefinitionsMover::pending() );
		$this->assertCount( 2, ( new DefinitionStore( nfields_db() ) )->all( DefinitionKind::PostType ) );

		$this->assertSame( 0, ( new DefinitionsMover() )->run() );
		$this->assertCount( 2, ( new DefinitionStore( nfields_db() ) )->all( DefinitionKind::PostType ) );
	}

	/**
	 * A definition already in the table is newer than the option and is not overwritten.
	 */
	public function test_table_row_wins_over_a_stale_option(): void {
		$this->seed();
		$store = new DefinitionStore( nfields_db() );
		$store->put(
			DefinitionKind::Collection,
			'group_a',
			array(
				'key'   => 'group_a',
				'title' => 'Newer',
			)
		);

		( new DefinitionsMover() )->run();

		$this->assertSame( 'Newer', $store->get( DefinitionKind::Collection, 'group_a' )['settings']['title'] );
		$this->assertFalse( get_option( 'nfields_collections', false ) );
	}

	/**
	 * The upgrade runs the move and raises the version; a failed move leaves the version behind.
	 */
	public function test_upgrade_runs_the_move(): void {
		$this->seed();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION - 1 );
		$this->clear_lock();

		$upgrader = new Upgrader();
		$this->assertTrue( $upgrader->maybe_upgrade() );
		$this->assertSame( Upgrader::SCHEMA_VERSION, (int) get_option( Upgrader::OPTION ) );
		$this->assertFalse( DefinitionsMover::pending() );
		$this->assertNotNull( ( new DefinitionStore( nfields_db() ) )->get( DefinitionKind::PostType, 'book' ) );
		$this->clear_lock();
	}

	/**
	 * Health lists where definitions are stored.
	 */
	public function test_locations(): void {
		$this->seed();
		$where = DefinitionsMover::locations();
		$this->assertContains( 'nfields_post_types', $where['options'] );
		$this->assertSame( array(), $where['table'] );
		( new DefinitionsMover() )->run();
		$where = DefinitionsMover::locations();
		$this->assertSame( array(), $where['options'] );
		$this->assertContains( 'post_type', $where['table'] );
	}
}

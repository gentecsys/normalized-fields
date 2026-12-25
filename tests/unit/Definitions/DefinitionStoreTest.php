<?php
/**
 * Definitions table and store (WP 4.25a), on the MySQL backend.
 *
 * @package NF
 */

use NF\Definitions\DefinitionKind;
use NF\Definitions\DefinitionStore;
use NF\Install\Upgrader;

/**
 * Put, get, delete, allActive, nested settings and the version token.
 */
class DefinitionStoreTest extends WP_UnitTestCase {

	/**
	 * Store under test.
	 *
	 * @var DefinitionStore
	 */
	private DefinitionStore $store;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NF\Install\Schema::install();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$db = nf_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nf_definitions' ) );
		$db->execute( 'DELETE FROM ' . $db->table( 'nf_meta' ) . ' WHERE meta_key = ?', array( DefinitionStore::VERSION_KEY ) );
		$this->store = new DefinitionStore( $db );
	}

	/**
	 * A definition reads back as the array that was saved, integer keys and nesting included.
	 */
	public function test_settings_round_trip(): void {
		$settings = array(
			'label'  => 'Événement "ü" / <b>',
			'public' => true,
			'count'  => 3,
			'ratio'  => 1.5,
			'none'   => null,
			'labels' => array(
				'name'  => 'Events',
				'items' => array( 'a', 'b' ),
			),
			'by_id'  => array(
				7 => 'seven',
				2 => 'two',
			),
			'empty'  => array(),
		);
		$this->assertTrue( $this->store->put( DefinitionKind::PostType, 'event', $settings, true, 5 ) );
		$row = $this->store->get( DefinitionKind::PostType, 'event' );
		$this->assertSame( $settings, $row['settings'] );
		$this->assertTrue( $row['active'] );
		$this->assertSame( 5, $row['updated_by'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['updated'] );
	}

	/**
	 * Put replaces, delete removes, kinds do not mix.
	 */
	public function test_put_get_delete(): void {
		$this->assertNull( $this->store->get( DefinitionKind::Taxonomy, 'genre' ) );
		$this->store->put( DefinitionKind::Taxonomy, 'genre', array( 'v' => 1 ) );
		$this->store->put( DefinitionKind::Taxonomy, 'genre', array( 'v' => 2 ), false );
		$this->store->put( DefinitionKind::PostType, 'genre', array( 'v' => 3 ) );
		$this->assertSame( array( 'v' => 2 ), $this->store->get( DefinitionKind::Taxonomy, 'genre' )['settings'] );
		$this->assertFalse( $this->store->get( DefinitionKind::Taxonomy, 'genre' )['active'] );
		$this->assertCount( 1, $this->store->all( DefinitionKind::Taxonomy ) );
		$this->assertTrue( $this->store->delete( DefinitionKind::Taxonomy, 'genre' ) );
		$this->assertFalse( $this->store->delete( DefinitionKind::Taxonomy, 'genre' ), 'Nothing left to delete.' );
		$this->assertNull( $this->store->get( DefinitionKind::Taxonomy, 'genre' ) );
		$this->assertNotNull( $this->store->get( DefinitionKind::PostType, 'genre' ) );
	}

	/**
	 * The allActive() read returns every kind in one call and leaves inactive rows out.
	 */
	public function test_all_active_groups_by_kind(): void {
		$this->store->put( DefinitionKind::PostType, 'b', array( 'n' => 'b' ) );
		$this->store->put( DefinitionKind::PostType, 'a', array( 'n' => 'a' ) );
		$this->store->put( DefinitionKind::PostType, 'off', array( 'n' => 'off' ), false );
		$this->store->put( DefinitionKind::Collection, 'group_1', array( 'title' => 'One' ) );
		$all = $this->store->allActive();
		$this->assertSame( array( 'collection', 'post_type', 'taxonomy', 'options_page' ), array_keys( $all ) );
		$this->assertSame( array( 'a', 'b' ), array_keys( $all['post_type'] ) );
		$this->assertSame( array( 'group_1' ), array_keys( $all['collection'] ) );
		$this->assertSame( array(), $all['taxonomy'] );
		$this->assertSame( array( 'a', 'b', 'off' ), array_keys( $this->store->all( DefinitionKind::PostType ) ) );
	}

	/**
	 * Every write changes the version token; a failed delete does not.
	 */
	public function test_version_changes_on_every_write(): void {
		$this->assertSame( '', $this->store->version() );
		$this->store->put( DefinitionKind::OptionsPage, 'site', array() );
		$one = $this->store->version();
		$this->assertNotSame( '', $one );
		$this->store->put( DefinitionKind::OptionsPage, 'site', array() );
		$two = $this->store->version();
		$this->assertNotSame( $one, $two );
		$this->store->delete( DefinitionKind::OptionsPage, 'missing' );
		$this->assertSame( $two, $this->store->version() );
		$this->store->delete( DefinitionKind::OptionsPage, 'site' );
		$this->assertNotSame( $two, $this->store->version() );
	}

	/**
	 * Behind the schema nothing is read or written, and the skipped write is announced.
	 */
	public function test_schema_behind_skips_reads_and_writes(): void {
		$this->store->put( DefinitionKind::PostType, 'event', array( 'v' => 1 ) );
		$fired = 0;
		add_action(
			'nf/definitions/write_skipped',
			function () use ( &$fired ): void {
				++$fired;
			}
		);
		$behind = new DefinitionStore( nf_db(), fn(): bool => false );
		$this->assertFalse( $behind->put( DefinitionKind::PostType, 'event', array( 'v' => 2 ) ) );
		$this->assertFalse( $behind->delete( DefinitionKind::PostType, 'event' ) );
		$this->assertSame( 2, $fired );
		$this->assertNull( $behind->get( DefinitionKind::PostType, 'event' ) );
		$this->assertSame( array(), $behind->all( DefinitionKind::PostType ) );
		$this->assertSame( array(), $behind->allActive()['post_type'] );
		$this->assertSame( array( 'v' => 1 ), $this->store->get( DefinitionKind::PostType, 'event' )['settings'] );
	}

	/**
	 * Empty and over-long keys are refused.
	 */
	public function test_bad_keys_are_refused(): void {
		$this->assertFalse( $this->store->put( DefinitionKind::PostType, '', array() ) );
		$this->assertFalse( $this->store->put( DefinitionKind::PostType, str_repeat( 'k', 192 ), array() ) );
	}
}

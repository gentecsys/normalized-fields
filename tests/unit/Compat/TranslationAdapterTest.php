<?php
/**
 * Translation adapter.
 *
 * @package NF
 */

use NFields\Compat\TranslationAdapter;
use NFields\Compat\TranslationMode;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Copies NF values between translations by field mode.
 *
 * @covers \NFields\Compat\TranslationAdapter
 * @covers \NFields\Compat\TranslationMode
 */
class TranslationAdapterTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Adapter under test.
	 *
	 * @var TranslationAdapter
	 */
	private TranslationAdapter $adapter;

	/**
	 * Source and target posts.
	 *
	 * @var int[]
	 */
	private array $posts = array();

	/**
	 * Create tables, fields and the adapter.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t48f%' ) );
		$fields      = new FieldMap( $db );
		$this->store = new Store( $db, $fields );
		$fields->register( 'field_t48fc', 't48f_copy', DataTable::Str );
		$fields->register( 'field_t48fo', 't48f_once', DataTable::Str );
		$fields->register( 'field_t48ft', 't48f_translate', DataTable::Str );
		$fields->register( 'field_t48fi', 't48f_ignore', DataTable::Str );
		$fields->register( 'field_t48fm', 't48f_multi', DataTable::Str, true );
		$series = $fields->register( 'field_t48fs', 't48f_series', DataTable::Rows );
		$fields->register( 'field_t48fsn', 'label', DataTable::Str, false, $series->id );

		$definitions   = array(
			array(
				'key'                 => 'field_t48fc',
				'wpml_cf_preferences' => 1,
			),
			array(
				'key'                 => 'field_t48fo',
				'wpml_cf_preferences' => 3,
			),
			array(
				'key'                 => 'field_t48ft',
				'wpml_cf_preferences' => 2,
			),
			array(
				'key'                 => 'field_t48fi',
				'wpml_cf_preferences' => 0,
			),
			array(
				'key'          => 'field_t48fm',
				'translations' => 'copy',
			),
			array(
				'key'          => 'field_t48fs',
				'translations' => 'copy',
			),
		);
		$this->adapter = new TranslationAdapter( $this->store, $fields, static fn(): array => $definitions, array( 'polylang/polylang.php' ) );
		$this->posts   = array( self::factory()->post->create(), self::factory()->post->create() );
		$this->store->set( ObjectType::Post, $this->posts[0], 'field_t48fc', 'a' );
		$this->store->set( ObjectType::Post, $this->posts[0], 'field_t48fo', 'b' );
		$this->store->set( ObjectType::Post, $this->posts[0], 'field_t48ft', 'c' );
		$this->store->set( ObjectType::Post, $this->posts[0], 'field_t48fi', 'd' );
		$this->store->set( ObjectType::Post, $this->posts[0], 'field_t48fm', array( 'x', 'y' ) );
		$this->store->setRows( ObjectType::Post, $this->posts[0], 'field_t48fs', array( array( 'label' => 'one' ), array( 'label' => 'two' ) ) );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		foreach ( $this->posts as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
		}
		// Leave no Series behind: other suites walk every registered Series field.
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t48f%' ) );
		parent::tear_down();
	}

	/**
	 * Modes come from the field definition.
	 */
	public function test_mode_from_field(): void {
		$this->assertSame( TranslationMode::Copy, TranslationMode::fromField( array( 'wpml_cf_preferences' => 1 ) ) );
		$this->assertSame( TranslationMode::Translate, TranslationMode::fromField( array( 'wpml_cf_preferences' => '2' ) ) );
		$this->assertSame( TranslationMode::CopyOnce, TranslationMode::fromField( array( 'wpml_cf_preferences' => 3 ) ) );
		$this->assertSame( TranslationMode::Ignore, TranslationMode::fromField( array() ) );
		$this->assertSame( TranslationMode::Copy, TranslationMode::fromField( array( 'translations' => 'copy' ) ) );
		$this->assertSame( TranslationMode::Ignore, TranslationMode::fromField( array( 'translations' => 'bogus' ) ) );
	}

	/**
	 * Active only with Polylang or WPML.
	 */
	public function test_target_active(): void {
		$this->assertTrue( $this->adapter->targetActive() );
		$this->assertSame( 'translation', $this->adapter->id() );
		$none = new TranslationAdapter( $this->store, new FieldMap( nfields_db() ), static fn(): array => array(), array( 'wordpress-seo/wp-seo.php' ) );
		$this->assertFalse( $none->targetActive() );
		$wpml = new TranslationAdapter( $this->store, new FieldMap( nfields_db() ), static fn(): array => array(), array( 'sitepress-multilingual-cms/sitepress.php' ) );
		$this->assertTrue( $wpml->targetActive() );
	}

	/**
	 * Creating a Polylang translation copies copy and copy-once fields, values and Series rows.
	 */
	public function test_polylang_create_copies_copy_and_once(): void {
		$this->assertSame( array( 'k' ), $this->adapter->onPolylangCopy( array( 'k' ), false, $this->posts[0], $this->posts[1] ) );
		$to = $this->posts[1];
		$this->assertSame( 'a', $this->store->get( ObjectType::Post, $to, 'field_t48fc' ) );
		$this->assertSame( 'b', $this->store->get( ObjectType::Post, $to, 'field_t48fo' ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $to, 'field_t48ft' ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $to, 'field_t48fi' ) );
		$this->assertSame( array( 'x', 'y' ), $this->store->get( ObjectType::Post, $to, 'field_t48fm' ) );
		$rows = $this->store->getStoredRows( ObjectType::Post, $to, 'field_t48fs' );
		$this->assertSame( array( 'one', 'two' ), array_column( $rows, 'label' ) );
	}

	/**
	 * A sync copies only copy fields, never overwrites copy-once, and clears when the source is emptied.
	 */
	public function test_polylang_sync_copies_only_copy_mode(): void {
		$to = $this->posts[1];
		$this->store->set( ObjectType::Post, $to, 'field_t48fc', 'old' );
		$this->store->set( ObjectType::Post, $to, 'field_t48fo', 'mine' );
		$this->adapter->onPolylangCopy( array(), true, $this->posts[0], $to );
		$this->assertSame( 'a', $this->store->get( ObjectType::Post, $to, 'field_t48fc' ) );
		$this->assertSame( 'mine', $this->store->get( ObjectType::Post, $to, 'field_t48fo' ) );
		$this->store->delete( ObjectType::Post, $this->posts[0], 'field_t48fc' );
		$this->adapter->onPolylangCopy( array(), true, $this->posts[0], $to );
		$this->assertNull( $this->store->get( ObjectType::Post, $to, 'field_t48fc' ) );
	}

	/**
	 * Copy-once keeps a value the target already has.
	 */
	public function test_copy_once_keeps_existing_value(): void {
		$to = $this->posts[1];
		$this->store->set( ObjectType::Post, $to, 'field_t48fo', 'mine' );
		$this->assertSame( array(), array_intersect( array( 'field_t48fo' ), $this->adapter->copy( $this->posts[0], $to, TranslationAdapter::CONTEXT_CREATE ) ) );
		$this->assertSame( 'mine', $this->store->get( ObjectType::Post, $to, 'field_t48fo' ) );
	}

	/**
	 * A WPML duplicate also copies translate-mode fields; ignore fields never copy.
	 */
	public function test_wpml_duplicate_copies_translate_fields(): void {
		$this->adapter->onWpmlDuplicate( $this->posts[0], 'fr', array(), $this->posts[1] );
		$this->assertSame( 'c', $this->store->get( ObjectType::Post, $this->posts[1], 'field_t48ft' ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $this->posts[1], 'field_t48fi' ) );
	}

	/**
	 * The mode filter can switch a field.
	 */
	public function test_mode_filter(): void {
		$filter = static fn( string $mode, array $field ): string => 'field_t48fi' === $field['key'] ? 'copy' : $mode;
		add_filter( 'nfields/compat/translation_mode', $filter, 10, 2 );
		$this->adapter->copy( $this->posts[0], $this->posts[1], TranslationAdapter::CONTEXT_CREATE );
		remove_filter( 'nfields/compat/translation_mode', $filter, 10 );
		$this->assertSame( 'd', $this->store->get( ObjectType::Post, $this->posts[1], 'field_t48fi' ) );
	}

	/**
	 * Nothing is written while the schema is behind; the resync flag is set.
	 */
	public function test_schema_behind_writes_nothing(): void {
		update_option( NFields\Install\Upgrader::OPTION, '0' );
		delete_option( NFields\Install\Upgrader::NEEDS_RESYNC );
		$this->assertSame( array(), $this->adapter->copy( $this->posts[0], $this->posts[1], TranslationAdapter::CONTEXT_CREATE ) );
		$this->assertNotFalse( get_option( NFields\Install\Upgrader::NEEDS_RESYNC ) );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$this->assertNull( $this->store->get( ObjectType::Post, $this->posts[1], 'field_t48fc' ) );
	}
}

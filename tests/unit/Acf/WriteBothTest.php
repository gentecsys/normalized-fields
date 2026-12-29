<?php
/**
 * Write-both on bridge sites (WP 3.18).
 *
 * @package NF
 */

use NFields\Acf\MetaInterceptor;
use NFields\Core\Ownership;
use NFields\Core\Stage;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Writes to a read-nf collection reach NF and wp_postmeta, so a rollback finds ACF's rows current.
 */
class WriteBothTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Ownership: every wb field is in group_wb.
	 *
	 * @var Ownership
	 */
	private Ownership $owner;

	/**
	 * Post ID.
	 *
	 * @var int
	 */
	private int $post;

	/**
	 * Fields, ownership and the interceptor on a bridge site with group_wb at read-nf.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_wb%' ) );
		$fields = new FieldMap( $db );
		$fields->register( 'field_wb_price', 'wb_price', DataTable::Int );
		$fields->register( 'field_wb_tags', 'wb_tags', DataTable::Str, true );
		$series = $fields->register( 'field_wb_series', 'wb_series', DataTable::Rows );
		$fields->register( 'field_wb_label', 'label', DataTable::Str, false, $series->id );
		$group = $fields->register( 'field_wb_grp', 'wb_grp', DataTable::None );
		$fields->register( 'field_wb_title', 'title', DataTable::Str, false, $group->id );
		$this->store = new Store( $db, $fields );
		update_option( Ownership::MODE_OPTION, 'bridge' );
		update_option( Ownership::STAGES_OPTION, array( 'group_wb' => Stage::ReadNf->value ) );
		delete_option( Ownership::WRITE_BOTH_OPTION );
		$this->owner = new Ownership( static fn( string $key ): string => str_starts_with( $key, 'field_wb' ) ? 'group_wb' : '' );
		( new MetaInterceptor( $this->store, $db, null, static fn(): string => '', $this->owner ) )->register();
		$this->post = self::factory()->post->create();
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->store->deleteObject( ObjectType::Post, $this->post );
		delete_option( Ownership::MODE_OPTION );
		delete_option( Ownership::STAGES_OPTION );
		delete_option( Ownership::WRITE_BOTH_OPTION );
		parent::tear_down();
	}

	/**
	 * The wp_postmeta rows of a key, read past every filter.
	 *
	 * @param string $key Meta key.
	 * @return string[]
	 */
	private function core( string $key ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test reads core's own rows.
		return $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $this->post, $key ) );
	}

	/**
	 * Read-nf: a write reaches both, reads come from NF, a delete leaves neither; slashes survive.
	 */
	public function test_read_nfields_writes_both(): void {
		$this->assertSame( Ownership::WRITE_BOTH_READ_NF, $this->owner->writeBothSetting() );
		$this->assertTrue( $this->owner->writesBoth( 'field_wb_price' ) );
		$this->assertTrue( (bool) update_post_meta( $this->post, 'wb_price', '7' ) );
		$this->assertTrue( (bool) update_post_meta( $this->post, '_wb_price', 'field_wb_price' ) );
		$this->assertSame( 7, $this->store->get( ObjectType::Post, $this->post, 'field_wb_price' ) );
		$this->assertSame( array( '7' ), $this->core( 'wb_price' ) );
		$this->assertSame( array( 'field_wb_price' ), $this->core( '_wb_price' ) );
		$this->assertSame( '7', get_post_meta( $this->post, 'wb_price', true ) );
		// The same value again: core changes nothing, the call still succeeds.
		$this->assertTrue( (bool) update_post_meta( $this->post, 'wb_price', '7' ) );
		$this->assertSame( array( '7' ), $this->core( 'wb_price' ) );
		update_post_meta( $this->post, 'wb_tags', wp_slash( array( 'a\\b', 'c' ) ) );
		$this->assertSame( array( 'a\\b', 'c' ), $this->store->get( ObjectType::Post, $this->post, 'field_wb_tags' ) );
		$this->assertSame( array( 'a\\b', 'c' ), maybe_unserialize( $this->core( 'wb_tags' )[0] ) );
		// A list saved empty as '' is '' in core's row too.
		update_post_meta( $this->post, 'wb_tags', '' );
		$this->assertSame( array(), $this->store->get( ObjectType::Post, $this->post, 'field_wb_tags' ) );
		$this->assertNull( $this->core( 'wb_tags' )[0], 'wpdb gives an empty string as null.' );
		$this->assertSame( '', get_post_meta( $this->post, 'wb_tags', true ) );
		// Saved empty as array(), it reads back as that.
		update_post_meta( $this->post, 'wb_tags', array() );
		$this->assertSame( array( 'a:0:{}' ), $this->core( 'wb_tags' ) );
		$this->assertSame( array(), get_post_meta( $this->post, 'wb_tags', true ) );
		$this->assertSame( array( array() ), get_post_meta( $this->post, 'wb_tags', false ) );
		$this->assertSame( array( 'a:0:{}' ), get_post_meta( $this->post )['wb_tags'] );
		delete_post_meta( $this->post, 'wb_price' );
		delete_post_meta( $this->post, '_wb_price' );
		$this->assertNull( $this->store->get( ObjectType::Post, $this->post, 'field_wb_price' ) );
		$this->assertSame( array(), $this->core( 'wb_price' ) );
		$this->assertSame( array(), $this->core( '_wb_price' ) );
	}

	/**
	 * Series raw writes (count, sub-field, reference rows) reach both.
	 */
	public function test_series_writes_both(): void {
		update_post_meta( $this->post, 'wb_series_0_label', 'first' );
		update_post_meta( $this->post, '_wb_series_0_label', 'field_wb_label' );
		update_post_meta( $this->post, 'wb_series', '1' );
		update_post_meta( $this->post, '_wb_series', 'field_wb_series' );
		$rows = $this->store->getRows( ObjectType::Post, $this->post, 'field_wb_series' );
		$this->assertSame( 'first', $rows[0]['label'] );
		$this->assertSame( array( 'first' ), $this->core( 'wb_series_0_label' ) );
		$this->assertSame( array( 'field_wb_label' ), $this->core( '_wb_series_0_label' ) );
		$this->assertSame( array( '1' ), $this->core( 'wb_series' ) );
		$this->assertSame( array( 'field_wb_series' ), $this->core( '_wb_series' ) );
		delete_post_meta( $this->post, 'wb_series_0_label' );
		$this->assertSame( array(), $this->core( 'wb_series_0_label' ) );
	}

	/**
	 * A Group key falls through to core, which must compare against its own row, not NF's value: the bridge has
	 * already stored the new value in NF by the time core checks whether anything changed.
	 */
	public function test_group_write_reaches_core_when_nfields_already_holds_it(): void {
		add_post_meta( $this->post, 'wb_grp_title', 'old' );
		$this->assertSame( array( 'old' ), $this->core( 'wb_grp_title' ) );
		$this->store->set( ObjectType::Post, $this->post, 'field_wb_grp', array( 'title' => 'new' ) );
		$this->assertSame( 'new', get_post_meta( $this->post, 'wb_grp_title', true ), 'NF answers the read.' );
		$this->assertTrue( (bool) update_post_meta( $this->post, 'wb_grp_title', 'new' ) );
		$this->assertSame( array( 'new' ), $this->core( 'wb_grp_title' ) );
		$this->assertFalse( update_post_meta( $this->post, 'wb_grp_title', 'new' ), 'Unchanged, as core says.' );
	}

	/**
	 * Off writes NF only; standalone writes NF only unless the setting is "owned".
	 */
	public function test_setting_and_stage(): void {
		update_option( Ownership::WRITE_BOTH_OPTION, Ownership::WRITE_BOTH_OFF );
		$this->owner->setStage( 'group_wb', Stage::ReadNf, false ); // Drops the interceptor's memo.
		update_post_meta( $this->post, 'wb_price', '1' );
		$this->assertSame( 1, $this->store->get( ObjectType::Post, $this->post, 'field_wb_price' ) );
		$this->assertSame( array(), $this->core( 'wb_price' ) );

		delete_option( Ownership::WRITE_BOTH_OPTION );
		$this->owner->setStage( 'group_wb', Stage::Standalone, false );
		update_post_meta( $this->post, 'wb_price', '2' );
		$this->assertSame( 2, $this->store->get( ObjectType::Post, $this->post, 'field_wb_price' ) );
		$this->assertSame( array(), $this->core( 'wb_price' ) );

		update_option( Ownership::WRITE_BOTH_OPTION, Ownership::WRITE_BOTH_OWNED );
		$this->owner->setStage( 'group_wb', Stage::Standalone, false );
		update_post_meta( $this->post, 'wb_price', '3' );
		$this->assertSame( array( '3' ), $this->core( 'wb_price' ) );

		update_option( Ownership::WRITE_BOTH_OPTION, 'bogus' );
		$this->assertSame( Ownership::WRITE_BOTH_READ_NF, $this->owner->writeBothSetting() );
		$this->assertFalse( $this->owner->writesBoth( 'field_wb_price' ), 'Standalone under the default.' );
		$this->assertFalse( $this->owner->writesBoth( 'field_other' ), 'No collection.' );
	}

	/**
	 * Handing the collection back (this request only) sends reads and writes to core at once.
	 */
	public function test_stage_change_drops_memos(): void {
		update_post_meta( $this->post, 'wb_price', '5' );
		$this->assertSame( '5', get_post_meta( $this->post, 'wb_price', true ) );
		$this->store->set( ObjectType::Post, $this->post, 'field_wb_price', 9 );
		$this->assertSame( '9', get_post_meta( $this->post, 'wb_price', true ), 'NF answers.' );
		$this->owner->setStage( 'group_wb', Stage::Shadow, false );
		$this->assertSame( '5', get_post_meta( $this->post, 'wb_price', true ), 'Core answers after the change.' );
		update_post_meta( $this->post, 'wb_price', '6' );
		$this->assertSame( 9, $this->store->get( ObjectType::Post, $this->post, 'field_wb_price' ), 'NF not written when not owned.' );
		$this->assertSame( array( 'group_wb' => Stage::ReadNf->value ), get_option( Ownership::STAGES_OPTION ), 'Not stored.' );
		$this->assertSame( array( 'group_wb' ), array_keys( $this->owner->stages() ) );
	}

	/**
	 * With write-both off a delete still removes core's old row, which would be read again.
	 */
	public function test_delete_removes_the_core_row_without_write_both(): void {
		update_post_meta( $this->post, 'wb_price', '7' );
		update_post_meta( $this->post, '_wb_price', 'field_wb_price' );
		update_post_meta( $this->post, 'wb_series_0_label', 'first' );
		update_post_meta( $this->post, 'wb_series', '1' );
		update_option( Ownership::WRITE_BOTH_OPTION, Ownership::WRITE_BOTH_OFF );
		$this->owner->setStage( 'group_wb', Stage::ReadNf, false ); // Drops the interceptor's memo.
		foreach ( array( 'wb_price', '_wb_price', 'wb_series_0_label', 'wb_series' ) as $key ) {
			$this->assertTrue( delete_post_meta( $this->post, $key ) );
			$this->assertSame( array(), $this->core( $key ), $key );
		}
		$this->assertSame( array(), preg_grep( '/wb_/', array_keys( get_post_meta( $this->post ) ) ) );
	}

	/**
	 * Raw Series meta: '' when saved empty, no row when never saved, '' for an empty cell.
	 */
	public function test_series_raw_meta_tells_empty_from_absent(): void {
		$this->assertSame( array(), get_post_meta( $this->post, 'wb_series', false ) );
		$this->store->setRows( ObjectType::Post, $this->post, 'field_wb_series', array( array( 'label' => null ) ) );
		$this->assertSame( array( '1' ), get_post_meta( $this->post, 'wb_series', false ) );
		$this->assertSame( array( '' ), get_post_meta( $this->post, 'wb_series_0_label', false ) );
		$this->assertSame( array( 'field_wb_label' ), get_post_meta( $this->post, '_wb_series_0_label', false ) );
		$this->assertSame( array(), get_post_meta( $this->post, 'wb_series_1_label', false ) );
		$this->store->setRows( ObjectType::Post, $this->post, 'field_wb_series', array() );
		$this->assertSame( array( '' ), get_post_meta( $this->post, 'wb_series', false ) );
		$this->assertSame( array( '' ), get_post_meta( $this->post )['wb_series'] );
	}
}

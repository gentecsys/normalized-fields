<?php
/**
 * Meta API interception tests (WP 2.4).
 *
 * @package NF
 */

use NFields\Acf\MetaInterceptor;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Core meta API answered from NF tables.
 */
class MetaInterceptorTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Post ID.
	 *
	 * @var int
	 */
	private int $post;

	/**
	 * ACF types by field key, for the interceptor's type lookup.
	 *
	 * @var array<string,string>
	 */
	private array $types = array();

	/**
	 * Create tables, fields and the interceptor.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t24%' ) );
		$fields      = new FieldMap( $db );
		$this->store = new Store( $db, $fields );
		$fields->register( 'field_t24a', 't24_price', DataTable::Int );
		$fields->register( 'field_t24b', 't24_tags', DataTable::Str, true );
		$fields->register( 'field_t24n', 't24_note', DataTable::Str );
		$fields->register( 'field_t24s', 't24_series', DataTable::Rows );
		( new MetaInterceptor( $this->store, $db, static fn(): bool => true, fn( string $k ): string => $this->types[ $k ] ?? '' ) )->register();
		$this->post = self::factory()->post->create();
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->store->deleteObject( ObjectType::Post, $this->post );
		parent::tear_down();
	}

	/**
	 * Scalar write and read go to NF, not wp_postmeta.
	 */
	public function test_scalar_round_trip(): void {
		update_post_meta( $this->post, 't24_price', '42' );
		$this->assertSame( '42', get_post_meta( $this->post, 't24_price', true ) );
		$this->assertSame( 42, $this->store->get( ObjectType::Post, $this->post, 'field_t24a' ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test asserts nothing reached core meta.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", 't24_price' ) ) );
	}

	/**
	 * Names with capital letters, also in a Series, are read and written by their exact name.
	 */
	public function test_names_with_capitals(): void {
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$fields->register( 'field_t24cap', 't24HeroTitle', DataTable::Str );
		$series = $fields->register( 'field_t24rows', 't24HeroRows', DataTable::Rows );
		$fields->register( 'field_t24cell', 'rowTitle', DataTable::Str, false, $series->id );
		$store = new Store( $db, $fields );
		( new MetaInterceptor( $store, $db, static fn(): bool => true ) )->register();
		update_post_meta( $this->post, 't24HeroTitle', 'Hi' );
		$this->assertSame( 'Hi', $store->get( ObjectType::Post, $this->post, 'field_t24cap' ) );
		$this->assertSame( 'Hi', get_post_meta( $this->post, 't24HeroTitle', true ) );
		$this->assertSame( '', get_post_meta( $this->post, 't24herotitle', true ) );
		$store->setRows( ObjectType::Post, $this->post, 'field_t24rows', array( array( 'rowTitle' => 'a' ) ) );
		$this->assertSame( 'a', get_post_meta( $this->post, 't24HeroRows_0_rowTitle', true ) );
	}

	/**
	 * A serialized-looking string stays a string, as in core; it never becomes an array or object.
	 */
	public function test_serialized_looking_string_stays_a_string(): void {
		$raw = 'O:8:"stdClass":1:{s:1:"a";i:1;}';
		update_post_meta( $this->post, 't24_note', wp_slash( $raw ) );
		$this->assertSame( $raw, $this->store->get( ObjectType::Post, $this->post, 'field_t24n' ) );
		$this->assertSame( $raw, get_post_meta( $this->post, 't24_note', true ) );
	}

	/**
	 * Multi-valued fields keep their list; add refuses a second scalar value.
	 */
	public function test_multi_and_add(): void {
		update_post_meta( $this->post, 't24_tags', array( 'a', 'b' ) );
		$this->assertSame( array( 'a', 'b' ), get_post_meta( $this->post, 't24_tags', true ) );
		add_post_meta( $this->post, 't24_price', '1', true );
		$this->assertFalse( add_post_meta( $this->post, 't24_price', '2', true ) );
	}

	/**
	 * Reference rows are discarded on write and read back from the field map.
	 */
	public function test_reference_rows(): void {
		update_post_meta( $this->post, 't24_price', '5' );
		update_post_meta( $this->post, '_t24_price', 'field_other' );
		$this->assertSame( 'field_t24a', get_post_meta( $this->post, '_t24_price', true ) );
	}

	/**
	 * A Series reference row does not throw and falls through to core.
	 */
	public function test_series_reference_row_falls_through(): void {
		$this->assertSame( '', get_post_meta( $this->post, '_t24_series', true ) );
	}

	/**
	 * Series raw meta: count, field keys and sub-field values are answered from the rows.
	 */
	public function test_series_raw_meta_reads(): void {
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$series = $fields->byKey( 'field_t24s' );
		$fields->register( 'field_t24sa', 'label', DataTable::Str, false, $series->id );
		$fields->register( 'field_t24sb', 'qty', DataTable::Int, false, $series->id );
		$store = new Store( $db, $fields );
		( new MetaInterceptor( $store, $db, static fn(): bool => true ) )->register();
		$this->assertSame( '', get_post_meta( $this->post, 't24_series', true ), 'Unsaved Series has no count.' );
		$store->setRows(
			ObjectType::Post,
			$this->post,
			'field_t24s',
			array(
				array(
					'label' => 'a',
					'qty'   => 3,
				),
				array(
					'label' => 'b',
					'qty'   => 4,
				),
			)
		);
		$this->assertSame( '2', get_post_meta( $this->post, 't24_series', true ) );
		$this->assertSame( 'field_t24s', get_post_meta( $this->post, '_t24_series', true ) );
		$this->assertSame( 'b', get_post_meta( $this->post, 't24_series_1_label', true ) );
		$this->assertSame( '3', get_post_meta( $this->post, 't24_series_0_qty', true ) );
		$this->assertSame( 'field_t24sb', get_post_meta( $this->post, '_t24_series_1_qty', true ) );
		$this->assertSame( '', get_post_meta( $this->post, 't24_series_5_label', true ), 'Missing row.' );
	}

	/**
	 * A raw Series write above the ceiling is refused and reported.
	 */
	public function test_series_row_ceiling_refuses_large_writes(): void {
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$series = $fields->byKey( 'field_t24s' );
		$fields->register( 'field_t24sa', 'label', DataTable::Str, false, $series->id );
		$store = new Store( $db, $fields );
		( new MetaInterceptor( $store, $db, static fn(): bool => true ) )->register();
		$errors = 0;
		add_action(
			'nfields/meta/error',
			static function () use ( &$errors ): void {
				++$errors;
			}
		);
		add_filter( 'nfields/meta/series_row_ceiling', static fn(): int => 5 );
		try {
			$this->assertFalse( update_post_meta( $this->post, 't24_series', '6' ) );
			$this->assertFalse( update_post_meta( $this->post, 't24_series_9_label', 'x' ) );
			$this->assertSame( 2, $errors );
			$this->assertSame( array(), $store->getRows( ObjectType::Post, $this->post, 'field_t24s' ) );
			update_post_meta( $this->post, 't24_series', '5' );
			$this->assertCount( 5, $store->getRows( ObjectType::Post, $this->post, 'field_t24s' ) );
		} finally {
			remove_all_filters( 'nfields/meta/series_row_ceiling' );
		}
	}

	/**
	 * Series raw writes (count, sub-fields, reference rows, deletes) land in NF rows, not wp_postmeta.
	 */
	public function test_series_raw_meta_writes(): void {
		global $wpdb;
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$series = $fields->byKey( 'field_t24s' );
		$fields->register( 'field_t24sa', 'label', DataTable::Str, false, $series->id );
		$fields->register( 'field_t24sb', 'qty', DataTable::Int, false, $series->id );
		$store = new Store( $db, $fields );
		( new MetaInterceptor( $store, $db, static fn(): bool => true ) )->register();
		update_post_meta( $this->post, 't24_series_0_label', 'a' );
		update_post_meta( $this->post, '_t24_series_0_label', 'field_t24sa' );
		update_post_meta( $this->post, 't24_series_1_label', 'b' );
		update_post_meta( $this->post, 't24_series_1_qty', '4' );
		update_post_meta( $this->post, 't24_series', '2' );
		update_post_meta( $this->post, '_t24_series', 'field_t24s' );
		$rows = $store->getRows( ObjectType::Post, $this->post, 'field_t24s' );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'a', $rows[0]['label'] );
		$this->assertSame( 'b', $rows[1]['label'] );
		$this->assertSame( 4, (int) $rows[1]['qty'] );
		$this->assertSame( '2', get_post_meta( $this->post, 't24_series', true ) );
		delete_post_meta( $this->post, 't24_series_1_qty' );
		$this->assertSame( '', get_post_meta( $this->post, 't24_series_1_qty', true ) );
		update_post_meta( $this->post, 't24_series', '1' );
		$this->assertCount( 1, $store->getRows( ObjectType::Post, $this->post, 'field_t24s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test asserts nothing reached core meta.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", $this->post, 't24\\_series%' ) ) );
		delete_post_meta( $this->post, 't24_series' );
		$this->assertSame( array(), $store->getRows( ObjectType::Post, $this->post, 'field_t24s' ) );
	}

	/**
	 * Group raw meta (`group_sub`, nested groups, reference rows) and the full-array read of Series and Groups.
	 */
	public function test_group_raw_meta_reads_and_full_array(): void {
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$g      = $fields->register( 'field_t24g', 't24_grp', DataTable::None );
		$fields->register( 'field_t24ga', 'title', DataTable::Str, false, $g->id );
		$in = $fields->register( 'field_t24gi', 'inner', DataTable::None, false, $g->id );
		$fields->register( 'field_t24gib', 'n', DataTable::Int, false, $in->id );
		$series = $fields->byKey( 'field_t24s' );
		$fields->register( 'field_t24sa', 'label', DataTable::Str, false, $series->id );
		$store = new Store( $db, $fields );
		( new MetaInterceptor( $store, $db, static fn(): bool => true ) )->register();
		$this->assertSame( '', get_post_meta( $this->post, 't24_grp_title', true ), 'Unsaved group.' );
		$this->assertFalse( metadata_exists( 'post', $this->post, 't24_grp_title' ) );
		$store->set(
			ObjectType::Post,
			$this->post,
			'field_t24g',
			array(
				'title' => 'T',
				'inner' => array( 'n' => 7 ),
			)
		);
		$store->setRows( ObjectType::Post, $this->post, 'field_t24s', array( array( 'label' => 'a' ) ) );
		$this->assertSame( 'T', get_post_meta( $this->post, 't24_grp_title', true ) );
		$this->assertTrue( metadata_exists( 'post', $this->post, 't24_grp_title' ) );
		$this->assertTrue( metadata_exists( 'post', $this->post, 't24_grp' ) );
		$this->assertSame( '7', get_post_meta( $this->post, 't24_grp_inner_n', true ) );
		$this->assertSame( 'field_t24gib', get_post_meta( $this->post, '_t24_grp_inner_n', true ) );
		$this->assertSame( 'field_t24g', get_post_meta( $this->post, '_t24_grp', true ) );
		$this->assertSame( '', get_post_meta( $this->post, 't24_grp', true ) );
		$this->assertSame( '', get_post_meta( $this->post, 't24_grp_missing', true ) );
		$all = get_post_meta( $this->post );
		$this->assertSame( array( 'T' ), $all['t24_grp_title'] );
		$this->assertSame( array( '7' ), $all['t24_grp_inner_n'] );
		$this->assertSame( array( '1' ), $all['t24_series'] );
		$this->assertSame( array( 'a' ), $all['t24_series_0_label'] );
		$this->assertSame( array( 'field_t24sa' ), $all['_t24_series_0_label'] );
	}

	/**
	 * Raw writes of Group keys (an import's meta rows) land in the group's NF value; its own and reference rows are not stored.
	 */
	public function test_group_raw_meta_writes(): void {
		global $wpdb;
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$g      = $fields->register( 'field_t24w', 't24w_grp', DataTable::None );
		$fields->register( 'field_t24wa', 'title', DataTable::Str, false, $g->id );
		$in = $fields->register( 'field_t24wi', 'inner', DataTable::None, false, $g->id );
		$fields->register( 'field_t24wb', 'n', DataTable::Int, false, $in->id );
		$store = new Store( $db, $fields );
		( new MetaInterceptor( $store, $db, static fn(): bool => true ) )->register();
		add_post_meta( $this->post, 't24w_grp_title', 'T' );
		add_post_meta( $this->post, '_t24w_grp_title', 'field_t24wa' );
		add_post_meta( $this->post, 't24w_grp', '' );
		add_post_meta( $this->post, '_t24w_grp', 'field_t24w' );
		update_post_meta( $this->post, 't24w_grp_inner_n', '7' );
		$this->assertSame(
			array(
				'title' => 'T',
				'inner' => array( 'n' => 7 ),
			),
			$store->get( ObjectType::Post, $this->post, 'field_t24w' )
		);
		update_post_meta( $this->post, 't24w_grp_title', 'U' );
		$this->assertSame( 'U', get_post_meta( $this->post, 't24w_grp_title', true ) );
		$all = get_post_meta( $this->post );
		$this->assertSame( array( '' ), $all['t24w_grp'] );
		$this->assertSame( array( 'field_t24w' ), $all['_t24w_grp'] );
		$this->assertSame( array( 'field_t24wi' ), $all['_t24w_grp_inner'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test asserts nothing reached core meta.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", $this->post, '%t24w\\_grp%' ) ) );
	}

	/**
	 * Delete removes the value.
	 */
	public function test_delete(): void {
		update_post_meta( $this->post, 't24_price', '5' );
		delete_post_meta( $this->post, 't24_price' );
		$this->assertNull( $this->store->get( ObjectType::Post, $this->post, 'field_t24a' ) );
		$this->assertSame( '', get_post_meta( $this->post, 't24_price', true ) );
	}

	/**
	 * A field exists where core would have a row for it: with a value, or saved empty.
	 */
	public function test_metadata_exists(): void {
		$keys   = array( 't24_price', 't24_tags', 't24_note', 't24_series' );
		$exists = fn(): array => array_map( fn( string $k ): array => array( metadata_exists( 'post', $this->post, $k ), metadata_exists( 'post', $this->post, "_$k" ), isset( get_post( $this->post )->$k ) ), $keys );
		$this->assertSame( array_fill( 0, 4, array( false, false, false ) ), $exists() );
		foreach ( $keys as $k ) {
			$this->assertSame( '', get_post_meta( $this->post, $k, true ) );
			$this->assertSame( array(), get_post_meta( $this->post, $k ) ); // phpcs:ignore WordPress.WP.GetMetaSingle.Missing -- Non-single read on purpose.
		}
		update_post_meta( $this->post, 't24_price', '0' );
		update_post_meta( $this->post, 't24_tags', array( 'a' ) );
		$this->store->setEmpty( ObjectType::Post, $this->post, 'field_t24n' );
		$this->store->setRows( ObjectType::Post, $this->post, 'field_t24s', array( array() ) );
		$this->assertSame( array_fill( 0, 4, array( true, true, true ) ), $exists() );
		$this->assertSame( '', get_post_meta( $this->post, 't24_note', true ) );
		delete_post_meta( $this->post, 't24_price' );
		$this->assertFalse( metadata_exists( 'post', $this->post, 't24_price' ) );
	}

	/**
	 * Full-array reads include NF fields, so duplicate tools copy them.
	 */
	public function test_full_array_read_and_copy(): void {
		update_post_meta( $this->post, 't24_price', '9' );
		update_post_meta( $this->post, 't24_tags', array( 'x' ) );
		$all = get_post_meta( $this->post );
		$this->assertSame( array( '9' ), $all['t24_price'] );
		$this->assertSame( array( maybe_serialize( array( 'x' ) ) ), $all['t24_tags'], 'Raw rows, as core returns them.' );
		$copy = self::factory()->post->create();
		foreach ( $all as $k => $vals ) {
			foreach ( $vals as $v ) {
				add_post_meta( $copy, $k, maybe_unserialize( $v ) ); // Copy tools unserialize raw rows.
			}
		}
		$this->assertSame( 9, $this->store->get( ObjectType::Post, $copy, 'field_t24a' ) );
		$this->assertSame( array( 'x' ), $this->store->get( ObjectType::Post, $copy, 'field_t24b' ) );
		$this->store->deleteObject( ObjectType::Post, $copy );
	}

	/**
	 * Full-array reads return serialized-looking text as core does: serialized again, so unserializing gives the string.
	 */
	public function test_full_array_serialized_looking_text_matches_core(): void {
		$raw = 'O:8:"stdClass":1:{s:1:"a";i:1;}';
		update_post_meta( $this->post, 't24_note', wp_slash( $raw ) );
		$all = get_post_meta( $this->post );
		$this->assertSame( array( maybe_serialize( $raw ) ), $all['t24_note'] );
		$this->assertSame( $raw, maybe_unserialize( $all['t24_note'][0] ) );
		$this->assertSame( $raw, get_post_meta( $this->post, 't24_note', true ) );
		$this->assertSame( array( $raw ), get_post_meta( $this->post, 't24_note', false ) );
	}

	/**
	 * Unmanaged keys fall through to core.
	 */
	public function test_unmanaged_key_passes_through(): void {
		update_post_meta( $this->post, 'other_key', 'v' );
		$this->assertSame( 'v', get_post_meta( $this->post, 'other_key', true ) );
	}

	/**
	 * Schema behind: writes and deletes of managed names are refused and reach neither NF nor wp_postmeta.
	 */
	public function test_writes_refused_while_schema_behind(): void {
		global $wpdb;
		update_post_meta( $this->post, 't24_price', '5' );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION - 1 );
		$this->assertFalse( update_post_meta( $this->post, 't24_price', '6' ) );
		$this->assertFalse( add_post_meta( $this->post, 't24_tags', 'x' ) );
		$this->assertFalse( update_post_meta( $this->post, '_t24_price', 'field_t24a' ) );
		$this->assertFalse( delete_post_meta( $this->post, 't24_price' ) );
		$this->assertFalse( update_post_meta( $this->post, 't24_series_0_label', 'x' ) );
		$this->assertFalse( update_post_meta( $this->post, '_t24_series_0_label', 'field_x' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test asserts nothing reached core meta.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('t24_price','_t24_price','t24_tags','t24_series_0_label','_t24_series_0_label')", $this->post ) ) );
		$this->assertTrue( (bool) update_post_meta( $this->post, 'other_key', 'v' ) );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$this->assertSame( 5, $this->store->get( ObjectType::Post, $this->post, 'field_t24a' ) );
	}

	/**
	 * No schema installed: NF manages nothing, so writes pass through.
	 */
	public function test_writes_pass_through_when_never_installed(): void {
		update_option( NFields\Install\Upgrader::OPTION, 0 );
		$this->assertTrue( (bool) update_post_meta( $this->post, 't24_price', '6' ) );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		delete_metadata( 'post', $this->post, 't24_price' );
	}

	/**
	 * Date, date-time and time values round-trip through the meta API in ACF's raw formats.
	 */
	public function test_meta_formats_round_trip(): void {
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$fields->register( 'field_t24d', 't24_date', DataTable::Date );
		$fields->register( 'field_t24dt', 't24_dt', DataTable::Date );
		$fields->register( 'field_t24t', 't24_time', DataTable::Int );
		$this->types = array(
			'field_t24d'  => 'date_picker',
			'field_t24dt' => 'date_time_picker',
			'field_t24t'  => 'time_picker',
		);
		update_post_meta( $this->post, 't24_date', '20260315' );
		update_post_meta( $this->post, 't24_dt', '2026-03-15 10:30:00' );
		update_post_meta( $this->post, 't24_time', '10:30:00' );
		$this->assertSame( '2026-03-15 00:00:00', $this->store->get( ObjectType::Post, $this->post, 'field_t24d' ) );
		$this->assertSame( 37800, $this->store->get( ObjectType::Post, $this->post, 'field_t24t' ) );
		$this->assertSame( '20260315', get_post_meta( $this->post, 't24_date', true ) );
		$this->assertSame( '2026-03-15 10:30:00', get_post_meta( $this->post, 't24_dt', true ) );
		$this->assertSame( '10:30:00', get_post_meta( $this->post, 't24_time', true ) );
	}

	/**
	 * A unique add_post_meta succeeds on an empty multi-valued field.
	 */
	public function test_add_unique_on_empty_multi_field(): void {
		$this->assertNotFalse( add_post_meta( $this->post, 't24_tags', 'a', true ) );
		$this->assertSame( array( 'a' ), $this->store->get( ObjectType::Post, $this->post, 'field_t24b' ) );
		$this->assertFalse( add_post_meta( $this->post, 't24_tags', 'b', true ) );
	}
}

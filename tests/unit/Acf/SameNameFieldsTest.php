<?php
/**
 * Meta API parity on real-site data shapes: same-name fields, saved-empty rows, off-type arrays, full-array reads.
 *
 * @package NF
 */

use NFields\Acf\MetaInterceptor;
use NFields\Pivot\FieldScope;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * The meta API answers these cases as core does for the same rows.
 */
class SameNameFieldsTest extends WP_UnitTestCase {

	private const TYPE   = 'nfields_t315_a';
	private const TYPE_B = 'nfields_t315_b';
	private const BARE   = 'nfields_t315_bare';

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Post of TYPE.
	 *
	 * @var int
	 */
	private int $post;

	/**
	 * Create tables, fields, a group source and the interceptor.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		register_post_type( self::TYPE );
		register_post_type( self::TYPE_B );
		register_post_type( self::BARE );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field\\_t315%' ) );
		$fields      = new FieldMap( $db );
		$this->store = new Store( $db, $fields );
		// Two fields named t315_dup on TYPE (old then new, as a field group edited over time), one on TYPE_B.
		$fields->register( 'field_t315_old', 't315_dup', DataTable::Str );
		$fields->register( 'field_t315_new', 't315_dup', DataTable::Text );
		$fields->register( 'field_t315_b', 't315_shared', DataTable::Str );
		$fields->register( 'field_t315_a', 't315_shared', DataTable::Str );
		$fields->register( 'field_t315_flag', 't315_flag', DataTable::Int );
		$fields->register( 'field_t315_list', 't315_list', DataTable::Str );
		$link = $fields->register( 'field_t315_link', 't315_link', DataTable::None );
		foreach ( array( 'url', 'title', 'target' ) as $part ) {
			$fields->register( 'field_t315_link__' . $part, $part, DataTable::Str, false, $link->id );
		}
		FieldScope::flush();
		FieldScope::useSource(
			$this->source(
				array(
					self::TYPE   => array(
						'field_t315_old'  => 't315_dup',
						'field_t315_new'  => 't315_dup',
						'field_t315_a'    => 't315_shared',
						'field_t315_flag' => 't315_flag',
						'field_t315_list' => 't315_list',
						'field_t315_link' => 't315_link',
					),
					self::TYPE_B => array( 'field_t315_b' => 't315_shared' ),
				)
			)
		);
		( new MetaInterceptor(
			$this->store,
			$db,
			static fn(): bool => true,
			static fn( string $k ): string => array(
				'field_t315_flag' => 'true_false',
				'field_t315_link' => 'link',
			)[ $k ] ?? 'text'
		) )->register();
		$this->post = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->store->deleteObject( ObjectType::Post, $this->post );
		FieldScope::flush();
		parent::tear_down();
	}

	/**
	 * Group source: one group per post type with the given fields.
	 *
	 * @param array<string,array<string,string>> $map Post type => field key => name.
	 * @return NFields\Migration\AcfSource
	 */
	private function source( array $map ): NFields\Migration\AcfSource {
		$groups = array();
		foreach ( $map as $post_type => $keys ) {
			$fields = array();
			foreach ( $keys as $key => $name ) {
				$fields[] = array(
					'key'  => $key,
					'name' => $name,
					'type' => 'text',
				);
			}
			$groups[] = array(
				'active'   => true,
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => $post_type,
						),
					),
				),
				'fields'   => $fields,
			);
		}
		return new class( $groups ) extends NFields\Migration\AcfSource {
			/**
			 * Constructor.
			 *
			 * @param array<int,array<string,mixed>> $groups Groups.
			 */
			public function __construct( private array $groups ) {}

			/**
			 * Groups.
			 *
			 * @return array<int,array<string,mixed>>
			 */
			public function groups(): array {
				return $this->groups;
			}
		};
	}

	/**
	 * Two fields of one post type share a name: each object reads the field holding its value, never an exception.
	 */
	public function test_same_name_fields_resolve_per_object(): void {
		$other = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_old', 'old value' );
		$this->store->set( ObjectType::Post, $other, 'field_t315_new', 'new value' );
		$this->assertSame( 'old value', get_post_meta( $this->post, 't315_dup', true ) );
		$this->assertSame( 'field_t315_old', get_post_meta( $this->post, '_t315_dup', true ) );
		$this->assertSame( 'new value', get_post_meta( $other, 't315_dup', true ) );
		$this->assertSame( 'field_t315_new', get_post_meta( $other, '_t315_dup', true ) );
		$this->store->deleteObject( ObjectType::Post, $other );
	}

	/**
	 * With no value yet, the last same-name field in group order is used (where an ACF save leaves the value).
	 */
	public function test_same_name_write_goes_to_last_field(): void {
		update_post_meta( $this->post, 't315_dup', 'written' );
		$this->assertSame( 'written', $this->store->get( ObjectType::Post, $this->post, 'field_t315_new' ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $this->post, 'field_t315_old' ) );
	}

	/**
	 * A value stored under a same-name field of another post type's collection is still read by name, as ACF does.
	 */
	public function test_value_under_other_collections_field_is_read_by_name(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_b', 'imported' );
		$this->assertSame( 'imported', get_post_meta( $this->post, 't315_shared', true ) );
	}

	/**
	 * A post type with no NF collection keeps its own meta in core, even for keys named like NF fields: existence
	 * checks (`isset( $post->type )`, as nav menu items do) and reads stay core's.
	 */
	public function test_post_type_without_collection_keeps_core_meta(): void {
		$bare = self::factory()->post->create( array( 'post_type' => self::BARE ) );
		$this->assertFalse( metadata_exists( 'post', $bare, 't315_flag' ) );
		$this->assertSame( '', get_post_meta( $bare, 't315_flag', true ) );
		add_post_meta( $bare, 't315_shared', 'core value' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The value must sit in core meta.
		$this->assertSame( 'core value', $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $bare, 't315_shared' ) ) );
		$this->assertSame( 'core value', get_post_meta( $bare, 't315_shared', true ) );
		$this->assertTrue( metadata_exists( 'post', $bare, 't315_shared' ) );
		$this->assertTrue( isset( get_post( $bare )->t315_shared ) );
		$this->assertFalse( isset( get_post( $bare )->t315_flag ) );
		// An NF value the object already holds is still answered from NF.
		$this->store->set( ObjectType::Post, $bare, 'field_t315_flag', 1 );
		$this->assertSame( '1', get_post_meta( $bare, 't315_flag', true ) );
		$this->store->deleteObject( ObjectType::Post, $bare );
	}

	/**
	 * A post type with collections answers only for their fields: a name defined once elsewhere stays core's.
	 */
	public function test_unattached_single_definition_stays_core(): void {
		$b = self::factory()->post->create( array( 'post_type' => self::TYPE_B ) );
		$this->assertFalse( metadata_exists( 'post', $b, 't315_flag' ) );
		$this->assertSame( array(), get_post_meta( $b, 't315_flag' ) ); // phpcs:ignore WordPress.WP.GetMetaSingle.Missing -- Non-single read on purpose.
	}

	/**
	 * Pick: holder first, else last candidate, else a holding non-candidate.
	 */
	public function test_pick(): void {
		$a = array( 'field_key' => 'a' );
		$b = array( 'field_key' => 'b' );
		$c = array( 'field_key' => 'c' );
		$this->assertSame( $a, FieldScope::pick( array( $a, $b ), static fn( array $r ): bool => 'a' === $r['field_key'] ) );
		$this->assertSame( $b, FieldScope::pick( array( $a, $b ), static fn(): bool => false ) );
		$this->assertSame( $c, FieldScope::pick( array( $a ), static fn( array $r ): bool => 'c' === $r['field_key'], array( $c ) ) );
		$this->assertSame( $a, FieldScope::pick( array( $a ), static fn(): bool => false, array( $c ) ) );
		$this->assertNull( FieldScope::pick( array(), static fn(): bool => false, array( $c ) ) );
		$this->assertSame( array( $c ), FieldScope::others( array( $a, $c ), array( $a ) ) );
	}

	/**
	 * A field saved empty has a row holding '' for non-single reads, as core: ACF then skips the default value.
	 */
	public function test_saved_empty_non_single_read_returns_empty_row(): void {
		$this->store->setEmpty( ObjectType::Post, $this->post, 'field_t315_flag' );
		$this->assertSame( array( '' ), get_post_meta( $this->post, 't315_flag', false ) ); // phpcs:ignore WordPress.WP.GetMetaSingle.Missing -- Non-single read on purpose.
		$this->assertSame( '', get_post_meta( $this->post, 't315_flag', true ) );
		$this->assertSame( array(), get_post_meta( $this->post, 't315_dup', false ) ); // phpcs:ignore WordPress.WP.GetMetaSingle.Missing -- Never saved: no row.
	}

	/**
	 * An array kept in a scalar field (off-type) is returned exactly as stored: ints and nulls keep their types.
	 */
	public function test_off_type_array_keeps_types(): void {
		$value = array(
			array(
				'id'     => 0,
				'videos' => null,
				'ok'     => true,
				'name'   => 'x',
			),
		);
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_list', $value );
		$this->assertSame( $value, get_post_meta( $this->post, 't315_list', true ) );
	}

	/**
	 * The full-array read lists only the fields the object holds, and reads them in a handful of queries.
	 */
	public function test_full_array_lists_held_fields_only(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_new', 'n' );
		$all = get_post_meta( $this->post );
		$this->assertSame( array( 'n' ), $all['t315_dup'] );
		$this->assertSame( array( 'field_t315_new' ), $all['_t315_dup'] );
		$this->assertArrayNotHasKey( 't315_flag', $all );
		$this->assertArrayNotHasKey( 't315_shared', $all );
		$empty = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		global $wpdb;
		$this->store->deleteObject( ObjectType::Post, $empty ); // Post IDs are reused across tests; NF tables are not rolled back.
		$before = $wpdb->num_queries;
		get_post_meta( $empty );
		$this->assertLessThanOrEqual( 3, $wpdb->num_queries - $before ); // Core meta and the one presence query.
		// The rows follow writes.
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_new', 'changed' );
		$this->assertSame( array( 'changed' ), get_post_meta( $this->post )['t315_dup'] );
	}

	/**
	 * With the loader, full-array reads over a result set cost a fixed number of queries, not one per field per post.
	 */
	public function test_full_array_reads_batch_over_a_result_set(): void {
		$db       = nfields_db();
		$registry = new NFields\Loading\ResultSetRegistry();
		$loader   = new NFields\Loading\FieldLoader( $this->store, $registry );
		$loader->register();
		remove_all_filters( 'get_post_metadata' );
		( new MetaInterceptor( $this->store, $db, static fn(): bool => true, static fn(): string => 'text', null, $loader ) )->register();
		$ids = self::factory()->post->create_many( 12, array( 'post_type' => self::TYPE ) );
		foreach ( $ids as $i => $id ) {
			$this->store->set( ObjectType::Post, $id, 'field_t315_new', 'v' . $i );
			$this->store->set( ObjectType::Post, $id, 'field_t315_a', 's' . $i );
		}
		$registry->register( $ids );
		update_meta_cache( 'post', $ids );
		global $wpdb;
		$before = $wpdb->num_queries;
		foreach ( $ids as $i => $id ) {
			$all = get_post_meta( $id );
			$this->assertSame( array( 'v' . $i ), $all['t315_dup'] );
			$this->assertSame( array( 's' . $i ), $all['t315_shared'] );
		}
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $before ); // Presence and one read per field, for all 12 posts.
		foreach ( $ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
		}
	}

	/**
	 * A link's own meta row is its serialised array, as ACF saves it; a group's own row stays ''.
	 */
	public function test_link_row_is_its_array(): void {
		$this->assertSame( '', get_post_meta( $this->post, 't315_link', true ) );
		$this->store->set(
			ObjectType::Post,
			$this->post,
			'field_t315_link',
			array(
				'url'    => 'https://a.test/',
				'title'  => 'A',
				'target' => '',
			)
		);
		$want = array(
			'title'  => 'A',
			'url'    => 'https://a.test/',
			'target' => '',
		);
		$this->assertSame( $want, get_post_meta( $this->post, 't315_link', true ) );
		$this->assertSame( 'field_t315_link', get_post_meta( $this->post, '_t315_link', true ) );
	}

	/**
	 * Name lookups see fields registered later in the request, through any field map.
	 */
	public function test_name_caches_follow_registration(): void {
		$db    = nfields_db();
		$names = new NFields\Acf\FieldNames( $db, new FieldMap( $db ) );
		$this->assertNull( $names->byName( 't315_late', ObjectType::Post, 0 ) );
		( new FieldMap( $db ) )->register( 'field_t315_late', 't315_late', DataTable::Str );
		$this->assertSame( 'field_t315_late', $names->byName( 't315_late', ObjectType::Post, 0 )['key'] ?? null );
	}

	/**
	 * A field saved empty is in the full-array read as core's '' row, so code indexing into it finds the key.
	 */
	public function test_full_array_keeps_saved_empty_rows(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_list', 'kept' );
		$this->store->setEmpty( ObjectType::Post, $this->post, 'field_t315_flag' );
		$all = get_post_meta( $this->post );
		$this->assertSame( array( 'kept' ), $all['t315_list'] ?? null );
		$this->assertSame( array( '' ), $all['t315_flag'] ?? null );
		$this->assertSame( array( 'field_t315_flag' ), $all['_t315_flag'] ?? null );
	}

	/**
	 * A write or a delete through one field's key replaces what the object held in the other fields of the name.
	 */
	public function test_one_value_per_name(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_b', 'borrowed' );
		$this->assertSame( 'borrowed', get_post_meta( $this->post, 't315_shared', true ) );
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_a', 'own' );
		$this->store->dropSameName( ObjectType::Post, $this->post, 'field_t315_a' );
		$this->assertNull( $this->store->get( ObjectType::Post, $this->post, 'field_t315_b' ) );
		$this->assertSame( 'own', get_post_meta( $this->post, 't315_shared', true ) );
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_b', 'again' );
		delete_post_meta( $this->post, 't315_shared' );
		$this->assertSame( '', get_post_meta( $this->post, 't315_shared', true ), 'A deleted value does not come back from the other field.' );
	}

	/**
	 * Asked by key, the field holding the object's value answers; a write goes to the key's own field.
	 */
	public function test_read_by_key_follows_the_value(): void {
		$db    = nfields_db();
		$map   = new FieldMap( $db );
		$names = new NFields\Acf\FieldNames( $db, $map, null, fn( ObjectType $t, int $id, array $r ): bool => isset( $this->store->topLevelWithValues( $t, $id )[ (int) $r['field_id'] ] ) );
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_b', 'borrowed' );
		$this->assertSame( 'field_t315_b', $names->readFrom( 'field_t315_a', 't315_shared', ObjectType::Post, $this->post )['key'] );
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_a', 'own' );
		$this->assertSame( 'field_t315_a', $names->readFrom( 'field_t315_a', 't315_shared', ObjectType::Post, $this->post )['key'] );
		$this->assertSame( 'field_t315_a', $names->byKey( 'field_t315_a' )['key'] );
	}

	/**
	 * A link saved empty has core's '' row in the meta API; one never saved has none.
	 */
	public function test_empty_link_meta(): void {
		$this->assertSame( array(), get_post_meta( $this->post, 't315_link', false ) );
		$this->store->setEmpty( ObjectType::Post, $this->post, 'field_t315_link' );
		$this->assertSame( array( '' ), get_post_meta( $this->post, 't315_link', false ) );
		$this->assertSame( 'field_t315_link', get_post_meta( $this->post, '_t315_link', true ) );
		$this->assertSame( array( '' ), get_post_meta( $this->post )['t315_link'] );
		$this->store->set( ObjectType::Post, $this->post, 'field_t315_link', array( 'url' => '/x' ) );
		$this->assertSame( '/x', get_post_meta( $this->post, 't315_link', true )['url'] );
		$this->assertSame( '/x', maybe_unserialize( get_post_meta( $this->post )['t315_link'][0] )['url'] );
	}
}

<?php
/**
 * The store, field map and pivot on PostgreSQL (WP 5.4c).
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Formatting,WordPress.Arrays,WordPress.NamingConventions.ValidVariableName,WordPress.PHP.DevelopmentFunctions,WordPress.DB.RestrictedClasses,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,Universal.Files.SeparateFunctionsFromOO,Universal.NamingConventions.NoReservedKeywordParameterNames,WordPress.WP.AlternativeFunctions,WordPress.NamingConventions.PrefixAllGlobals -- these tests talk to a PostgreSQL server directly, outside WordPress.

use NFields\Backend\Pgsql\ArrayBreakerStore;
use NFields\Backend\Pgsql\CircuitBreaker;
use NFields\Backend\Pgsql\PgsqlConfig;
use NFields\Backend\Pgsql\PgsqlConnection;
use NFields\Backend\PgsqlBackend;
use NFields\Install\Pgsql\PgsqlMigrator;
use NFields\Pivot\Dictionary;
use NFields\Pivot\Pivot;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;
use PHPUnit\Framework\TestCase;

/**
 * Runs the same round trips as StoreTest and the pivot write path against a real PostgreSQL schema; the expected
 * values are the ones StoreTest asserts on MySQL. Needs NFIELDS_PGSQL_DSN, NFIELDS_PGSQL_USER and NFIELDS_PGSQL_PASSWORD, and runs
 * outside WordPress (the few WordPress functions the code calls are stubbed below when WordPress is not loaded).
 */
class PgsqlStoreTest extends TestCase {

	private const SCHEMA = 'nfields_test_store';

	private PgsqlBackend $db;

	private FieldMap $fields;

	private Store $store;

	private Pivot $pivot;

	private ?PDO $pdo = null;

	protected function setUp(): void {
		$dsn = getenv( 'NFIELDS_PGSQL_DSN' );
		if ( ! $dsn || ! extension_loaded( 'pdo_pgsql' ) ) {
			$this->markTestSkipped( 'No PostgreSQL server configured (NFIELDS_PGSQL_DSN).' );
		}
		preg_match( '/host=([^;]+)/', $dsn, $h );
		preg_match( '/port=(\d+)/', $dsn, $p );
		preg_match( '/dbname=([^;]+)/', $dsn, $d );
		$user      = (string) getenv( 'NFIELDS_PGSQL_USER' );
		$password  = (string) getenv( 'NFIELDS_PGSQL_PASSWORD' );
		$this->pdo = new PDO( $dsn, $user, $password, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->pdo->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
		( new PgsqlMigrator( $this->pdo, self::SCHEMA ) )->run();
		$config       = new PgsqlConfig( $h[1] ?? '127.0.0.1', $d[1] ?? 'nftest', $user, $password, (int) ( $p[1] ?? 5432 ), 'disable', '', 1, 5000, false, self::SCHEMA, 1 );
		$this->db     = new PgsqlBackend( new PgsqlConnection( $config, new CircuitBreaker( new ArrayBreakerStore(), 3, 30, 10 ) ), fn(): int => 1 );
		$this->fields = new FieldMap( $this->db );
		$this->store  = new Store( $this->db, $this->fields );
		$this->pivot  = new Pivot( $this->db, $this->fields, $this->store, new Dictionary( $this->db ) );
		$this->fields->register( 'field_t_title', 'title', DataTable::Str );
		$this->fields->register( 'field_t_price', 'price', DataTable::Dec );
		$this->fields->register( 'field_t_start', 'start', DataTable::Date );
		$this->fields->register( 'field_t_cap', 'cap', DataTable::Int );
		$this->fields->register( 'field_t_body', 'body', DataTable::Text );
		$this->fields->register( 'field_t_meta', 'meta', DataTable::Json );
		$this->fields->register( 'field_t_rel', 'related', DataTable::Int, true );
		$s = $this->fields->register( 'field_t_sessions', 'sessions', DataTable::Rows );
		$this->fields->register( 'field_t_s_name', 'name', DataTable::Str, false, $s->id );
		$this->fields->register( 'field_t_s_len', 'length', DataTable::Int, false, $s->id );
		$this->fields->register( 'field_t_s_spk', 'speakers', DataTable::Int, true, $s->id );
	}


	public function test_prime_many_reads_every_table_in_one_union(): void {
		$o    = ObjectType::Post;
		$meta = array(
			'b' => 1,
			'a' => array( 'x', 'y' ),
		);
		foreach ( array( 201, 202 ) as $id ) {
			$this->store->set( $o, $id, 'field_t_title', "Title {$id}" );
			$this->store->set( $o, $id, 'field_t_price', '12.5' );
			$this->store->set( $o, $id, 'field_t_body', str_repeat( 'long ', 100 ) . $id );
			$this->store->set( $o, $id, 'field_t_meta', $meta );
		}
		$fresh = new Store( $this->db, new FieldMap( $this->db ) );
		$fresh->primeMany( $o, array( 201, 202, 203 ) );
		$this->assertSame( 'Title 202', $fresh->get( $o, 202, 'field_t_title' ) );
		$this->assertSame( str_repeat( 'long ', 100 ) . '201', $fresh->get( $o, 201, 'field_t_body' ) );
		$this->assertSame( $meta, $fresh->get( $o, 201, 'field_t_meta' ), 'JSON comes back as saved, key order included.' );
		$this->assertEquals( 12.5, $fresh->get( $o, 202, 'field_t_price' ) );
		$this->assertNull( $fresh->get( $o, 203, 'field_t_title' ) );
	}
	protected function tearDown(): void {
		$this->pdo?->exec( 'DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE' );
	}

	public function test_scalar_round_trip(): void {
		$o = ObjectType::Post;
		$this->store->set( $o, 101, 'field_t_title', 'Hello' );
		$this->store->set( $o, 101, 'field_t_price', '12.5' );
		$this->store->set( $o, 101, 'field_t_start', '2026-03-01 10:00:00' );
		$this->store->set( $o, 101, 'field_t_cap', 42 );
		$this->store->set( $o, 101, 'field_t_body', str_repeat( 'x', 1000 ) );
		$this->store->set( $o, 101, 'field_t_meta', array( 'a' => array( 1, 2 ) ) );

		$this->assertSame( 'Hello', $this->store->get( $o, 101, 'field_t_title' ) );
		$this->assertEquals( 12.5, $this->store->get( $o, 101, 'field_t_price' ) );
		$this->assertSame( '2026-03-01 10:00:00', $this->store->get( $o, 101, 'field_t_start' ) );
		$this->assertSame( 42, $this->store->get( $o, 101, 'field_t_cap' ) );
		$this->assertSame( 1000, strlen( $this->store->get( $o, 101, 'field_t_body' ) ) );
		$this->assertSame( array( 'a' => array( 1, 2 ) ), $this->store->get( $o, 101, 'field_t_meta' ) );

		$this->store->set( $o, 101, 'field_t_title', 'Changed' );
		$this->assertSame( 'Changed', $this->store->get( $o, 101, 'field_t_title' ) );
		$this->store->delete( $o, 101, 'field_t_title' );
		$this->assertNull( $this->store->get( $o, 101, 'field_t_title' ) );
		$this->assertSame( 42, $this->store->get( $o, 101, 'field_t_cap' ) );
	}

	public function test_isolation_and_delete_object(): void {
		$this->store->set( ObjectType::Post, 101, 'field_t_cap', 1 );
		$this->store->set( ObjectType::Post, 102, 'field_t_cap', 2 );
		$this->store->set( ObjectType::Term, 101, 'field_t_cap', 3 );
		$this->assertSame( 3, $this->store->get( ObjectType::Term, 101, 'field_t_cap' ) );
		$this->store->deleteObject( ObjectType::Post, 101 );
		$this->assertNull( $this->store->get( ObjectType::Post, 101, 'field_t_cap' ) );
		$this->assertSame( 2, $this->store->get( ObjectType::Post, 102, 'field_t_cap' ) );
		$this->assertSame( 3, $this->store->get( ObjectType::Term, 101, 'field_t_cap' ) );
	}

	public function test_relationship_order(): void {
		$o = ObjectType::Post;
		$this->store->set( $o, 101, 'field_t_rel', array( 9, 3, 7, 3 ) );
		$this->assertSame( array( 9, 3, 7, 3 ), $this->store->get( $o, 101, 'field_t_rel' ) );
		$this->store->set( $o, 101, 'field_t_rel', array( 5 ) );
		$this->assertSame( array( 5 ), $this->store->get( $o, 101, 'field_t_rel' ) );
		$this->store->set( $o, 101, 'field_t_rel', array() );
		$this->assertSame( array(), $this->store->get( $o, 101, 'field_t_rel' ) );
	}

	public function test_multi_off_keeps_the_first_value(): void {
		$o = ObjectType::Post;
		$this->store->set( $o, 151, 'field_t_rel', array( 9, 3, 7 ) );
		$this->store->set( $o, 152, 'field_t_rel', array( 4 ) );
		$retype = new \NFields\Storage\FieldRetype( $this->db, $this->fields );
		$def    = $this->fields->byKey( 'field_t_rel' );
		$this->assertSame( 2, $retype->extraValues( $def ) );
		$this->assertSame( $def->id, $retype->retype( $def, DataTable::Int, false )->id );
		$fresh = new Store( $this->db, new FieldMap( $this->db ) );
		$this->assertSame( 9, $fresh->get( $o, 151, 'field_t_rel' ) );
		$this->assertSame( 4, $fresh->get( $o, 152, 'field_t_rel' ) );
		$retype->retype( $this->fields->byKey( 'field_t_rel' ), DataTable::Int, true );
		$fresh = new Store( $this->db, new FieldMap( $this->db ) );
		$this->assertSame( array( 9 ), $fresh->get( $o, 151, 'field_t_rel' ) );
	}

	public function test_series_round_trip_and_off_type_values(): void {
		$o    = ObjectType::Post;
		$rows = array(
			array(
				'name'     => 'Keynote',
				'length'   => 60,
				'speakers' => array( 4, 2 ),
			),
			array(
				'name'     => 'Panel',
				'length'   => 45,
				'speakers' => array(),
			),
			array(
				'name'     => 'Break',
				'length'   => null,
				'speakers' => array( 8 ),
			),
		);
		$this->store->setRows( $o, 101, 'field_t_sessions', $rows );
		$this->assertSame( $rows, $this->store->getRows( $o, 101, 'field_t_sessions' ) );
		$this->store->setRows( $o, 101, 'field_t_sessions', array_slice( $rows, 1 ) );
		$this->assertSame( array_slice( $rows, 1 ), $this->store->getRows( $o, 101, 'field_t_sessions' ) );

		// An array in a scalar field is kept as is in nfields_json.
		$websites = array(
			array(
				'business' => 'https://example.com/',
				'booking'  => '',
			),
		);
		$this->store->set( $o, 102, 'field_t_title', $websites );
		// Kept as saved, key order included, as MySQL does (PostgreSQL migration 4: json, not jsonb).
		$this->assertSame( $websites, $this->store->get( $o, 102, 'field_t_title' ) );
		$map = array(
			3 => 'three',
			1 => 'one',
			'z' => array( 'b' => 1, 'a' => 2 ),
		);
		$this->store->set( $o, 102, 'field_t_title', $map );
		$this->assertSame( $map, $this->store->get( $o, 102, 'field_t_title' ) );
		$this->store->set( $o, 102, 'field_t_title', 'Plain' );
		$this->assertSame( 'Plain', $this->store->get( $o, 102, 'field_t_title' ) );
	}

	public function test_slot_and_dimension_columns_are_unpadded_varchar(): void {
		$types = $this->pdo->query( "SELECT table_name || '.' || column_name AS c, data_type FROM information_schema.columns WHERE table_schema = '" . self::SCHEMA . "' AND ((table_name = 'nfields_pivot_slots' AND column_name = 'slot') OR (table_name = 'nfields_count' AND column_name = 'dim'))" )->fetchAll( PDO::FETCH_KEY_PAIR );
		ksort( $types );
		$this->assertSame(
			array(
				'nfields_count.dim'        => 'character varying',
				'nfields_pivot_slots.slot' => 'character varying',
			),
			$types
		);
	}

	public function test_pivot_set_id_is_stable_and_race_safe(): void {
		$a = $this->pivot->setId( ObjectType::Post, 'event' );
		$this->assertSame( $a, $this->pivot->setId( ObjectType::Post, 'event' ) );
		$b = $this->pivot->setId( ObjectType::Post, 'page' );
		$this->assertNotSame( $a, $b );
		$this->assertSame( $b, $this->pivot->setId( ObjectType::Post, 'page' ) );
		$this->assertSame( $a, $this->pivot->setId( ObjectType::Post, 'event' ) );
		// The insert a concurrent request would run after the read: no error, no second row.
		$sql = $this->db->dialect()->upsert( $this->db->table( 'nfields_pivot_sets' ), array( 'object_type', 'subtype' ), array() );
		$this->assertSame( 0, $this->db->execute( $sql, array( ObjectType::Post->value, 'event' ) ) );
		$this->assertSame( 2, (int) $this->db->select( 'SELECT COUNT(*) AS n FROM ' . $this->db->table( 'nfields_pivot_sets' ) )[0]['n'] );
	}

	public function test_slots_and_pivot_write_through(): void {
		$o  = ObjectType::Post;
		$id = $this->pivot->setId( $o, 'event' );
		$this->pivot->assignSlot( $id, 'field_t_cap', 'i1' );
		$this->pivot->assignSlot( $id, 'field_t_title', 's1' );
		$this->assertSame( array( 'i1', 's1' ), array_keys( $this->pivot->slots( $id ) ), 'Slot names come back without padding.' );

		$this->store->set( $o, 201, 'field_t_cap', 7 );
		$this->store->set( $o, 201, 'field_t_title', 'red' );
		$core = array(
			'status'      => 1,
			'author_id'   => 2,
			'parent_id'   => 0,
			'published'   => '2026-01-02 03:04:05',
			'modified'    => '2026-01-02 03:04:05',
			'menu_order'  => 0,
			'title'       => 'T',
		);
		$this->pivot->sync( $id, 201, $core );
		$this->pivot->sync( $id, 201, array_merge( $core, array( 'modified' => null, 'title' => null ) ) );
		$row = $this->db->select( 'SELECT status, i1, title, modified FROM ' . $this->db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ? AND object_id = ?', array( $id, 201 ) )[0];
		$this->assertSame( '1', $row['status'] );
		$this->assertSame( '7', $row['i1'] );
		$this->assertNull( $row['title'] );
		$this->assertNull( $row['modified'] );
		$this->assertSame( 2, $this->pivot->writeVersion( $id ) );
		$dims = array_column( $this->db->select( 'SELECT dim FROM ' . $this->db->table( 'nfields_count' ) . ' WHERE pivot_id = ? ORDER BY dim', array( $id ) ), 'dim' );
		$this->assertSame( array( '*', 's1' ), $dims, 'Count dimensions come back without padding.' );
		$this->pivot->remove( $id, 201 );
		$this->assertSame( array(), $this->db->select( 'SELECT 1 FROM ' . $this->db->table( 'nfields_pivot' ) . ' WHERE pivot_id = ?', array( $id ) ) );
	}
}

// The WordPress functions the store and pivot call, for a run outside WordPress.
// phpcs:disable
if ( ! function_exists( 'get_option' ) ) {
	$GLOBALS['nfields_test_options'] = array();
	function get_option( $k, $d = false ) {
		return $GLOBALS['nfields_test_options'][ $k ] ?? $d;
	}
	function update_option( $k, $v ) {
		$GLOBALS['nfields_test_options'][ $k ] = $v;
		return true;
	}
	if ( ! function_exists( 'do_action' ) ) {
		function do_action( ...$a ) {}
	}
	function apply_filters( $t, $v, ...$a ) {
		return $v;
	}
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $v, $f = 0 ) {
			return json_encode( $v, $f );
		}
	}
	function get_post_type( $i = 0 ) {
		return 'event';
	}
	function get_current_blog_id() {
		return 1;
	}
	function is_multisite() {
		return false;
	}
	function wp_cache_get( ...$a ) {
		return false;
	}
	function wp_cache_set( ...$a ) {
		return true;
	}
	function wp_cache_delete( ...$a ) {
		return true;
	}
	function wp_cache_get_last_changed( ...$a ) {
		return '1';
	}
	function wp_using_ext_object_cache() {
		return false;
	}
}

<?php
/**
 * N+1 detector and the 20-card listing gate (WP 3.5e).
 *
 * @package NF
 */

use NFields\Loading\Detector;
use NFields\Loading\FieldLoader;
use NFields\Loading\Primer;
use NFields\Loading\ResultSetRegistry;
use NFields\Loading\With;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Lone loads past the threshold fire `nfields/debug/n_plus_one`; a 20-card listing stays within 15 queries.
 */
class DetectorTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Post IDs created by a test.
	 *
	 * @var int[]
	 */
	private array $ids = array();

	/**
	 * Set up tables and fields.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t35e%' ) );
		$fields->flush();
		$fields->register( 'field_t35e_title', 'title', DataTable::Str );
		$fields->register( 'field_t35e_venue', 'venue', DataTable::Int );
		$fields->register( 'field_t35e_city', 'city', DataTable::Str );
		$series = $fields->register( 'field_t35e_rows', 'rows', DataTable::Rows );
		$fields->register( 'field_t35e_rows_name', 'name', DataTable::Str, false, $series->id );
		$this->store = new Store( $db, $fields );
		add_filter( 'nfields/debug/enabled', '__return_true' );
		add_filter(
			'nfields/loading/describe_field',
			static function ( $field, array $q ) {
				$map = array(
					'venue' => array(
						'key'  => 'field_t35e_venue',
						'type' => 'post_object',
					),
					'city'  => array(
						'key'  => 'field_t35e_city',
						'type' => 'text',
					),
				);
				return $map[ $q['name'] ] ?? $field;
			},
			10,
			2
		);
	}

	/**
	 * Remove this test's rows.
	 */
	public function tear_down() {
		remove_all_filters( 'nfields/loading/describe_field' );
		remove_all_actions( 'nfields/debug/n_plus_one' );
		foreach ( $this->ids as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
		}
		parent::tear_down();
	}

	/**
	 * Six lone loads of one field fire the action once; five do not.
	 *
	 * @return void
	 */
	public function test_fires_after_five_lone_loads(): void {
		$this->ids = self::factory()->post->create_many( 7 );
		$fired     = array();
		add_action(
			'nfields/debug/n_plus_one',
			static function ( $field, $count, $caller ) use ( &$fired ) {
				$fired[] = array( $field, $count, $caller );
			},
			10,
			3
		);
		$loader = new FieldLoader( $this->store, new ResultSetRegistry(), null, new Detector() );
		foreach ( array_slice( $this->ids, 0, 5 ) as $id ) {
			$loader->get( $id, 'field_t35e_title' );
		}
		$this->assertSame( array(), $fired );
		$loader->get( $this->ids[5], 'field_t35e_title' );
		$loader->get( $this->ids[6], 'field_t35e_title' );
		$this->assertCount( 1, $fired );
		$this->assertSame( 'field_t35e_title', $fired[0][0] );
		$this->assertSame( 6, $fired[0][1] );
		$this->assertArrayHasKey( 'line', $fired[0][2] );
	}

	/**
	 * Reads that go through a result set never count as lone loads.
	 *
	 * @return void
	 */
	public function test_set_loads_do_not_fire(): void {
		$this->ids = self::factory()->post->create_many( 10 );
		$fired     = 0;
		add_action(
			'nfields/debug/n_plus_one',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$registry = new ResultSetRegistry();
		$registry->register( $this->ids );
		$loader = new FieldLoader( $this->store, $registry, null, new Detector() );
		foreach ( $this->ids as $id ) {
			$loader->get( $id, 'field_t35e_title' );
		}
		$this->assertSame( 0, $fired );
	}

	/**
	 * With detection off, nothing fires.
	 *
	 * @return void
	 */
	public function test_off_outside_debug_mode(): void {
		remove_filter( 'nfields/debug/enabled', '__return_true' );
		add_filter( 'nfields/debug/enabled', '__return_false' );
		$this->ids = self::factory()->post->create_many( 8 );
		$fired     = 0;
		add_action(
			'nfields/debug/n_plus_one',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$loader = new FieldLoader( $this->store, new ResultSetRegistry(), null, new Detector() );
		foreach ( $this->ids as $id ) {
			$loader->get( $id, 'field_t35e_title' );
		}
		$this->assertSame( 0, $fired );
		remove_filter( 'nfields/debug/enabled', '__return_false' );
	}

	/**
	 * A 20-card listing (title, venue, venue city) costs at most 15 queries, with and without with().
	 *
	 * @return void
	 */
	public function test_twenty_card_listing_within_budget(): void {
		global $wpdb;
		$cards     = self::factory()->post->create_many( 20 );
		$venues    = self::factory()->post->create_many( 8 );
		$this->ids = array_merge( $cards, $venues );
		foreach ( $venues as $i => $venue ) {
			$this->store->set( ObjectType::Post, $venue, 'field_t35e_city', 'City ' . $i );
		}
		foreach ( $cards as $i => $card ) {
			$this->store->set( ObjectType::Post, $card, 'field_t35e_title', 'Card ' . $i );
			$this->store->set( ObjectType::Post, $card, 'field_t35e_venue', $venues[ $i % 8 ] );
		}
		$fired = 0;
		add_action(
			'nfields/debug/n_plus_one',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		$render = function ( FieldLoader $loader ) use ( $cards ): void {
			foreach ( $cards as $card ) {
				$loader->get( $card, 'field_t35e_title' );
				$venue = $loader->get( $card, 'field_t35e_venue' );
				$this->assertGreaterThan( 0, $venue );
				$loader->get( (int) $venue, 'field_t35e_city' );
			}
		};

		// Without with(): title and venue batch over the cards, but each venue's city loads alone (8 lone loads).
		$registry = new ResultSetRegistry();
		$registry->register( $cards );
		$loader = new FieldLoader( $this->store, $registry, new Primer(), new Detector() );
		$before = $wpdb->num_queries;
		$render( $loader );
		$lazy = $wpdb->num_queries - $before;
		$this->assertLessThanOrEqual( 15, $lazy );
		$fired_lazy = $fired;

		// With with(): the venue path is loaded up front.
		$registry = new ResultSetRegistry();
		$registry->register( $cards );
		$loader = new FieldLoader( $this->store, $registry, new Primer(), new Detector() );
		$before = $wpdb->num_queries;
		( new With( $loader, new Primer(), $registry ) )->run( $cards, array( 'venue.city' ) );
		$render( $loader );
		$eager = $wpdb->num_queries - $before;
		$this->assertLessThanOrEqual( 15, $eager );
		$this->assertSame( 1, $fired_lazy, 'unprimed venue city reads are lone loads' );
		$this->assertSame( $fired_lazy, $fired );
	}

	/**
	 * Collect `nfields/debug/n_plus_one` calls.
	 *
	 * @return array<int,array<int,mixed>> Reference-backed list of action arguments.
	 */
	private function &record(): array {
		$fired = array();
		add_action(
			'nfields/debug/n_plus_one',
			static function ( ...$args ) use ( &$fired ) {
				$fired[] = $args;
			},
			10,
			4
		);
		return $fired;
	}

	/**
	 * A flush between lone loads (chunk(), switch_blog) neither hides the N+1 nor reports it twice.
	 *
	 * @return void
	 */
	public function test_flush_keeps_counts_and_reports_once(): void {
		$this->ids = self::factory()->post->create_many( 14 );
		$fired     = &$this->record();
		$loader    = new FieldLoader( $this->store, new ResultSetRegistry(), null, new Detector() );
		foreach ( array_slice( $this->ids, 0, 6 ) as $id ) {
			$loader->get( $id, 'field_t35e_title' );
			$loader->flush();
		}
		$this->assertCount( 1, $fired, 'a flush after every read does not reset the count' );
		foreach ( array_slice( $this->ids, 6 ) as $id ) {
			$loader->get( $id, 'field_t35e_title' );
			$loader->flush();
		}
		$this->assertCount( 1, $fired, 'the field is reported once per request' );
	}

	/**
	 * Reads of a key NF does not store run no query and are not counted.
	 *
	 * @return void
	 */
	public function test_unknown_keys_are_not_counted(): void {
		$this->ids = self::factory()->post->create_many( 8 );
		$fired     = &$this->record();
		$loader    = new FieldLoader( $this->store, new ResultSetRegistry(), null, new Detector() );
		foreach ( $this->ids as $id ) {
			$this->assertNull( $loader->get( $id, 'field_t35e_missing' ) );
			$this->assertSame( array(), $loader->rows( $id, 'field_t35e_missing' ) );
		}
		$this->assertSame( array(), $fired );
	}

	/**
	 * Series rows report the plain field key, with 'rows' as the kind.
	 *
	 * @return void
	 */
	public function test_rows_report_plain_key_and_kind(): void {
		$this->ids = self::factory()->post->create_many( 6 );
		$fired     = &$this->record();
		$loader    = new FieldLoader( $this->store, new ResultSetRegistry(), null, new Detector() );
		foreach ( $this->ids as $id ) {
			$loader->rows( $id, 'field_t35e_rows' );
		}
		$this->assertCount( 1, $fired );
		$this->assertSame( 'field_t35e_rows', $fired[0][0] );
		$this->assertSame( 'rows', $fired[0][3] );
	}

	/**
	 * With() still batches a list it walked before, after the registry dropped that set to make room.
	 *
	 * @return void
	 */
	public function test_with_reregisters_a_list_the_registry_dropped(): void {
		$this->ids = self::factory()->post->create_many( 6 );
		$fired     = &$this->record();
		$registry  = new ResultSetRegistry();
		$loader    = new FieldLoader( $this->store, $registry, new Primer(), new Detector() );
		$with      = new With( $loader, new Primer(), $registry );
		$with->run( $this->ids, array( 'city' ) );
		for ( $i = 0; $i < ResultSetRegistry::MAX_SETS; $i++ ) {
			$registry->register( array( 800000 + $i * 2, 800001 + $i * 2 ) );
		}
		$this->assertFalse( $registry->inSet( $this->ids[0] ), 'the first set was dropped' );
		$with->run( $this->ids, array( 'venue' ) );
		$this->assertTrue( $registry->inSet( $this->ids[0] ) );
		$this->assertSame( array(), $fired );
	}

	/**
	 * The caller skips NF, core and vendor frames, also with Windows paths.
	 *
	 * @return void
	 */
	public function test_caller_skips_internal_frames_on_windows_paths(): void {
		$root   = 'C:\\xampp\\htdocs\\wp-content\\plugins\\normalized-fields';
		$frames = array(
			array(
				'file' => $root . '\\src\\Loading\\Detector.php',
				'line' => 76,
			),
			array(
				'file' => $root . '\\src\\Loading\\FieldLoader.php',
				'line' => 81,
			),
			array(
				'file' => 'C:\\xampp\\htdocs\\wp-includes\\class-wp-hook.php',
				'line' => 324,
			),
			array(
				'file' => 'C:\\xampp\\htdocs\\wp-content\\themes\\t\\vendor\\lib\\Helper.php',
				'line' => 9,
			),
			array(
				'file' => 'C:\\xampp\\htdocs\\wp-content\\themes\\t\\card.php',
				'line' => 12,
			),
			array(
				'file' => 'C:\\xampp\\htdocs\\wp-admin\\admin.php',
				'line' => 3,
			),
			array(
				'file' => 'C:\\xampp\\htdocs\\wp-content\\themes\\t\\index.php',
				'line' => 40,
			),
		);
		$caller = Detector::pick( $frames, $root );
		$this->assertSame( 'C:\\xampp\\htdocs\\wp-content\\themes\\t\\card.php', $caller['file'] );
		$this->assertSame( 12, $caller['line'] );
		$this->assertSame( array( 12, 40 ), array_column( $caller['trail'], 'line' ) );
	}
}

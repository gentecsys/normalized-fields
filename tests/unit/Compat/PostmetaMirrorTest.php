<?php
/**
 * Layer 4 postmeta mirror.
 *
 * @package NF
 */

use NFields\Compat\PostmetaMirror;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Write-only copy of chosen scalar fields in wp_postmeta.
 *
 * @covers \NFields\Compat\PostmetaMirror
 */
class PostmetaMirrorTest extends WP_UnitTestCase {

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
	 * Mirror under test.
	 *
	 * @var PostmetaMirror
	 */
	private PostmetaMirror $mirror;

	/**
	 * Keys chosen to mirror.
	 *
	 * @var string[]
	 */
	private array $chosen = array( 'field_t48n', 'field_t48t', 'field_t48m', 'field_t48s' );

	/**
	 * Create tables, fields and the mirror.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t48%' ) );
		$fields      = new FieldMap( $db );
		$this->store = new Store( $db, $fields );
		$fields->register( 'field_t48n', 't48_num', DataTable::Int );
		$fields->register( 'field_t48t', 't48_text', DataTable::Str );
		$fields->register( 'field_t48m', 't48_multi', DataTable::Str, true );
		$fields->register( 'field_t48s', 't48_series', DataTable::Rows );
		$fields->register( 'field_t48o', 't48_off', DataTable::Str );
		$fields->register( 'field_t48x', 't48_select_multiple', DataTable::Str );
		$fields->register( 'field_t48g', 't48_gallery', DataTable::Int );
		$types        = array(
			'field_t48n' => 'number',
			'field_t48t' => 'text',
			'field_t48m' => 'select',
			'field_t48s' => 'repeater',
			'field_t48o' => 'text',
			'field_t48x' => 'select',
			'field_t48g' => 'gallery',
		);
		$this->mirror = new PostmetaMirror(
			$this->store,
			$fields,
			static fn( string $k ): array|false => isset( $types[ $k ] ) ? array(
				'type'     => $types[ $k ],
				'multiple' => 'field_t48x' === $k ? 1 : 0,
			) : false,
			fn(): array => $this->chosen
		);
		$this->mirror->register();
		// The DDL above commits, so copies left by earlier tests stay: start from none.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test clears its own meta keys.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( 't48_' ) . '%', $wpdb->esc_like( '_t48_' ) . '%' ) );
		$this->post = self::factory()->post->create();
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		remove_action( 'nfields/store/changed', array( $this->mirror, 'onStoreChanged' ), 20 );
		$this->store->deleteObject( ObjectType::Post, $this->post );
		parent::tear_down();
	}

	/**
	 * Count raw rows for a key.
	 *
	 * @param string $key Meta key.
	 * @return int
	 */
	private function rows( string $key ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test reads the core table directly.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $this->post, $key ) );
	}

	/**
	 * Raw value for a key.
	 *
	 * @param string $key Meta key.
	 * @return string|null
	 */
	private function raw( string $key ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test reads the core table directly.
		return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $this->post, $key ) );
	}

	/**
	 * A saved scalar appears in wp_postmeta and follows changes and deletes.
	 */
	public function test_scalar_is_mirrored_updated_and_removed(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48n', 7 );
		$this->assertSame( '7', $this->raw( 't48_num' ) );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48n', 9 );
		$this->assertSame( '9', $this->raw( 't48_num' ) );
		$this->assertSame( 1, $this->rows( 't48_num' ) );
		$this->assertSame( 'field_t48n', $this->raw( '_t48_num' ) );
		$this->store->delete( ObjectType::Post, $this->post, 'field_t48n' );
		$this->assertSame( 0, $this->rows( 't48_num' ) );
		$this->assertSame( 0, $this->rows( '_t48_num' ) );
	}

	/**
	 * A meta row of the same name that NF did not write is left alone when NF has no value for the field.
	 */
	public function test_leaves_rows_it_did_not_write(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB -- Test writes rows as another plugin would.
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $this->post,
				'meta_key'   => 't48_num',
				'meta_value' => 'foreign',
			)
		);
		// phpcs:enable WordPress.DB
		$this->store->set( ObjectType::Post, $this->post, 'field_t48t', 'another field' );
		$this->assertSame( 'foreign', $this->raw( 't48_num' ) );
		$this->assertSame( 0, $this->rows( '_t48_num' ) );
	}

	/**
	 * A copy with ACF's key row (a site that came from ACF) is removed when NF's value is deleted.
	 */
	public function test_removes_a_copy_with_its_key_row(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB -- Test writes the rows ACF left behind.
		foreach ( array(
			't48_num'  => '5',
			'_t48_num' => 'field_t48n',
		) as $key => $value ) {
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $this->post,
					'meta_key'   => $key,
					'meta_value' => $value,
				)
			);
		}
		// phpcs:enable WordPress.DB
		$this->store->set( ObjectType::Post, $this->post, 'field_t48n', 6 );
		$this->assertSame( '6', $this->raw( 't48_num' ) );
		$this->assertSame( 1, $this->rows( '_t48_num' ) );
		$this->store->delete( ObjectType::Post, $this->post, 'field_t48n' );
		$this->assertSame( 0, $this->rows( 't48_num' ) );
		$this->assertSame( 0, $this->rows( '_t48_num' ) );
	}

	/**
	 * Fields not chosen, multi-valued fields and Series are never mirrored.
	 */
	public function test_only_chosen_scalar_fields(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48o', 'not chosen' );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48m', array( 'a', 'b' ) );
		$this->store->setRows( ObjectType::Post, $this->post, 'field_t48s', array( array() ) );
		$this->assertSame( 0, $this->rows( 't48_off' ) );
		$this->assertSame( 0, $this->rows( 't48_multi' ) );
		$this->assertSame( 0, $this->rows( 't48_series' ) );
		$this->assertNull( $this->mirror->mirrorable( 'field_t48m' ) );
		$this->assertNull( $this->mirror->mirrorable( 'field_t48s' ) );
		$this->assertNull( $this->mirror->mirrorable( 'field_t48x' ) ); // A select with multiple on.
		$this->assertNull( $this->mirror->mirrorable( 'field_t48g' ) ); // Not a scalar type.
		$this->assertNull( $this->mirror->mirrorable( 'field_missing' ) );
		$this->assertNotNull( $this->mirror->mirrorable( 'field_t48t' ) );
	}

	/**
	 * Nothing is mirrored by default, and a raw edit of the copy is never read back.
	 */
	public function test_off_by_default_and_never_read_back(): void {
		$this->chosen = array();
		$this->mirror->reset();
		$this->store->set( ObjectType::Post, $this->post, 'field_t48t', 'one' );
		$this->assertSame( 0, $this->rows( 't48_text' ) );
		$this->chosen = array( 'field_t48t' );
		$this->mirror->reset();
		$this->store->set( ObjectType::Post, $this->post, 'field_t48t', 'two' );
		global $wpdb;
		// phpcs:disable WordPress.DB -- Test edits the copy as raw SQL would.
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => 'raw edit' ),
			array(
				'post_id'  => $this->post,
				'meta_key' => 't48_text',
			)
		);
		// phpcs:enable WordPress.DB
		$this->assertSame( 'two', $this->store->get( ObjectType::Post, $this->post, 'field_t48t' ) );
	}

	/**
	 * While the schema is behind the mirror writes nothing and flags a re-sync.
	 */
	public function test_skips_while_schema_is_behind(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48t', 'kept' );
		update_option( NFields\Install\Upgrader::OPTION, 1 );
		remove_action( 'nfields/store/changed', array( $this->mirror, 'onStoreChanged' ), 20 );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48t', 'changed' );
		$fired = 0;
		add_action(
			'nfields/compat/mirror_schema_behind',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$this->mirror->onStoreChanged( ObjectType::Post->value, $this->post );
		$this->assertSame( 1, $fired );
		$this->assertSame( 'kept', $this->raw( 't48_text' ) );
		$this->assertNotFalse( get_option( NFields\Install\Upgrader::NEEDS_RESYNC ) );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
	}

	/**
	 * Change or remove a copy the way raw SQL would, behind the mirror's back.
	 *
	 * @param int         $id    Post ID.
	 * @param string      $key   Meta key.
	 * @param string|null $value New value, null to delete the row.
	 */
	private function rawSet( int $id, string $key, ?string $value ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- Test writes the core table directly.
		if ( null === $value ) {
			$wpdb->delete(
				$wpdb->postmeta,
				array(
					'post_id'  => $id,
					'meta_key' => $key,
				)
			);
			return;
		}
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => $value ),
			array(
				'post_id'  => $id,
				'meta_key' => $key,
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
	}

	/**
	 * Raw SQL changes to a copy are counted, and rewritten only when asked.
	 */
	public function test_drift_check_reports_and_fixes(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48n', 7 );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48t', 'same' );
		$this->rawSet( $this->post, 't48_num', '99' );
		$report = $this->mirror->checkBatch( 'field_t48n', 1, 0, 100, false );
		$this->assertSame( 1, $report['checked'] );
		$this->assertSame( 1, $report['drifted'] );
		$this->assertSame( 0, $report['fixed'] );
		$this->assertSame( '99', $this->raw( 't48_num' ) );
		$this->assertSame( 0, $this->mirror->checkBatch( 'field_t48t', 1, 0, 100, false )['drifted'] );
		$report = $this->mirror->checkBatch( 'field_t48n', 1, 0, 100, true );
		$this->assertSame( 1, $report['fixed'] );
		$this->assertSame( '7', $this->raw( 't48_num' ) );
		$this->assertSame( 0, $this->mirror->checkBatch( 'field_t48n', 1, 0, 100, false )['drifted'] );
	}

	/**
	 * A copy deleted by raw SQL while its key row stays is drift; batches page by meta ID.
	 */
	public function test_drift_check_finds_a_deleted_copy_and_pages(): void {
		$other = self::factory()->post->create();
		$this->store->set( ObjectType::Post, $this->post, 'field_t48n', 1 );
		$this->store->set( ObjectType::Post, $other, 'field_t48n', 2 );
		$this->rawSet( $other, 't48_num', null );
		$first = $this->mirror->checkBatch( 'field_t48n', 1, 0, 1, false );
		$this->assertTrue( $first['more'] );
		$this->assertSame( 0, $first['drifted'] );
		$second = $this->mirror->checkBatch( 'field_t48n', 1, $first['last'], 1, false );
		$this->assertFalse( $second['more'] );
		$this->assertSame( 1, $second['drifted'] );
		$this->store->deleteObject( ObjectType::Post, $other );
	}

	/**
	 * The job walks every mirrored field and keeps its result.
	 */
	public function test_drift_job_records_its_result(): void {
		delete_option( PostmetaMirror::DRIFT_OPTION );
		$this->store->set( ObjectType::Post, $this->post, 'field_t48n', 7 );
		$this->rawSet( $this->post, 't48_num', '5' );
		$job   = new NFields\Compat\MirrorDriftJob( $this->mirror );
		$state = $job->init( array() );
		$steps = 0;
		while ( empty( $state['done'] ) && $steps < 100 ) {
			$state = $job->step( $state );
			++$steps;
		}
		$this->assertTrue( $state['done'] );
		$this->assertSame( 1, $state['drifted'] );
		$this->assertSame( 0, $state['fixed'] );
		$last = get_option( PostmetaMirror::DRIFT_OPTION );
		$this->assertSame( 1, $last['drifted'] );
		$this->assertSame( '5', $this->raw( 't48_num' ) );
	}

	/**
	 * Health listing: mirrored fields with their copy counts; unmirrorable fields are left out.
	 */
	public function test_usage_counts_copies(): void {
		$this->store->set( ObjectType::Post, $this->post, 'field_t48n', 7 );
		$usage = array_column( $this->mirror->usage(), 'rows', 'name' );
		$this->assertSame( 1, $usage['t48_num'] );
		$this->assertArrayNotHasKey( 't48_series', $usage );
	}

	/**
	 * The scheduled event queues the job only while fields are mirrored.
	 */
	public function test_cron_event_queues_the_job_and_schedule_follows_the_choice(): void {
		$started = array();
		$mirror  = new PostmetaMirror(
			$this->store,
			new FieldMap( nfields_db() ),
			static fn(): array|false => false,
			fn(): array => $this->chosen,
			static function ( array $args ) use ( &$started ): string {
				$started[] = $args;
				return 'id';
			}
		);
		$mirror->queueCheck();
		$this->assertSame( array( array( 'fix' => false ) ), $started );
		$none = new PostmetaMirror(
			$this->store,
			new FieldMap( nfields_db() ),
			static fn(): array|false => false,
			static fn(): array => array(),
			static function () use ( &$started ): string {
				$started[] = 'none';
				return '';
			}
		);
		$none->queueCheck();
		$this->assertCount( 1, $started );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_clear_scheduled_hook( PostmetaMirror::CRON_EVENT );
		$mirror->syncSchedule();
		$this->assertNotFalse( wp_next_scheduled( PostmetaMirror::CRON_EVENT ) );
		$none->syncSchedule();
		$this->assertFalse( wp_next_scheduled( PostmetaMirror::CRON_EVENT ) );
	}
}

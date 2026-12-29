<?php
/**
 * Meta backup at standalone (WP 4.4c3).
 *
 * @package NF
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery

use NFields\Core\Ownership;
use NFields\Core\Stage;
use NFields\Core\StageCommand;
use NFields\Install\Upgrader;
use NFields\Migration\MetaBackup;
use NFields\Migration\SwitchReport;

require_once dirname( __DIR__ ) . '/Core/JobCommandTestCli.php';

/**
 * Rows of a collection's fields go into the backup, mirrored and foreign rows stay, and a restore is exact.
 */
class MetaBackupTest extends WP_UnitTestCase {

	/**
	 * Backup under test.
	 *
	 * @var MetaBackup
	 */
	private MetaBackup $backup;

	/**
	 * Fields of the test collection.
	 *
	 * @var array<int,array<string,string>>
	 */
	private array $fields = array(
		array(
			'key'  => 'field_title',
			'name' => 'subtitle',
			'type' => 'text',
		),
		array(
			'key'        => 'field_rows',
			'name'       => 'rows',
			'type'       => 'repeater',
			'sub_fields' => array(
				array(
					'name' => 'label',
					'type' => 'text',
				),
			),
		),
		array(
			'key'  => 'field_kept',
			'name' => 'kept',
			'type' => 'text',
		),
	);

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$db = new \NFields\Backend\MysqlBackend();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_meta_backup' ) );
		$this->backup = new MetaBackup( $db );
	}

	/**
	 * Core meta rows of a post, by key.
	 *
	 * @param int $id Post ID.
	 * @return array<string,string>
	 */
	private function rows( int $id ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $id ), ARRAY_A ) as $row ) {
			if ( ! in_array( $row['meta_key'], array( '_pingme', '_encloseme' ), true ) ) { // Added by core on post creation.
				$out[ $row['meta_key'] ] = $row['meta_value'];
			}
		}
		return $out;
	}

	/**
	 * A post with ACF-style rows for the three fields.
	 *
	 * @return int
	 */
	private function post(): int {
		$id = self::factory()->post->create();
		foreach ( array(
			'subtitle'      => 'Hello',
			'_subtitle'     => 'field_title',
			'rows'          => '2',
			'_rows'         => 'field_rows',
			'rows_0_label'  => 'a',
			'_rows_0_label' => 'field_x',
			'rows_1_label'  => 'b',
			'_rows_1_label' => 'field_x',
			'kept'          => 'stay',
			'_kept'         => 'field_kept',
			'_edit_lock'    => 'other',
		) as $key => $value ) {
			add_post_meta( $id, $key, $value );
		}
		return $id;
	}

	/**
	 * Values and references move; the mirrored field and other plugins' rows stay.
	 */
	public function test_move_takes_unmirrored_rows_only(): void {
		$id      = $this->post();
		$foreign = self::factory()->post->create();
		add_post_meta( $foreign, 'subtitle', 'not ours' ); // No `_subtitle` reference naming the field.
		$report = $this->backup->move( 'group_t', $this->fields, array( 'field_kept' ), 1 );
		$this->assertSame( 8, $report['rows'] );
		$this->assertSame( 1, $report['objects'] ); // One post, with two of its fields moved.
		$this->assertSame( 0, $report['failed'] );
		$this->assertSame(
			array(
				'kept'       => 'stay',
				'_kept'      => 'field_kept',
				'_edit_lock' => 'other',
			),
			$this->rows( $id )
		);
		$this->assertSame( array( 'subtitle' => 'not ours' ), $this->rows( $foreign ) );
		$this->assertSame( 8, $this->backup->lists()[0]['rows'] );
	}

	/**
	 * A group takes its own sub-fields' rows, not those of a separate field whose name starts the same.
	 */
	public function test_group_leaves_a_field_with_a_longer_name(): void {
		$id = self::factory()->post->create();
		foreach ( array(
			'hero'             => '',
			'_hero'            => 'field_hero',
			'hero_image'       => 'g',
			'_hero_image'      => 'field_g',
			'hero_image_size'  => 'big',
			'_hero_image_size' => 'field_s',
		) as $key => $value ) {
			add_post_meta( $id, $key, $value );
		}
		$group = array(
			'key'        => 'field_hero',
			'name'       => 'hero',
			'type'       => 'group',
			'sub_fields' => array(
				array(
					'name' => 'image',
					'type' => 'image',
				),
			),
		);
		$this->backup->move( 'group_t', array( $group ), array(), 1 );
		$this->assertSame(
			array(
				'hero_image_size'  => 'big',
				'_hero_image_size' => 'field_s',
			),
			$this->rows( $id )
		);
	}

	/**
	 * Rows made on one site are backed up in that site's table and leave the other site alone.
	 *
	 * @group ms-required
	 */
	public function test_multisite_tables_are_per_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		// Creating the site and its tables commits the test's transaction, so it comes before any row of this test.
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		NFields\Install\Schema::install();
		restore_current_blog();
		$one = $this->post();
		switch_to_blog( $blog );
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$db = new \NFields\Backend\MysqlBackend();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_meta_backup' ) );
		$two = $this->post();
		$ms  = new MetaBackup( $db );
		$this->assertSame( 10, $ms->move( 'group_t', $this->fields, array(), 1 )['rows'] );
		$this->assertSame( 10, $ms->lists()[0]['rows'] );
		restore_current_blog();
		$this->assertSame( 'Hello', get_post_meta( $one, 'subtitle', true ) );
		$this->assertSame( array(), $this->backup->lists() );
		switch_to_blog( $blog );
		$this->assertSame( 10, $ms->restore( 'group_t' )['restored'] );
		$this->assertSame( 'Hello', get_post_meta( $two, 'subtitle', true ) );
		restore_current_blog();
	}

	/**
	 * A dry run counts and changes nothing.
	 */
	public function test_dry_run_changes_nothing(): void {
		$id     = $this->post();
		$before = $this->rows( $id );
		$report = $this->backup->move( 'group_t', $this->fields, array(), 1, true );
		$this->assertSame( 10, $report['rows'] );
		$this->assertSame( $before, $this->rows( $id ) );
		$this->assertSame( array(), $this->backup->lists() );
	}

	/**
	 * A second run finds nothing more to move.
	 */
	public function test_second_run_moves_nothing(): void {
		$this->post();
		$this->backup->move( 'group_t', $this->fields, array(), 1 );
		$again = $this->backup->move( 'group_t', $this->fields, array(), 1 );
		$this->assertSame( 0, $again['rows'] );
	}

	/**
	 * More objects than one batch are all moved.
	 */
	public function test_small_batches_move_everything(): void {
		$ids = array( $this->post(), $this->post(), $this->post() );
		$this->backup->move( 'group_t', $this->fields, array(), 1, false, 1 );
		foreach ( $ids as $id ) {
			$this->assertSame( array( '_edit_lock' => 'other' ), $this->rows( $id ) );
		}
		$this->assertSame( 30, $this->backup->lists()[0]['rows'] );
	}

	/**
	 * A restore puts the rows back with the ids they had.
	 */
	public function test_restore_is_exact(): void {
		global $wpdb;
		$id     = $this->post();
		$before = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $id ), ARRAY_A );
		$this->backup->move( 'group_t', $this->fields, array(), 1 );
		$report = $this->backup->restore( 'group_t', 3 );
		$this->assertSame( 10, $report['restored'] );
		$this->assertSame( array(), $report['skipped'] );
		$after = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $id ), ARRAY_A );
		$this->assertSame( $before, $after );
		$this->assertSame( array(), $this->backup->lists() );
	}

	/**
	 * A key that has a value again is skipped, reported, and stays in the backup.
	 */
	public function test_restore_skips_a_key_with_a_value(): void {
		$id = $this->post();
		$this->backup->move( 'group_t', $this->fields, array(), 1 );
		add_post_meta( $id, 'subtitle', 'new' );
		$report = $this->backup->restore( 'group_t' );
		$this->assertSame( 9, $report['restored'] );
		$this->assertSame(
			array(
				array(
					'object_type' => 1,
					'object_id'   => $id,
					'meta_key'    => 'subtitle',
					'reason'      => 'has_value',
				),
			),
			$report['skipped']
		);
		$this->assertSame( 'new', get_post_meta( $id, 'subtitle', true ) );
		$this->assertSame( 1, $this->backup->lists()[0]['rows'] );
	}

	/**
	 * Delete removes the backup for good.
	 */
	public function test_purge(): void {
		$this->post();
		$this->backup->move( 'group_t', $this->fields, array(), 1 );
		$this->assertSame( 10, $this->backup->purge( 'group_t' ) );
		$this->assertSame( array(), $this->backup->lists() );
	}

	/**
	 * While the schema is behind nothing is moved and a resync is flagged.
	 */
	public function test_schema_behind_skips(): void {
		$id = $this->post();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION - 1 );
		$this->assertNull( $this->backup->move( 'group_t', $this->fields, array(), 1 ) );
		$this->assertNull( $this->backup->restore( 'group_t' ) );
		$this->assertSame( 0, $this->backup->purge( 'group_t' ) );
		$this->assertSame( array(), $this->backup->lists() );
		$this->assertSame( 'Hello', get_post_meta( $id, 'subtitle', true ) );
	}

	/**
	 * Term and user rows are moved too.
	 */
	public function test_other_object_kinds(): void {
		$term = self::factory()->term->create();
		$user = self::factory()->user->create();
		foreach ( array(
			'term' => $term,
			'user' => $user,
		) as $type => $oid ) {
			add_metadata( $type, $oid, 'subtitle', 'v' );
			add_metadata( $type, $oid, '_subtitle', 'field_title' );
		}
		$report = $this->backup->move( 'group_t', array( $this->fields[0] ), array(), 1 );
		if ( is_multisite() ) {
			// The user meta table is shared by the whole network: the user's rows stay and are only counted.
			$this->assertSame( 2, $report['rows'] );
			$this->assertSame( 2, $report['shared'] );
			$this->assertSame( 'v', get_user_meta( $user, 'subtitle', true ) );
			$this->assertSame( 'field_title', get_user_meta( $user, '_subtitle', true ) );
		} else {
			$this->assertSame( 4, $report['rows'] );
			$this->assertSame( 0, $report['shared'] );
			$this->assertSame( '', get_user_meta( $user, 'subtitle', true ) );
		}
		$this->assertSame( '', get_term_meta( $term, 'subtitle', true ) );
		$this->backup->restore( 'group_t' );
		$this->assertSame( 'v', get_term_meta( $term, 'subtitle', true ) );
		$this->assertSame( 'v', get_user_meta( $user, 'subtitle', true ) );
	}

	/**
	 * `wp nfields stage` moves the rows before it stores the stage, and `--keep-meta` leaves them.
	 */
	public function test_stage_command(): void {
		update_option( Ownership::MODE_OPTION, 'bridge' );
		$owner  = new Ownership();
		$report = new SwitchReport(
			new class() extends \NFields\Migration\AcfSource {
				/**
				 * Available.
				 *
				 * @return bool
				 */
				public function available(): bool {
					return true;
				}

				/**
				 * Groups.
				 *
				 * @return array<int,array<string,mixed>>
				 */
				public function groups(): array {
					return array(
						array(
							'key'    => 'group_t',
							'title'  => 'T',
							'fields' => array(
								array(
									'key'   => 'field_title',
									'name'  => 'subtitle',
									'label' => 'S',
									'type'  => 'text',
								),
							),
						),
					);
				}
			}
		);
		$run    = fn( array $assoc ) => ( new StageCommand( $owner, null, null, null, $report, $this->backup, fn() => $this->fields, fn() => array() ) )( array( 'group_t', 'standalone' ), $assoc );
		$id     = $this->post();

		WP_CLI::$lines = array();
		$run( array( 'dry-run' => true ) );
		$this->assertSame( 'Hello', get_post_meta( $id, 'subtitle', true ) );
		$this->assertSame( Stage::Shadow, $owner->stage( 'group_t' ) );

		$run( array() );
		$this->assertSame( Stage::Standalone, $owner->stage( 'group_t' ) );
		$this->assertSame( array( '_edit_lock' => 'other' ), $this->rows( $id ) );
		$this->assertSame( 10, $this->backup->lists()[0]['rows'] );

		$owner->setStage( 'group_t', Stage::Shadow );
		$this->backup->restore( 'group_t' );
		$run( array( 'keep-meta' => true ) );
		$this->assertSame( Stage::Standalone, $owner->stage( 'group_t' ) );
		$this->assertSame( 'Hello', get_post_meta( $id, 'subtitle', true ) );
		$this->assertSame( array(), $this->backup->lists() );
	}
}

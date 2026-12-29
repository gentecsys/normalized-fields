<?php
/**
 * Bridge mode tests (WP 1.2): ACF update hooks land in NF tables.
 *
 * The hooks are driven directly with ACF-shaped arguments, so no ACF install is needed.
 *
 * @package NF
 */

use NFields\Acf\Bridge;
use NFields\Acf\TypeMap;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Bridge and type map.
 */
class BridgeTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Bridge under test.
	 *
	 * @var Bridge
	 */
	private Bridge $bridge;

	/**
	 * Create tables and a clean field map.
	 */
	public function set_up() {
		parent::set_up();
		// The WP test bootstrap runs as a logged-out GET, which the bridge never writes for (D-18).
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t12%' ) );
		$fields       = new FieldMap( $db );
		$this->store  = new Store( $db, $fields );
		$this->bridge = new Bridge( $this->store, $fields );
	}

	/**
	 * Clean up rows written by this test (tables are real, not temporary).
	 */
	public function tear_down() {
		foreach ( array( 3, 7, 8 ) as $id ) {
			$this->store->deleteObject( ObjectType::Post, $id );
		}
		parent::tear_down();
	}

	/**
	 * Decode covers every ACF $post_id convention.
	 */
	public function test_decode(): void {
		$this->assertSame( array( ObjectType::Post, 12 ), Bridge::decode( '12' ) );
		$this->assertSame( array( ObjectType::User, 3 ), Bridge::decode( 'user_3' ) );
		$this->assertSame( array( ObjectType::Term, 5 ), Bridge::decode( 'term_5' ) );
		$this->assertSame( array( ObjectType::Option, 0 ), Bridge::decode( 'option' ) );
		$this->assertNull( Bridge::decode( 'nonsense' ) );
	}

	/**
	 * Type map picks tables and normalises dates and empties.
	 */
	public function test_type_map(): void {
		$this->assertSame( array( DataTable::Int, true ), TypeMap::storage( array( 'type' => 'relationship' ) ) );
		$this->assertSame( array( DataTable::Str, false ), TypeMap::storage( array( 'type' => 'text' ) ) );
		$short = array(
			'type'      => 'text',
			'maxlength' => 100,
		);
		$this->assertSame( array( DataTable::Str, false ), TypeMap::storage( $short ) );
		$this->assertSame( '2026-03-04 00:00:00', TypeMap::normalize( '20260304', DataTable::Date, false ) );
		$this->assertNull( TypeMap::normalize( '', DataTable::Str, false ) );
	}

	/**
	 * A scalar and a relationship save land in NF; an empty value removes the row.
	 */
	public function test_scalar_and_relationship_update(): void {
		$title = array(
			'key'       => 'field_t12_title',
			'name'      => 'title',
			'type'      => 'text',
			'maxlength' => 80,
		);
		$rel   = array(
			'key'  => 'field_t12_rel',
			'name' => 'rel',
			'type' => 'relationship',
		);
		$this->assertSame( 'Hello', $this->bridge->onUpdate( 'Hello', 7, $title ) );
		$this->bridge->onUpdate( array( '9', '4' ), 7, $rel );
		$this->assertSame( 'Hello', $this->store->get( ObjectType::Post, 7, 'field_t12_title' ) );
		$this->assertSame( array( 9, 4 ), $this->store->get( ObjectType::Post, 7, 'field_t12_rel' ) );
		$this->bridge->onUpdate( '', 7, $title );
		$this->assertNull( $this->store->get( ObjectType::Post, 7, 'field_t12_title' ) );
	}

	/**
	 * A Series save writes rows in order, ignores the sub-field writes ACF makes next, and onDelete clears it.
	 */
	public function test_series_update_and_delete(): void {
		$series = array(
			'key'        => 'field_t12_sessions',
			'name'       => 'sessions',
			'type'       => 'repeater',
			'sub_fields' => array(
				array(
					'key'       => 'field_t12_s_name',
					'name'      => 'name',
					'type'      => 'text',
					'maxlength' => 50,
				),
				array(
					'key'  => 'field_t12_s_len',
					'name' => 'length',
					'type' => 'number',
				),
			),
		);
		$raw    = array(
			'row-0' => array(
				'field_t12_s_name' => 'Intro',
				'field_t12_s_len'  => '30',
			),
			'row-1' => array(
				'field_t12_s_name' => 'Talk',
				'field_t12_s_len'  => '45.5',
			),
		);
		$this->assertSame( $raw, $this->bridge->beforeSeries( $raw, 8, $series ) );
		// ACF now saves each sub-field through acf/update_value; the bridge must not store it as a top-level field.
		$sub = $series['sub_fields'][0];
		$this->bridge->onUpdate( 'Intro', 8, array_merge( $sub, array( 'name' => 'sessions_0_name' ) ) );
		$this->bridge->afterSeries( 2 );
		$rows = $this->store->getRows( ObjectType::Post, 8, 'field_t12_sessions' );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'Talk', $rows[1]['name'] );
		$this->assertEquals( 45.5, $rows[1]['length'] );
		$this->bridge->onDelete( 8, 'sessions', $series );
		$this->assertSame( array(), $this->store->getRows( ObjectType::Post, 8, 'field_t12_sessions' ) );
	}

	/**
	 * Through apply_filters, the Series rows land in NF even though ACF's handler swaps them for a count,
	 * and a nested Series save does not write a top-level field.
	 */
	public function test_series_through_filters_and_nested(): void {
		$this->bridge->mirror();
		$handler = static fn( $value ) => is_array( $value ) ? count( $value ) : $value;
		add_filter( 'acf/update_value/type=repeater', $handler, 10 );
		$series  = array(
			'key'        => 'field_t12_outer',
			'name'       => 'outer',
			'type'       => 'repeater',
			'sub_fields' => array(
				array(
					'key'  => 'field_t12_o_name',
					'name' => 'name',
					'type' => 'text',
				),
			),
		);
		$inner   = array(
			'key'  => 'field_t12_inner',
			'name' => 'outer_0_inner',
			'type' => 'repeater',
		);
		$rows    = array( 'row-0' => array( 'field_t12_o_name' => 'A' ) );
		$this->assertSame( 1, apply_filters( 'acf/update_value/type=repeater', $rows, 8, $series ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$this->assertCount( 1, $this->store->getRows( ObjectType::Post, 8, 'field_t12_outer' ) );
		// An inner Series while the outer one is open is ignored.
		$this->bridge->beforeSeries( $rows, 8, $series );
		$this->bridge->beforeSeries( $rows, 8, $inner );
		$this->bridge->afterSeries( 1 );
		$this->bridge->afterSeries( 1 );
		$this->assertNull( ( new FieldMap( nfields_db() ) )->byKey( 'field_t12_inner' ) );
		remove_filter( 'acf/update_value/type=repeater', $handler, 10 );
	}

	/**
	 * A sub-field saved outside a Series save (depth 0) writes nothing: no top-level value, no inner Series.
	 */
	public function test_sub_field_outside_series_writes_nothing(): void {
		$this->bridge->beforeSeries(
			array( 'row-0' => array( 'field_t12_o_name' => 'A' ) ),
			8,
			array(
				'key'        => 'field_t12_outer',
				'name'       => 'outer',
				'type'       => 'repeater',
				'sub_fields' => array(
					array(
						'key'  => 'field_t12_o_name',
						'name' => 'name',
						'type' => 'text',
					),
				),
			)
		);
		$this->bridge->afterSeries( 1 );
		$fields = new FieldMap( nfields_db() );

		// Known sub-field (registered with its Series), saved alone.
		$known = array(
			'key'  => 'field_t12_o_name',
			'name' => 'outer_0_name',
			'type' => 'text',
		);
		$this->bridge->onUpdate( 'B', 8, $known );
		$this->assertNull( $this->store->get( ObjectType::Post, 8, 'field_t12_o_name' ) );
		$this->assertSame( 'A', $this->store->getRows( ObjectType::Post, 8, 'field_t12_outer' )[0]['name'] );

		// Unregistered sub-field, recognised by its field_ parent.
		$loose = array(
			'key'    => 'field_t12_o_loose',
			'name'   => 'outer_0_loose',
			'type'   => 'text',
			'parent' => 'field_t12_outer',
		);
		$this->bridge->onUpdate( 'C', 8, $loose );
		$this->assertNull( $fields->byKey( 'field_t12_o_loose' ) );

		// Inner Series saved on its own is not registered at the top level.
		$inner = array(
			'key'    => 'field_t12_inner2',
			'name'   => 'outer_0_inner2',
			'type'   => 'repeater',
			'parent' => 'field_t12_outer',
		);
		$this->bridge->beforeSeries( array(), 8, $inner );
		$this->bridge->afterSeries( 0 );
		$this->assertNull( $fields->byKey( 'field_t12_inner2' ) );
	}

	/**
	 * A storage failure never breaks the ACF save.
	 */
	public function test_failure_is_reported_not_thrown(): void {
		$seen  = 0;
		$count = static function () use ( &$seen ): void {
			++$seen;
		};
		add_action( 'nfields/bridge/error', $count );
		$bad = array(
			'key'  => 'field_t12_bad',
			'name' => 'bad',
			'type' => 'number',
		);
		$this->assertSame( 'abc', $this->bridge->onUpdate( 'abc', 3, $bad ) );
		$this->assertSame( 1, $seen );
	}

	/**
	 * Build a bridge that reads ACF meta from an array, and a Series with one text sub-field.
	 *
	 * @param array<string,mixed> $meta Raw meta by name.
	 * @return array<string,mixed> Series field.
	 */
	private function resync_fixture( array &$meta ): array {
		$fields       = new FieldMap( nfields_db() );
		$this->bridge = new Bridge(
			$this->store,
			$fields,
			static function ( $id, string $name ) use ( &$meta ) {
				return $meta[ $name ] ?? null;
			}
		);
		$series       = array(
			'key'        => 'field_t12_rs',
			'name'       => 'rs',
			'type'       => 'repeater',
			'sub_fields' => array(
				array(
					'key'    => 'field_t12_rs_room',
					'name'   => 'room',
					'type'   => 'text',
					'parent' => 'field_t12_rs',
				),
			),
		);
		$this->bridge->beforeSeries( array( array( 'field_t12_rs_room' => 'Room A' ), array( 'field_t12_rs_room' => 'Room A' ) ), 7, $series );
		$this->bridge->afterSeries( 2 );
		return $series;
	}

	/**
	 * A lone sub-field save re-copies the whole Series from ACF, once, on flush.
	 */
	public function test_sub_field_save_resyncs_series_once(): void {
		$meta = array(
			'rs'        => 2,
			'rs_0_room' => 'Room A',
			'rs_1_room' => 'Room B',
		);
		$this->resync_fixture( $meta );
		$sub = array(
			'key'    => 'field_t12_rs_room',
			'name'   => 'rs_1_room',
			'type'   => 'text',
			'parent' => 'field_t12_rs',
		);
		$this->bridge->onUpdate( 'Room B', 7, $sub );
		$this->bridge->onUpdate( 'Room B', 7, array_merge( $sub, array( 'name' => 'rs_0_room' ) ) );
		$this->assertSame( 'Room A', $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' )[1]['room'] );
		$this->bridge->flush();
		$rows = $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' );
		$this->assertSame( array( 'Room A', 'Room B' ), array( $rows[0]['room'], $rows[1]['room'] ) );
		// Second flush has nothing queued: change meta and confirm no further write.
		$meta['rs_1_room'] = 'Room C';
		$this->bridge->flush();
		$this->assertSame( 'Room B', $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' )[1]['room'] );
	}

	/**
	 * A deleted row (count shrinks) and a delete_sub_field() both re-sync.
	 */
	public function test_row_delete_resyncs_series(): void {
		$meta = array(
			'rs'        => 1,
			'rs_0_room' => 'Room A',
		);
		$this->resync_fixture( $meta );
		$sub = array(
			'key'    => 'field_t12_rs_room',
			'name'   => 'rs_1_room',
			'type'   => 'text',
			'parent' => 'field_t12_rs',
		);
		$this->bridge->onDelete( 7, 'rs_1_room', $sub );
		$this->bridge->flush();
		$this->assertCount( 1, $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' ) );
	}

	/**
	 * A re-sync failure is reported, never thrown.
	 */
	public function test_resync_failure_is_reported(): void {
		$seen = 0;
		add_action(
			'nfields/bridge/error',
			static function () use ( &$seen ): void {
				++$seen;
			}
		);
		$meta = array();
		$this->resync_fixture( $meta );
		$bridge = new Bridge(
			$this->store,
			new FieldMap( nfields_db() ),
			static function (): never {
				throw new \RuntimeException( 'boom' );
			}
		);
		$sub    = array(
			'key'    => 'field_t12_rs_room',
			'name'   => 'rs_0_room',
			'type'   => 'text',
			'parent' => 'field_t12_rs',
		);
		$bridge->onUpdate( 'x', 7, $sub );
		$bridge->flush();
		$this->assertSame( 1, $seen );
	}

	/**
	 * A sub-field of a Group (not a Series) is never queued or written as rows.
	 */
	public function test_group_sub_field_is_not_resynced(): void {
		$meta = array( 'rs' => 2 );
		$this->resync_fixture( $meta );
		$this->store->setRows( ObjectType::Post, 7, 'field_t12_rs', array( array( 'room' => 'Keep' ) ) );
		$sub = array(
			'key'    => 'field_t12_g_sub',
			'name'   => 'grp_sub',
			'type'   => 'text',
			'parent' => 'field_t12_g',
		);
		$this->bridge->onUpdate( 'x', 7, $sub );
		$this->bridge->flush();
		$this->assertSame( 'Keep', $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' )[0]['room'] );
	}

	/**
	 * The add_row()/delete_row() count saves re-copy rows and never wipe them; a missing count leaves NF
	 * untouched and reports an error.
	 */
	public function test_row_count_save_resyncs_and_missing_count_is_safe(): void {
		$meta   = array(
			'rs'        => 2,
			'rs_0_room' => 'Room A',
			'rs_1_room' => 'Room Z',
		);
		$series = $this->resync_fixture( $meta );
		$this->bridge->beforeSeries( 2, 7, $series );
		$this->bridge->afterSeries( 2 );
		$this->assertCount( 2, $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' ) );
		$this->bridge->flush();
		$this->assertSame( 'Room Z', $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' )[1]['room'] );

		$seen = 0;
		add_action(
			'nfields/bridge/error',
			static function () use ( &$seen ): void {
				++$seen;
			}
		);
		unset( $meta['rs'] );
		$this->bridge->beforeSeries( 2, 7, $series );
		$this->bridge->afterSeries( 2 );
		$this->bridge->flush();
		$this->assertSame( 1, $seen );
		$this->assertCount( 2, $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' ) );
	}

	/**
	 * A logged-out GET never writes; a logged-out POST does.
	 */
	public function test_logged_out_get_does_not_write(): void {
		$meta = array(
			'rs'        => 1,
			'rs_0_room' => 'Room N',
		);
		$this->resync_fixture( $meta );
		$sub = array(
			'key'    => 'field_t12_rs_room',
			'name'   => 'rs_0_room',
			'type'   => 'text',
			'parent' => 'field_t12_rs',
		);
		wp_set_current_user( 0 );
		$old = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->bridge->onUpdate( 'x', 7, $sub );
		$this->bridge->flush();
		$this->assertCount( 2, $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' ) );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->bridge->onUpdate( 'x', 7, $sub );
		$this->bridge->flush();
		$this->assertCount( 1, $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' ) );

		if ( null === $old ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $old;
		}
	}

	/**
	 * On a logged-out GET a theme-style update and delete write nothing, queue nothing, and are counted.
	 */
	public function test_anonymous_get_update_and_delete_write_nothing(): void {
		$field = array(
			'key'  => 'field_t12_anon',
			'name' => 't12_anon',
			'type' => 'text',
		);
		$group = array(
			'key'  => 'field_t12_anongrp',
			'name' => 't12_anongrp',
			'type' => 'group',
		);
		wp_set_current_user( 0 );
		$old = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$seen                      = 0;
		add_action(
			'nfields/bridge/skipped_anonymous',
			static function () use ( &$seen ): void {
				++$seen;
			}
		);
		$options = md5( serialize( wp_load_alloptions( true ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$this->bridge->onUpdate( 'x', 7, $field );
		$this->bridge->onDelete( 7, 't12_anon', $field );
		$this->bridge->beforeGroup( array( 'a' => 1 ), 7, $group );
		$this->bridge->flush();
		$this->assertSame( 3, $seen );
		$this->assertSame( 3, $this->bridge->skippedAnonymousCount() );
		$rows = nfields_db()->select( 'SELECT COUNT(*) AS c FROM ' . nfields_db()->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t12_anon%' ) );
		$this->assertSame( 0, (int) $rows[0]['c'] );
		$this->assertSame( $options, md5( serialize( wp_load_alloptions( true ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->bridge->onUpdate( 'x', 7, $field );
		$this->assertSame( 'x', $this->store->get( ObjectType::Post, 7, 'field_t12_anon' ) );
		if ( null === $old ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $old;
		}
	}

	/**
	 * WP-Cron runs as a logged-out GET (system cron calling wp-cron.php) and still re-syncs.
	 * WP-CLI is the same case; it is checked against real ACF PRO on nf-dev, since WP_CLI is a constant.
	 */
	public function test_logged_out_get_in_cron_writes(): void {
		$meta = array(
			'rs'        => 2,
			'rs_0_room' => 'Room A',
			'rs_1_room' => 'Room B',
		);
		$this->resync_fixture( $meta );
		wp_set_current_user( 0 );
		$old = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		$_SERVER['REQUEST_METHOD'] = 'GET';
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->bridge->onUpdate(
			'Room B',
			7,
			array(
				'key'    => 'field_t12_rs_room',
				'name'   => 'rs_1_room',
				'type'   => 'text',
				'parent' => 'field_t12_rs',
			)
		);
		$this->bridge->flush();
		remove_filter( 'wp_doing_cron', '__return_true' );
		$this->assertSame( 'Room B', $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' )[1]['room'] );

		if ( null === $old ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $old;
		}
	}

	/**
	 * While the schema is behind, the bridge skips its writes instead of touching NF tables.
	 */
	public function test_schema_behind_skips_write(): void {
		$meta = array(
			'rs'        => 2,
			'rs_0_room' => 'Room A',
			'rs_1_room' => 'Room B',
		);
		$this->resync_fixture( $meta );
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION - 1 );
		$skipped = 0;
		$count   = static function () use ( &$skipped ): void {
			++$skipped;
		};
		add_action( 'nfields/bridge/schema_behind', $count ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$meta['rs_1_room'] = 'Room C';
		$this->bridge->onUpdate(
			'Room C',
			7,
			array(
				'key'    => 'field_t12_rs_room',
				'name'   => 'rs_1_room',
				'type'   => 'text',
				'parent' => 'field_t12_rs',
			)
		);
		$this->bridge->flush();
		remove_action( 'nfields/bridge/schema_behind', $count ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$this->assertSame( 1, $skipped );
		$this->assertSame( 'Room A', $this->store->getRows( ObjectType::Post, 7, 'field_t12_rs' )[1]['room'] );
		$this->assertNotFalse( get_option( NFields\Install\Upgrader::NEEDS_RESYNC ), 'A skipped write is recorded for a re-sync' );

		// A top-level value is not written either.
		$this->bridge->onUpdate(
			'new',
			7,
			array(
				'key'  => 'field_t12_behind',
				'name' => 'behind',
				'type' => 'text',
			)
		);
		$this->assertNull( NFields\Plugin::fields()->byKey( 'field_t12_behind' ), 'No field registered while behind' );
		$this->assertSame( array( '7' ), get_option( NFields\Install\Upgrader::NEEDS_RESYNC )['objects'], 'The object is listed for a re-sync' );

		// Without ACF (a site that moved to NF) there is nothing to copy from: the flag is dropped.
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		if ( ! function_exists( 'acf_get_field_groups' ) ) {
			$this->assertSame( 0, $this->bridge->resync( 0 ) );
			$this->assertFalse( get_option( NFields\Install\Upgrader::NEEDS_RESYNC ) );
		}
	}
}

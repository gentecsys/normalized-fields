<?php
/**
 * Default pivot sets and slot assignment (WP 3.0d).
 *
 * @package NF
 */

use NFields\Pivot\Pivot;
use NFields\Pivot\SlotAssigner;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Eligibility, slot order, idempotence, dry run and pivot set creation.
 */
class SlotAssignerTest extends WP_UnitTestCase {

	private const TYPE = 'nfields_slot_event';

	/**
	 * Pivot.
	 *
	 * @var Pivot
	 */
	private Pivot $pivot;

	/**
	 * Assigner.
	 *
	 * @var SlotAssigner
	 */
	private SlotAssigner $assigner;

	/**
	 * Clean state.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t30d%' ) );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot_sets' ) . ' WHERE subtype = ?', array( self::TYPE ) );
		$fields = new FieldMap( $db );
		$fields->flush();
		$this->pivot    = new Pivot( $db, $fields, new Store( $db, $fields ) );
		$this->assigner = new SlotAssigner( $this->pivot, $fields );
	}

	/**
	 * Remove the set.
	 */
	public function tear_down() {
		$this->clearSet( 'nfields_slot_other' );
		$this->clearSet( self::TYPE );
		parent::tear_down();
	}

	/**
	 * Remove a test set with its slots and rows.
	 *
	 * @param string $type Post type.
	 */
	private function clearSet( string $type ): void {
		$id = $this->pivot->findSetId( ObjectType::Post, $type );
		if ( null !== $id ) {
			$db = nfields_db();
			$db->execute( 'DELETE FROM ' . $db->table( 'nfields_row_pivot' ) . ' WHERE pivot_id = ?', array( $id ) );
			$this->pivot->clearPending( $id );
			$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot_slots' ) . ' WHERE pivot_id = ?', array( $id ) );
			$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot_sets' ) . ' WHERE pivot_id = ?', array( $id ) );
		}
	}

	/**
	 * Build an ACF field array.
	 *
	 * @param string              $n     Short name.
	 * @param string              $type  ACF type.
	 * @param array<string,mixed> $extra Extra settings.
	 * @return array<string,mixed>
	 */
	private function field( string $n, string $type, array $extra = array() ): array {
		return array_merge(
			array(
				'key'  => 'field_t30d_' . $n,
				'name' => $n,
				'type' => $type,
			),
			$extra
		);
	}

	/**
	 * Letters follow the data table; unsupported types are skipped.
	 */
	public function test_letters(): void {
		$this->assertSame( 'i', SlotAssigner::letter( $this->field( 'a', 'true_false' ) ) );
		$this->assertSame( 'i', SlotAssigner::letter( $this->field( 'a', 'post_object' ) ) );
		$this->assertSame( 'n', SlotAssigner::letter( $this->field( 'a', 'number' ) ) );
		$this->assertSame( 't', SlotAssigner::letter( $this->field( 'a', 'date_picker' ) ) );
		$this->assertSame( 's', SlotAssigner::letter( $this->field( 'a', 'select' ) ) );
		$this->assertSame( 'm', SlotAssigner::letter( $this->field( 'a', 'checkbox' ) ) );
		$this->assertSame( 'm', SlotAssigner::letter( $this->field( 'a', 'select', array( 'multiple' => 1 ) ) ) );
		$this->assertNull( SlotAssigner::letter( $this->field( 'a', 'post_object', array( 'multiple' => 1 ) ) ) );
		$this->assertNull( SlotAssigner::letter( $this->field( 'a', 'text' ) ) );
		$this->assertNull( SlotAssigner::letter( $this->field( 'a', 'repeater' ) ) );
	}

	/**
	 * Post types come from `post_type ==` rules only.
	 */
	public function test_post_types_from_location(): void {
		$rule  = static fn( string $param, string $op, string $value ): array => array(
			array(
				'param'    => $param,
				'operator' => $op,
				'value'    => $value,
			),
		);
		$group = array(
			'location' => array(
				$rule( 'post_type', '==', 'event' ),
				$rule( 'post_type', '!=', 'page' ),
				$rule( 'taxonomy', '==', 'genre' ),
			),
		);
		$this->assertSame( array( 'event' ), SlotAssigner::postTypes( $group ) );
	}

	/**
	 * Slots go out in field order; a second run changes nothing; later fields take later slots.
	 */
	public function test_assign_in_order_and_idempotent(): void {
		$fields = array(
			$this->field( 'price', 'number' ),
			$this->field( 'starts', 'date_picker' ),
			$this->field( 'title2', 'text' ),
			$this->field( 'level', 'select' ),
			$this->field( 'flag', 'true_false' ),
			$this->field( 'tags', 'checkbox' ),
		);
		$res    = $this->assigner->assign( self::TYPE, $fields );
		$this->assertTrue( $res['created'] );
		$this->assertSame(
			array(
				'field_t30d_price'  => 'n1',
				'field_t30d_starts' => 't1',
				'field_t30d_level'  => 's1',
				'field_t30d_flag'   => 'i1',
				'field_t30d_tags'   => 'm1',
			),
			$res['assigned']
		);
		$this->assertCount( 5, $this->pivot->slots( (int) $res['pivot_id'] ) );

		$again = $this->assigner->assign( self::TYPE, $fields );
		$this->assertSame( array(), $again['assigned'] );
		$this->assertFalse( $again['created'] );

		$more = $this->assigner->assign( self::TYPE, array_merge( $fields, array( $this->field( 'cost', 'number' ) ) ) );
		$this->assertSame( array( 'field_t30d_cost' => 'n2' ), $more['assigned'] );
		$slots = $this->pivot->slots( (int) $res['pivot_id'] );
		$this->assertSame( 'field_t30d_price', $slots['n1']['key'] );
	}

	/**
	 * New slots are pending (hidden from queries) until a rebuild finishes.
	 */
	public function test_new_slots_pending_until_rebuild(): void {
		$res = $this->assigner->assign( self::TYPE, array( $this->field( 'price', 'number' ) ) );
		$id  = (int) $res['pivot_id'];
		$this->assertSame( array( 'n1', SlotAssigner::FILLING ), $this->pivot->pendingSlots( $id ) );
		$this->assigner->assign( self::TYPE, array( $this->field( 'price', 'number' ), $this->field( 'cost', 'number' ) ) );
		$this->assertSame( array( 'n1', SlotAssigner::FILLING, 'n2' ), $this->pivot->pendingSlots( $id ) );
		$this->pivot->rebuildFromCore( $id );
		$this->assertSame( array(), $this->pivot->pendingSlots( $id ) );
		$this->pivot->markPending( $id, array( 'n1', 'n2' ) );
		$this->pivot->clearPending( $id, array( 'n1' ) );
		$this->assertSame( array( 'n2' ), $this->pivot->pendingSlots( $id ) );
		$this->pivot->clearPending( $id );
		$this->assertSame( array(), $this->pivot->pendingSlots( $id ) );
	}

	/**
	 * A dry run reports and writes nothing, not even the set.
	 */
	public function test_dry_run_writes_nothing(): void {
		$res = $this->assigner->assign( self::TYPE, array( $this->field( 'price', 'number' ) ), true );
		$this->assertSame( array( 'field_t30d_price' => 'n1' ), $res['assigned'] );
		$this->assertNull( $this->pivot->findSetId( ObjectType::Post, self::TYPE ) );
	}

	/**
	 * Fields past the letter's capacity are skipped, not overwritten.
	 */
	public function test_slots_run_out(): void {
		$fields = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$fields[] = $this->field( 'n' . $i, 'number' );
		}
		$res = $this->assigner->assign( self::TYPE, $fields );
		$this->assertCount( 4, $res['assigned'] );
		$this->assertSame( array( 'field_t30d_n5' ), $res['skipped'] );
	}

	/**
	 * While the schema is behind nothing is written and a resync is flagged.
	 */
	public function test_schema_behind_skips(): void {
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION - 1 );
		$res = $this->assigner->assign( self::TYPE, array( $this->field( 'price', 'number' ) ) );
		$this->assertSame( array(), $res['assigned'] );
		$this->assertNull( $this->pivot->findSetId( ObjectType::Post, self::TYPE ) );
	}

	/**
	 * A Series with a date, a choice, a text and five numbers.
	 *
	 * @param string $n Prefix of the names and keys.
	 * @return array<string,mixed>
	 */
	private function series( string $n = 'sessions' ): array {
		$subs = array(
			$this->field( $n . '_day', 'date_picker' ),
			$this->field( $n . '_room', 'select' ),
			$this->field( $n . '_note', 'text' ),
			$this->field( $n . '_tags', 'checkbox' ),
		);
		for ( $i = 1; $i <= 3; $i++ ) {
			$subs[] = $this->field( $n . '_num' . $i, 'number' );
		}
		return $this->field( $n, 'repeater', array( 'sub_fields' => $subs ) );
	}

	/**
	 * Eligible sub-fields get row slots until they run out; a dry run writes none, a second run finds none missing.
	 */
	public function test_series_sub_fields_get_row_slots(): void {
		$want = array(
			'field_t30d_sessions_day'  => 't1',
			'field_t30d_sessions_room' => 's1',
			'field_t30d_sessions_num1' => 'n1',
			'field_t30d_sessions_num2' => 'n2',
		);
		$dry  = $this->assigner->assign( self::TYPE, array( $this->series() ), true );
		$this->assertSame( $want, $dry['rows'] );
		$this->assertNull( $this->pivot->findSetId( ObjectType::Post, self::TYPE ) );

		$res = $this->assigner->assign( self::TYPE, array( $this->series() ) );
		$this->assertSame( array(), $res['assigned'] );
		$this->assertSame( $want, $res['rows'] );
		$this->assertSame( array( 'field_t30d_sessions_num3' ), $res['rows_skipped'] );
		$this->assertCount( 4, $this->pivot->rows()->rowSlots( $res['pivot_id'] ) );
		$this->assertCount( 5, $this->pivot->pendingSlots( $res['pivot_id'] ) );
		$this->assertSame( array(), $this->assigner->assign( self::TYPE, array( $this->series() ) )['rows'] );

		// The Series stays with the first post type; the second still gets its own fields' slots.
		$other = $this->assigner->assign( 'nfields_slot_other', array( $this->series(), $this->field( 'price', 'number' ) ) );
		$this->assertSame( array( 'field_t30d_price' => 'n1' ), $other['assigned'] );
		$this->assertSame( array(), $other['rows'] );
	}

	/**
	 * Conditions on one row work once the rebuild has filled the new slots, and after a later save.
	 */
	public function test_where_row_after_assignment(): void {
		register_post_type( self::TYPE );
		$res    = $this->assigner->assign( self::TYPE, array( $this->series() ) );
		$store  = $this->pivot->store();
		$rows   = static fn( array $items ): array => array_map(
			static fn( array $r ): array => array(
				'sessions_day'  => $r[0] . ' 00:00:00',
				'sessions_room' => $r[1],
			),
			$items
		);
		$both   = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$across = self::factory()->post->create( array( 'post_type' => self::TYPE ) );
		$store->setRows( ObjectType::Post, $both, 'field_t30d_sessions', $rows( array( array( '2027-01-15', 'main' ), array( '2027-01-16', 'cellar' ) ) ) );
		$store->setRows( ObjectType::Post, $across, 'field_t30d_sessions', $rows( array( array( '2027-01-15', 'cellar' ), array( '2027-01-16', 'main' ) ) ) );
		$find = static fn(): array => nfields_query( self::TYPE )->whereRow(
			'sessions',
			static fn( $row ) => $row->where( 'sessions_day', '2027-01-15' )->where( 'sessions_room', 'main' )
		)->ids();

		try {
			$find();
			$this->fail( 'Slots that are not filled yet must not answer.' );
		} catch ( NFields\Query\UnsupportedQueryException $e ) {
			$this->assertStringContainsString( 'sessions', $e->getMessage() );
		}
		$this->pivot->rebuildFromCore( $res['pivot_id'] );
		$this->pivot->clearPending( $res['pivot_id'] );
		$this->assertSame( array( $both ), $find() );

		// More rows than one INSERT holds, the match in the last one.
		$many   = array_fill( 0, 230, array( '2027-02-01', 'cellar' ) );
		$many[] = array( '2027-01-15', 'main' );
		$store->setRows( ObjectType::Post, $across, 'field_t30d_sessions', $rows( $many ) );
		$this->pivot->syncObject( $res['pivot_id'], $across );
		$this->assertEqualsCanonicalizing( array( $both, $across ), $find() );
		$db = nfields_db();
		$n  = $db->select( 'SELECT COUNT(*) AS n FROM ' . $db->table( 'nfields_row_pivot' ) . ' WHERE pivot_id = ? AND object_id = ?', array( $res['pivot_id'], $across ) );
		$this->assertSame( 231, (int) $n[0]['n'] );
		foreach ( array( $both, $across ) as $id ) {
			$store->deleteObject( ObjectType::Post, $id );
		}
	}
}

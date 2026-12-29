<?php
/**
 * Field type changes (WP 4.2f6).
 *
 * @package NF
 */

use NFields\Acf\FieldRegistrar;
use NFields\Plugin;
use NFields\Storage\DataTable;
use NFields\Storage\FieldRetype;
use NFields\Storage\ObjectType;

/**
 * A field moved to other storage loses what it held in the old one: values, Series rows, sub-field values,
 * dictionary and slots; the field keeps its id.
 */
class FieldRetypeTest extends WP_UnitTestCase {

	/**
	 * Tables.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		$this->clear();
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->clear();
		parent::tear_down();
	}

	/**
	 * Delete this test's fields and values behind the field map's back.
	 *
	 * @return void
	 */
	private function clear(): void {
		$db  = nfields_db();
		$ids = array_map( 'intval', array_column( $db->select( 'SELECT field_id FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t42f6%' ) ), 'field_id' ) );
		if ( array() !== $ids ) {
			( new FieldRetype( $db, Plugin::fields() ) )->purgeChunk( $ids );
			$in = implode( ',', $ids );
			$db->execute( 'DELETE FROM ' . $db->table( 'nfields_pivot_slots' ) . ' WHERE field_id IN (' . $in . ')' );
			$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_id IN (' . $in . ')' );
		}
		Plugin::fields()->flush();
	}

	/**
	 * Count rows of a table for field ids.
	 *
	 * @param string $table Logical table.
	 * @param int[]  $ids   Field ids.
	 * @return int
	 */
	private function rowsOf( string $table, array $ids ): int {
		$db = nfields_db();
		return (int) $db->select( 'SELECT COUNT(*) AS n FROM ' . $db->table( $table ) . ' WHERE field_id IN (' . implode( ',', $ids ) . ')' )[0]['n'];
	}

	/**
	 * A Series that becomes a text field: its rows and sub-field values go, the field keeps its id.
	 */
	public function test_series_to_text_clears_rows_and_sub_values(): void {
		$series    = array(
			'key'        => 'field_t42f6_sessions',
			'name'       => 't42f6_sessions',
			'type'       => 'repeater',
			'sub_fields' => array(
				array(
					'key'  => 'field_t42f6_title',
					'name' => 'title',
					'type' => 'text',
				),
			),
		);
		$registrar = new FieldRegistrar( Plugin::fields() );
		$def       = $registrar->ensure( $series );
		$post      = self::factory()->post->create();
		Plugin::store()->setRows( ObjectType::Post, $post, $series['key'], array( array( 'title' => 'A' ), array( 'title' => 'B' ) ) );
		$retype = Plugin::retype();
		$family = $retype->family( $def );
		$this->assertCount( 2, $family );
		$this->assertSame( 2, $retype->valueCount( $def ) );
		$this->assertSame( 2, $this->rowsOf( 'nfields_rows', array( $def->id ) ) );

		$after = $registrar->ensure(
			array(
				'key'  => $series['key'],
				'name' => $series['name'],
				'type' => 'text',
			)
		);
		$this->assertNotSame( $def->id, $after->id, 'A retyped field gets a new id; the old one is only purged.' );
		$this->assertSame( 0, $this->rowsOf( 'nfields_fields', array( $def->id ) ), 'The old row is gone once its values are.' );
		$this->assertSame( DataTable::Str, $after->table );
		$this->assertSame( 0, $this->rowsOf( 'nfields_rows', array( $def->id ) ) );
		$this->assertSame( 0, $this->rowsOf( 'nfields_str', $family ) );
		$this->assertSame( 0, $retype->valueCount( $after ) );

		Plugin::store()->set( ObjectType::Post, $post, $series['key'], 'now text' );
		Plugin::store()->refresh( ObjectType::Post, $post );
		$this->assertSame( 'now text', Plugin::store()->get( ObjectType::Post, $post, $series['key'] ) );
	}

	/**
	 * A field in a query slot leaves it when its storage changes (the slot letter fits one table only).
	 */
	public function test_slot_is_released(): void {
		$def   = Plugin::fields()->register( 'field_t42f6_price', 't42f6_price', DataTable::Int );
		$pivot = new NFields\Pivot\Pivot( nfields_db(), Plugin::fields(), Plugin::store() );
		$pid   = $pivot->setId( ObjectType::Post, 'post' );
		$taken = array_column( nfields_db()->select( 'SELECT slot FROM ' . nfields_db()->table( 'nfields_pivot_slots' ) . ' WHERE pivot_id = ?', array( $pid ) ), 'slot' );
		$slot  = current( array_diff( array( 'i1', 'i2', 'i3', 'i4', 'i5', 'i6', 'i7', 'i8' ), $taken ) );
		$pivot->assignSlot( $pid, $def->key, $slot );
		$this->assertSame( 1, $this->rowsOf( 'nfields_pivot_slots', array( $def->id ) ) );

		Plugin::retype()->retype( $def, DataTable::Str, false );
		$this->assertSame( 0, $this->rowsOf( 'nfields_pivot_slots', array( $def->id ) ) );
		$this->assertSame( DataTable::Str, Plugin::fields()->byKey( $def->key )->table );
	}

	/**
	 * Turning Select multiple on keeps the value as a one-item list; turning it off keeps the first value.
	 */
	public function test_multi_flag_change_keeps_values(): void {
		$select = array(
			'key'      => 'field_t42f6_multi',
			'name'     => 't42f6_multi',
			'type'     => 'select',
			'multiple' => 0,
			'choices'  => array(
				'a' => 'A',
				'b' => 'B',
			),
		);
		$reg    = new FieldRegistrar( Plugin::fields() );
		$def    = $reg->ensure( $select );
		$post   = self::factory()->post->create();
		Plugin::store()->set( ObjectType::Post, $post, $select['key'], 'a' );

		$stored = array(
			'key'    => 'group_t42f6',
			'fields' => array( $select ),
		);
		$edited = array(
			'key'    => 'group_t42f6',
			'fields' => array( array( 'multiple' => 1 ) + $select ),
		);
		$this->assertSame( array(), ( new NFields\Collections\ChangeCheck( new NFields\Collections\CollectionRepository() ) )->lossy( $edited, $stored ) );
		$multi = $reg->ensure( array( 'multiple' => 1 ) + $select );
		$this->assertSame( $def->id, $multi->id, 'The field keeps its id.' );
		$this->assertTrue( $multi->multi );
		Plugin::store()->refresh( ObjectType::Post, $post );
		$this->assertSame( array( 'a' ), Plugin::store()->get( ObjectType::Post, $post, $select['key'] ) );

		Plugin::store()->set( ObjectType::Post, $post, $select['key'], array( 'b', 'a' ) );
		$this->assertSame( 1, Plugin::retype()->extraValues( Plugin::fields()->byKey( $select['key'] ) ) );
		$single = $reg->ensure( $select );
		$this->assertSame( $def->id, $single->id );
		$this->assertFalse( $single->multi );
		Plugin::store()->refresh( ObjectType::Post, $post );
		$this->assertSame( 'b', Plugin::store()->get( ObjectType::Post, $post, $select['key'] ) );
		$this->assertSame( 0, Plugin::retype()->extraValues( $single ) );
	}

	/**
	 * A list turned single drops the later items' long texts too, so turning it on again does not bring them back.
	 */
	public function test_multi_off_drops_long_texts(): void {
		$def  = Plugin::fields()->register( 'field_t42f6_long', 't42f6_long', DataTable::Str, true );
		$post = self::factory()->post->create();
		Plugin::store()->set( ObjectType::Post, $post, $def->key, array( str_repeat( 'a', 300 ), str_repeat( 'b', 300 ) ) );
		$this->assertSame( 2, $this->rowsOf( 'nfields_text', array( $def->id ) ) );
		Plugin::retype()->retype( $def, DataTable::Str, false );
		$this->assertSame( 1, $this->rowsOf( 'nfields_str', array( $def->id ) ) );
		$this->assertSame( 1, $this->rowsOf( 'nfields_text', array( $def->id ) ) );
		Plugin::store()->refresh( ObjectType::Post, $post );
		$this->assertSame( str_repeat( 'a', 300 ), Plugin::store()->get( ObjectType::Post, $post, $def->key ) );
	}

	/**
	 * A Select inside a Series: every row keeps its own first value.
	 */
	public function test_multi_off_in_a_series_keeps_each_row(): void {
		$sub    = array(
			'key'      => 'field_t42f6_tag',
			'name'     => 'tag',
			'type'     => 'select',
			'multiple' => 1,
			'choices'  => array(
				'a' => 'A',
				'b' => 'B',
			),
		);
		$series = array(
			'key'        => 'field_t42f6_rows',
			'name'       => 't42f6_rows',
			'type'       => 'repeater',
			'sub_fields' => array( $sub ),
		);
		$reg    = new FieldRegistrar( Plugin::fields() );
		$reg->ensure( $series );
		$post = self::factory()->post->create();
		Plugin::store()->setRows( ObjectType::Post, $post, $series['key'], array( array( 'tag' => array( 'a', 'b' ) ), array( 'tag' => array( 'b', 'a' ) ) ) );
		$series['sub_fields'][0]['multiple'] = 0;
		$reg->ensure( $series );
		$def = Plugin::fields()->byKey( $sub['key'] );
		$this->assertFalse( $def->multi );
		$left = nfields_db()->select( 'SELECT value FROM ' . nfields_db()->table( 'nfields_str' ) . ' WHERE field_id = ? ORDER BY row_id', array( $def->id ) );
		$this->assertSame( array( 'a', 'b' ), array_column( $left, 'value' ) );
	}

	/**
	 * After the change a query on the field finds the kept values, with the old slot gone.
	 */
	public function test_query_finds_values_after_multi_change(): void {
		$def   = Plugin::fields()->register( 'field_t42f6_find', 't42f6_find', DataTable::Str );
		$pivot = new NFields\Pivot\Pivot( nfields_db(), Plugin::fields(), Plugin::store() );
		$pid   = $pivot->setId( ObjectType::Post, 'post' );
		$taken = array_column( nfields_db()->select( 'SELECT slot FROM ' . nfields_db()->table( 'nfields_pivot_slots' ) . ' WHERE pivot_id = ?', array( $pid ) ), 'slot' );
		$pivot->assignSlot( $pid, $def->key, current( array_diff( array( 's1', 's2', 's3', 's4' ), $taken ) ) );
		$post = self::factory()->post->create();
		Plugin::store()->set( ObjectType::Post, $post, $def->key, 'a' );
		$pivot->syncObject( $pid, $post );
		foreach ( array( true, false ) as $multi ) {
			$def = Plugin::retype()->retype( $def, DataTable::Str, $multi );
			$this->assertSame( 0, $this->rowsOf( 'nfields_pivot_slots', array( $def->id ) ) );
			$this->assertSame( array( $post ), array_map( 'intval', nfields_query( 'post' )->where( 't42f6_find', 'in', array( 'a' ) )->ids() ), $multi ? 'list' : 'single' );
		}
	}

	/**
	 * The same storage changes nothing.
	 */
	public function test_same_storage_is_a_no_op(): void {
		$def  = Plugin::fields()->register( 'field_t42f6_same', 't42f6_same', DataTable::Str );
		$post = self::factory()->post->create();
		Plugin::store()->set( ObjectType::Post, $post, $def->key, 'kept' );
		Plugin::retype()->retype( $def, DataTable::Str, false );
		$this->assertSame( 1, $this->rowsOf( 'nfields_str', array( $def->id ) ) );
	}

	/**
	 * Values saved while the purge is still running survive it: the purge reaches the old ids only.
	 */
	public function test_values_saved_during_the_purge_survive(): void {
		$def  = Plugin::fields()->register( 'field_t42f6_during', 't42f6_during', DataTable::Str );
		$post = self::factory()->post->create();
		Plugin::store()->set( ObjectType::Post, $post, $def->key, 'old' );
		$retype = Plugin::retype();
		$ids    = $retype->family( $def );
		$retype->clear( $def );

		$new = Plugin::fields()->byKey( $def->key );
		$this->assertNotSame( $def->id, $new->id );
		Plugin::store()->set( ObjectType::Post, $post, $new->key, 'saved after the change' );
		$retype->purgeChunk( $ids ); // What the queued job does after the change.
		Plugin::store()->refresh( ObjectType::Post, $post );
		$this->assertSame( 'saved after the change', Plugin::store()->get( ObjectType::Post, $post, $new->key ) );
		$this->assertSame( 1, $this->rowsOf( 'nfields_str', array( $new->id ) ) );
	}

	/**
	 * A Series column changed on its own stays in its Series and keeps values saved during the purge.
	 */
	public function test_sub_field_keeps_its_parent(): void {
		$series    = array(
			'key'        => 'field_t42f6_sub',
			'name'       => 't42f6_sub',
			'type'       => 'repeater',
			'sub_fields' => array(
				array(
					'key'  => 'field_t42f6_sub_c',
					'name' => 'col',
					'type' => 'number',
				),
			),
		);
		$registrar = new FieldRegistrar( Plugin::fields() );
		$parent    = $registrar->ensure( $series );
		$col       = Plugin::fields()->byKey( 'field_t42f6_sub_c' );
		$retype    = Plugin::retype();
		$old       = $retype->family( $col );
		$retype->clear( $col );

		$new = Plugin::fields()->byKey( 'field_t42f6_sub_c' );
		$this->assertNotSame( $col->id, $new->id );
		$this->assertSame( $parent->id, $new->parentId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertContains( $new->id, array_map( static fn( $d ) => $d->id, Plugin::fields()->children( $parent->id ) ) );
		$this->assertSame( 0, $this->rowsOf( 'nfields_fields', $old ) );
	}
}

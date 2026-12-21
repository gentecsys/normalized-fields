<?php
/**
 * Schema diff (WP 4.5b).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, NormalizedArrays, Universal.WhiteSpace.PrecisionAlignment, PEAR.Functions.FunctionCallSignature, Generic.Formatting.MultipleStatementAlignment

use NF\SchemaIO\SchemaDiff;

/**
 * Added, removed, renamed and retyped fields, settings, collisions.
 */
class SchemaDiffTest extends WP_UnitTestCase {

	/**
	 * A collection.
	 *
	 * @param string                         $key    Key.
	 * @param array<int,array<string,mixed>> $fields Fields.
	 * @param array<string,mixed>            $over   Overrides.
	 * @return array<string,mixed>
	 */
	private function group( string $key, array $fields, array $over = array() ): array {
		return array_merge( array( 'key' => $key, 'title' => 'Events', 'fields' => $fields ), $over );
	}

	/**
	 * A collection missing on the site is new.
	 */
	public function test_new_collection(): void {
		$diff = SchemaDiff::compare( array( $this->group( 'group_a', array( array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text' ) ) ) ), array() );
		$this->assertSame( 'new', $diff['collections'][0]['status'] );
		$this->assertSame( array( 'field_a' ), $diff['collections'][0]['added'] );
		$this->assertSame( 1, $diff['totals']['new'] );
	}

	/**
	 * Same collection on both sides is unchanged, even when numbers differ in type.
	 */
	public function test_unchanged(): void {
		$old  = $this->group( 'group_a', array( array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text', 'maxlength' => 10 ) ) );
		$new  = $this->group( 'group_a', array( array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text', 'maxlength' => '10' ) ) );
		$diff = SchemaDiff::compare( array( $new ), array( 'group_a' => $old ) );
		$this->assertSame( 'unchanged', $diff['collections'][0]['status'] );
	}

	/**
	 * Added, removed, renamed fields and changed settings, sub fields included.
	 */
	public function test_field_changes(): void {
		$old = $this->group( 'group_a', array(
			array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text', 'required' => 0 ),
			array( 'key' => 'field_gone', 'name' => 'gone', 'type' => 'text' ),
			array( 'key' => 'field_r', 'name' => 'rows', 'type' => 'repeater', 'sub_fields' => array( array( 'key' => 'field_s', 'name' => 's', 'type' => 'text' ) ) ),
		) );
		$new = $this->group( 'group_a', array(
			array( 'key' => 'field_a', 'name' => 'alpha', 'type' => 'text', 'required' => 1 ),
			array( 'key' => 'field_new', 'name' => 'n', 'type' => 'text' ),
			array( 'key' => 'field_r', 'name' => 'rows', 'type' => 'repeater', 'sub_fields' => array( array( 'key' => 'field_s', 'name' => 's', 'type' => 'text', 'default_value' => 'x' ), array( 'key' => 'field_t', 'name' => 't', 'type' => 'text' ) ) ),
		), array( 'title' => 'Renamed' ) );

		$c = SchemaDiff::compare( array( $new ), array( 'group_a' => $old ) )['collections'][0];
		$this->assertSame( 'changed', $c['status'] );
		$this->assertSame( array( 'field_new', 'field_t' ), $c['added'] );
		$this->assertSame( array( 'field_gone' ), $c['removed'] );
		$this->assertSame( array( array( 'key' => 'field_a', 'from' => 'a', 'to' => 'alpha' ) ), $c['renamed'] );
		$this->assertSame( array( 'required' ), $c['changed'][0]['settings'] );
		$this->assertSame( 'field_s', $c['changed'][1]['key'] );
		$this->assertSame( array( 'title' ), $c['group'] );
	}

	/**
	 * A type change that moves values reports the count; one in the same table does not.
	 */
	public function test_type_changes(): void {
		$old = $this->group( 'group_a', array(
			array( 'key' => 'field_n', 'name' => 'n', 'type' => 'number' ),
			array( 'key' => 'field_t', 'name' => 't', 'type' => 'text' ),
			array( 'key' => 'field_p', 'name' => 'p', 'type' => 'post_object' ),
		) );
		$new = $this->group( 'group_a', array(
			array( 'key' => 'field_n', 'name' => 'n', 'type' => 'text' ),
			array( 'key' => 'field_t', 'name' => 't', 'type' => 'select' ),
			array( 'key' => 'field_p', 'name' => 'p', 'type' => 'post_object', 'multiple' => 1 ),
		) );
		$asked = array();
		$diff  = SchemaDiff::compare( array( $new ), array( 'group_a' => $old ), function ( string $key ) use ( &$asked ): int {
			$asked[] = $key;
			return 42;
		} );
		$by = array_column( $diff['collections'][0]['type_changes'], null, 'key' );
		$this->assertTrue( $by['field_n']['moves_data'] );
		$this->assertSame( 42, $by['field_n']['value_count'] );
		$this->assertFalse( $by['field_t']['moves_data'] );
		$this->assertNull( $by['field_t']['value_count'] );
		$this->assertTrue( $by['field_p']['moves_data'], 'single to multiple changes the storage' );
		$this->assertSame( array( 'field_n', 'field_p' ), $asked );
		$this->assertSame( 2, $diff['totals']['moves'] );
	}

	/**
	 * A field key owned by another collection on the site is a collision.
	 */
	public function test_collision(): void {
		$site = array( 'group_b' => $this->group( 'group_b', array( array( 'key' => 'field_x', 'name' => 'x', 'type' => 'text' ) ) ) );
		$new  = $this->group( 'group_a', array( array( 'key' => 'field_x', 'name' => 'x', 'type' => 'text' ) ) );
		$diff = SchemaDiff::compare( array( $new ), $site );
		$this->assertSame( array( array( 'field' => 'field_x', 'file' => 'group_a', 'site' => 'group_b' ) ), $diff['collisions'] );
	}
}

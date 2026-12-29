<?php
/**
 * Schema diff (WP 4.5b).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, NormalizedArrays, Universal.WhiteSpace.PrecisionAlignment, PEAR.Functions.FunctionCallSignature, Generic.Formatting.MultipleStatementAlignment

use NFields\SchemaIO\SchemaDiff;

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

	/**
	 * A file without the defaults ACF fills in on load is unchanged against the site's copy. Key order does not count,
	 * except for choices.
	 */
	public function test_site_defaults_and_order(): void {
		$site = $this->group(
			'group_a',
			array(
				array( 'ID' => 0, 'key' => 'field_a', 'label' => 'A', 'name' => 'a', 'type' => 'select', 'instructions' => '', 'required' => 0, 'conditional_logic' => 0, 'wrapper' => array( 'width' => '', 'class' => '', 'id' => '' ), 'menu_order' => 0, 'parent' => 'group_a', 'aria-label' => '', 'allow_in_bindings' => 0, 'choices' => array( 'b' => 'B', 'a' => 'A' ), 'nfields' => array( 'rest_filterable' => 1, 'slot' => 's1' ), '_name' => 'a', 'local' => 'php', '_valid' => 1 ),
			),
			array( 'ID' => 0, 'menu_order' => 0, 'position' => 'normal', 'hide_on_screen' => '', 'active' => true, 'enable_acf_abilities' => 1, 'local' => 'php', '_valid' => true )
		);
		$file = $this->group( 'group_a', array( array( 'key' => 'field_a', 'label' => 'A', 'name' => 'a', 'type' => 'select', 'wrapper' => array( 'id' => '', 'width' => '' ), 'choices' => array( 'b' => 'B', 'a' => 'A' ), 'nfields' => array( 'slot' => 's1', 'rest_filterable' => true ) ) ), array( 'hide_on_screen' => array() ) );
		$this->assertSame( 'unchanged', SchemaDiff::compare( array( $file ), array( 'group_a' => $site ) )['collections'][0]['status'] );

		$file['fields'][0]['choices'] = array( 'a' => 'A', 'b' => 'B' );
		$file['label_placement']      = 'left';
		$c                            = SchemaDiff::compare( array( $file ), array( 'group_a' => $site ) )['collections'][0];
		$this->assertSame( array( 'choices' ), $c['changed'][0]['settings'] );
		$this->assertSame( array( 'label_placement' ), $c['group'] );
	}

	/**
	 * A stored field without `required` or `conditional_logic` matches a file that gives their defaults.
	 */
	public function test_absent_settings_read_as_defaults(): void {
		$site = $this->group( 'group_a', array( array( 'key' => 'field_a', 'label' => 'A', 'name' => 'a', 'type' => 'text' ) ) );
		$file = $this->group( 'group_a', array( array( 'key' => 'field_a', 'label' => 'A', 'name' => 'a', 'type' => 'text', 'required' => 0, 'conditional_logic' => 0 ) ) );
		$this->assertSame( 'unchanged', SchemaDiff::compare( array( $file ), array( 'group_a' => $site ) )['collections'][0]['status'] );

		$file['fields'][0]['conditional_logic'] = array();
		$this->assertSame( 'unchanged', SchemaDiff::compare( array( $file ), array( 'group_a' => $site ) )['collections'][0]['status'] );

		$file['fields'][0]['required'] = 1;
		$this->assertSame( array( 'required' ), SchemaDiff::compare( array( $file ), array( 'group_a' => $site ) )['collections'][0]['changed'][0]['settings'] );
	}

	/**
	 * A field that goes into a Series, and fields in another order.
	 */
	public function test_moved_and_reordered(): void {
		$a    = array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text' );
		$b    = array( 'key' => 'field_b', 'name' => 'b', 'type' => 'text' );
		$rows = array( 'key' => 'field_r', 'name' => 'r', 'type' => 'repeater', 'sub_fields' => array() );
		$site = array( 'group_a' => $this->group( 'group_a', array( $a, $b, $rows ) ) );

		$c = SchemaDiff::compare( array( $this->group( 'group_a', array( $b, $a, $rows ) ) ), $site )['collections'][0];
		$this->assertSame( array( 'field_order' ), $c['group'] );
		$this->assertSame( array(), $c['moved'] );

		$rows['sub_fields'] = array( $a );
		$diff               = SchemaDiff::compare( array( $this->group( 'group_a', array( $b, $rows ) ) ), $site, static fn(): int => 7 );
		$c                  = $diff['collections'][0];
		$this->assertSame( array( array( 'key' => 'field_a', 'from' => '', 'to' => 'field_r', 'value_count' => 7 ) ), $c['moved'] );
		$this->assertSame( array(), $c['group'], 'b and r keep their order.' );
		$this->assertSame( 1, $diff['totals']['moves'] );
	}

	/**
	 * A field moved to another collection in the same file is no collision; one left with a collection the file does not
	 * hold is.
	 */
	public function test_move_between_collections_in_the_file(): void {
		$x    = array( 'key' => 'field_x', 'name' => 'x', 'type' => 'text' );
		$site = array( 'group_b' => $this->group( 'group_b', array( $x ) ) );
		$file = array( $this->group( 'group_a', array( $x ) ), $this->group( 'group_b', array() ) );
		$this->assertSame( array(), SchemaDiff::compare( $file, $site )['collisions'] );
		$this->assertCount( 1, SchemaDiff::compare( array( $file[0] ), $site )['collisions'] );
		$this->assertSame( array(), SchemaDiff::compare( array( $site['group_b'] ), $site )['collisions'], 'A collection does not collide with itself.' );
	}
}

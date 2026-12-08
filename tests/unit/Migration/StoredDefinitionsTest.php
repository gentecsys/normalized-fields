<?php
/**
 * Stored field group definition reader tests.
 *
 * @package NF
 */

use NF\Migration\StoredDefinitions;

/**
 * Builds nested groups from ACF posts and JSON files.
 */
class StoredDefinitionsTest extends WP_UnitTestCase {

	/**
	 * Build a post row.
	 *
	 * @param int                 $id     Post id.
	 * @param string              $key    Key.
	 * @param array<string,mixed> $data   Settings.
	 * @param int                 $parent Parent id.
	 * @param int                 $order  Menu order.
	 * @param string              $status Status.
	 * @return array<string,mixed>
	 */
	private function row( int $id, string $key, array $data, int $parent = 0, int $order = 0, string $status = 'publish' ): array {
		return array(
			'ID'           => $id,
			'post_name'    => $key,
			'post_title'   => 'T ' . $key,
			'post_content' => serialize( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			'post_status'  => $status,
			'post_parent'  => $parent,
			'menu_order'   => $order,
		);
	}

	/**
	 * Fields nest under their parents and sort by menu order.
	 */
	public function test_assemble_nests_and_orders(): void {
		$groups = array( $this->row( 1, 'group_a', array( 'location' => array() ) ) );
		$fields = array(
			$this->row( 3, 'field_b', array( 'name' => 'b', 'type' => 'text' ), 1, 2 ),
			$this->row( 2, 'field_rep', array( 'name' => 'rep', 'type' => 'repeater' ), 1, 1 ),
			$this->row( 4, 'field_sub', array( 'name' => 'sub', 'type' => 'text' ), 2, 0 ),
		);
		$out    = StoredDefinitions::assemble( $groups, $fields );
		$this->assertCount( 1, $out );
		$this->assertSame( 'group_a', $out[0]['key'] );
		$this->assertTrue( $out[0]['active'] );
		$this->assertSame( array( 'field_rep', 'field_b' ), array_column( $out[0]['fields'], 'key' ) );
		$this->assertSame( 'field_sub', $out[0]['fields'][0]['sub_fields'][0]['key'] );
		$this->assertArrayNotHasKey( '_id', $out[0]['fields'][0] );
	}

	/**
	 * Disabled groups stay but are inactive; non-serialized content is skipped.
	 */
	public function test_disabled_and_invalid_rows(): void {
		$bad                 = $this->row( 9, 'group_bad', array() );
		$bad['post_content'] = 'nope';
		$out                 = StoredDefinitions::assemble( array( $this->row( 1, 'group_off', array(), 0, 0, 'acf-disabled' ), $bad ), array() );
		$this->assertCount( 1, $out );
		$this->assertFalse( $out[0]['active'] );
	}

	/**
	 * Flexible content is found at any depth.
	 */
	public function test_has_flexible(): void {
		$this->assertTrue( StoredDefinitions::hasFlexible( array( array( 'type' => 'repeater', 'sub_fields' => array( array( 'type' => 'flexible_content' ) ) ) ) ) );
		$this->assertFalse( StoredDefinitions::hasFlexible( array( array( 'type' => 'text' ) ) ) );
	}

	/**
	 * JSON data must be a group.
	 */
	public function test_from_json_data(): void {
		$this->assertNull( StoredDefinitions::fromJsonData( array( 'key' => 'field_x' ) ) );
		$this->assertNull( StoredDefinitions::fromJsonData( 'x' ) );
		$group = StoredDefinitions::fromJsonData( array( 'key' => 'group_j', 'fields' => array( array( 'key' => 'field_j', 'type' => 'text' ) ) ) );
		$this->assertTrue( $group['active'] );
		$this->assertCount( 1, $group['fields'] );
	}
}

<?php
/**
 * Stored field group definition reader tests.
 *
 * @package NF
 */

use NFields\Migration\StoredDefinitions;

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
	 * @param int                 $parent_id Parent id.
	 * @param int                 $order  Menu order.
	 * @param string              $status Status.
	 * @return array<string,mixed>
	 */
	private function row( int $id, string $key, array $data, int $parent_id = 0, int $order = 0, string $status = 'publish' ): array {
		return array(
			'ID'           => $id,
			'post_name'    => $key,
			'post_title'   => 'T ' . $key,
			'post_content' => serialize( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			'post_status'  => $status,
			'post_parent'  => $parent_id,
			'menu_order'   => $order,
		);
	}

	/**
	 * Fields nest under their parents and sort by menu order.
	 */
	public function test_assemble_nests_and_orders(): void {
		$groups = array( $this->row( 1, 'group_a', array( 'location' => array() ) ) );
		$text   = array(
			'name' => 'b',
			'type' => 'text',
		);
		$rep    = array(
			'name' => 'rep',
			'type' => 'repeater',
		);
		$sub    = array(
			'name' => 'sub',
			'type' => 'text',
		);
		$fields = array(
			$this->row( 3, 'field_b', $text, 1, 2 ),
			$this->row( 2, 'field_rep', $rep, 1, 1 ),
			$this->row( 4, 'field_sub', $sub, 2, 0 ),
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
	 * ACF keeps a field's name in post_excerpt, not in its serialized settings.
	 */
	public function test_field_name_comes_from_post_excerpt(): void {
		$groups                 = array( $this->row( 1, 'group_n', array( 'location' => array() ) ) );
		$named                  = $this->row( 2, 'field_n', array( 'type' => 'text' ), 1, 0 );
		$named['post_excerpt']  = 'real_name';
		$legacy                 = $this->row(
			3,
			'field_l',
			array(
				'type' => 'text',
				'name' => 'from_settings',
			),
			1,
			1
		);
		$legacy['post_excerpt'] = '';
		$out                    = StoredDefinitions::assemble( $groups, array( $named, $legacy ) );
		$this->assertSame( array( 'real_name', 'from_settings' ), array_column( $out[0]['fields'], 'name' ) );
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
		$flex = array( 'type' => 'flexible_content' );
		$rep  = array(
			'type'       => 'repeater',
			'sub_fields' => array( $flex ),
		);
		$this->assertTrue( StoredDefinitions::hasFlexible( array( $rep ) ) );
		$this->assertFalse( StoredDefinitions::hasFlexible( array( array( 'type' => 'text' ) ) ) );
	}

	/**
	 * JSON data must be a group.
	 */
	public function test_from_json_data(): void {
		$this->assertNull( StoredDefinitions::fromJsonData( array( 'key' => 'field_x' ) ) );
		$this->assertNull( StoredDefinitions::fromJsonData( 'x' ) );
		$field = array(
			'key'  => 'field_j',
			'type' => 'text',
		);
		$group = StoredDefinitions::fromJsonData(
			array(
				'key'    => 'group_j',
				'fields' => array( $field ),
			)
		);
		$this->assertTrue( $group['active'] );
		$this->assertCount( 1, $group['fields'] );
	}
}

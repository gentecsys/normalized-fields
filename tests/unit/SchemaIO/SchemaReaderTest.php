<?php
/**
 * Schema reader and validator (WP 4.5a).
 *
 * @package NF
 */

use NF\SchemaIO\SchemaReader;

/**
 * Formats, validation, unknown types and flexible content.
 */
class SchemaReaderTest extends WP_UnitTestCase {

	/**
	 * A valid group.
	 *
	 * @param array<string,mixed> $over Overrides.
	 * @return array<string,mixed>
	 */
	private function group( array $over = array() ): array {
		return array_merge(
			array(
				'key'      => 'group_events',
				'title'    => 'Event details',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'event' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_start', 'name' => 'start', 'type' => 'date_picker' ),
					array(
						'key'        => 'field_sessions',
						'name'       => 'sessions',
						'type'       => 'repeater',
						'sub_fields' => array( array( 'key' => 'field_s_date', 'name' => 'date', 'type' => 'text' ) ),
					),
				),
			),
			$over
		);
	}

	/**
	 * Read data.
	 *
	 * @param array<mixed> $data Data.
	 * @return array<string,mixed>
	 */
	private function read( array $data ): array {
		return ( new SchemaReader() )->read( (string) wp_json_encode( $data ) );
	}

	/**
	 * Three input shapes give the same collection.
	 */
	public function test_all_formats(): void {
		$g = $this->group();
		foreach ( array(
			array( 'nf_schema_version' => 1, 'collections' => array( $g ) ),
			array( $g ),
			$g,
		) as $data ) {
			$r = $this->read( $data );
			$this->assertTrue( $r['ok'] );
			$this->assertSame( array( 'group_events' ), array_column( $r['collections'], 'key' ) );
		}
	}

	/**
	 * Post types, taxonomies and options pages in an ACF 6.1 list go to their own sections.
	 */
	public function test_other_definitions(): void {
		$r = $this->read(
			array(
				$this->group(),
				array( 'key' => 'post_type_abc', 'title' => 'Event' ),
				array( 'key' => 'taxonomy_abc', 'title' => 'Genre' ),
				array( 'key' => 'ui_options_page_abc', 'page_title' => 'Settings' ),
			)
		);
		$this->assertTrue( $r['ok'] );
		$this->assertCount( 1, $r['post_types'] );
		$this->assertCount( 1, $r['taxonomies'] );
		$this->assertCount( 1, $r['options_pages'] );
		$this->assertCount( 1, $r['collections'] );
	}

	/**
	 * Bad input is an error, never a notice.
	 */
	public function test_invalid_input(): void {
		$reader = new SchemaReader();
		$this->assertFalse( $reader->read( 'nope' )['ok'] );
		$this->assertFalse( $reader->read( '"x"' )['ok'] );
		$this->assertFalse( $reader->read( str_repeat( ' ', SchemaReader::MAX_BYTES + 1 ) )['ok'] );
		$this->assertFalse( $this->read( array( 'nf_schema_version' => 2, 'collections' => array() ) )['ok'] );
		$this->assertFalse( $this->read( array( 'a' => 'b' ) )['ok'] );
	}

	/**
	 * Key, title, location, nf block and name rules.
	 *
	 * @dataProvider invalid_groups
	 *
	 * @param array<string,mixed> $group Group with one fault.
	 */
	public function test_validation( array $group ): void {
		$r = $this->read( array( $group ) );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( array(), $r['collections'] );
		$this->assertNotEmpty( $r['errors'] );
	}

	/**
	 * Faulty groups.
	 *
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public function invalid_groups(): array {
		$f = fn( array $field ) => $this->group( array( 'fields' => array( array_merge( array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text' ), $field ) ) ) );
		return array(
			'group key'     => array( $this->group( array( 'key' => 'events' ) ) ),
			'no title'      => array( $this->group( array( 'title' => ' ' ) ) ),
			'fields shape'  => array( $this->group( array( 'fields' => 'x' ) ) ),
			'location'      => array( $this->group( array( 'location' => array( array( array( 'param' => 'a', 'operator' => '>', 'value' => 'b' ) ) ) ) ) ),
			'bad hash'      => array( $this->group( array( 'nf_hash' => 'md5:1' ) ) ),
			'field key'     => array( $f( array( 'key' => 'a' ) ) ),
			'no name'       => array( $f( array( 'name' => null ) ) ),
			'no type'       => array( $f( array( 'type' => '' ) ) ),
			'choices'       => array( $f( array( 'choices' => 'x' ) ) ),
			'unknown nf'    => array( $f( array( 'nf' => array( 'bogus' => true ) ) ) ),
			'slot'          => array( $f( array( 'nf' => array( 'slot' => 'z9' ) ) ) ),
			'storage'       => array( $f( array( 'nf' => array( 'storage' => 'json' ) ) ) ),
			'sort mode'     => array( $f( array( 'nf' => array( 'sort' => array( 'mode' => 'x' ) ) ) ) ),
			'rollup'        => array( $f( array( 'nf' => array( 'rollups' => array( 'sum:a' ) ) ) ) ),
			'filterable'    => array( $f( array( 'nf' => array( 'filterable' => 'yes' ) ) ) ),
		);
	}

	/**
	 * Valid nf settings and nameless layout fields pass.
	 */
	public function test_valid_nf_and_nameless(): void {
		$g = $this->group(
			array(
				'fields' => array(
					array( 'key' => 'field_tab', 'name' => '', 'type' => 'tab' ),
					array(
						'key'  => 'field_a',
						'name' => 'a',
						'type' => 'repeater',
						'nf'   => array(
							'filterable' => true,
							'slot'       => 't1',
							'storage'    => 'normalized',
							'sort'       => array( 'mode' => 'on_save', 'by' => 'sub_field:d', 'order' => 'asc' ),
							'rollups'    => array( 'min:d', 'count:d' ),
						),
					),
				),
			)
		);
		$this->assertTrue( $this->read( array( $g ) )['ok'] );
	}

	/**
	 * Repeated keys are errors, in groups and across fields.
	 */
	public function test_duplicate_keys(): void {
		$this->assertFalse( $this->read( array( $this->group(), $this->group() ) )['ok'] );
		$g = $this->group( array( 'fields' => array(
			array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text' ),
			array( 'key' => 'field_a', 'name' => 'b', 'type' => 'text' ),
		) ) );
		$this->assertFalse( $this->read( array( $g ) )['ok'] );
	}

	/**
	 * An unknown type is listed with a warning and the collection still imports.
	 */
	public function test_unknown_type(): void {
		$g = $this->group( array( 'fields' => array( array( 'key' => 'field_x', 'name' => 'x', 'type' => 'acfe_forms' ) ) ) );
		$r = $this->read( array( $g ) );
		$this->assertTrue( $r['ok'] );
		$this->assertCount( 1, $r['collections'] );
		$this->assertSame( array( 'acfe_forms' => array( 'field_x' ) ), $r['unknown_types'] );
		$this->assertSame( 'unknown_type', $r['warnings'][0]['code'] );
	}

	/**
	 * Flexible content, at any depth or in a layout, skips the collection without failing the file.
	 */
	public function test_flexible_content_skipped(): void {
		$flex = array(
			'key'     => 'field_flex',
			'name'    => 'blocks',
			'type'    => 'flexible_content',
			'layouts' => array( array( 'key' => 'layout_1', 'sub_fields' => array( array( 'key' => 'field_l1', 'name' => 'l', 'type' => 'text' ) ) ) ),
		);
		$nested = $this->group( array(
			'key'    => 'group_nested',
			'fields' => array( array( 'key' => 'field_g', 'name' => 'g', 'type' => 'group', 'sub_fields' => array( array_merge( $flex, array( 'key' => 'field_flex2' ) ) ) ) ),
		) );
		$r = $this->read( array( $this->group( array( 'fields' => array( $flex ) ) ), $nested, $this->group( array( 'key' => 'group_ok' ) ) ) );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( 'group_ok' ), array_column( $r['collections'], 'key' ) );
		$this->assertSame( array( 'group_events', 'group_nested' ), array_column( $r['skipped'], 'key' ) );
		$this->assertSame( array( 'field_flex' ), $r['skipped'][0]['fields'] );
	}

	/**
	 * Nesting beyond the limit is refused.
	 */
	public function test_depth_limit(): void {
		$field = array( 'key' => 'field_leaf', 'name' => 'leaf', 'type' => 'text' );
		for ( $i = 0; $i < SchemaReader::MAX_DEPTH + 1; $i++ ) {
			$field = array( 'key' => 'field_n' . $i, 'name' => 'n', 'type' => 'group', 'sub_fields' => array( $field ) );
		}
		$this->assertFalse( $this->read( array( $this->group( array( 'fields' => array( $field ) ) ) ) )['ok'] );
	}

	/**
	 * A byte order mark is ignored and one bad collection does not hide the good ones' errors.
	 */
	public function test_bom_and_mixed(): void {
		$r = ( new SchemaReader() )->read( "\xEF\xBB\xBF" . wp_json_encode( array( $this->group(), $this->group( array( 'key' => 'bad' ) ) ) ) );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( array( 'group_events' ), array_column( $r['collections'], 'key' ) );
	}

	/**
	 * An empty name is valid (ACF exports it for seamless clones); an empty file is not.
	 */
	public function test_empty_name_and_empty_file(): void {
		$g = $this->group( array( 'fields' => array( array( 'key' => 'field_c', 'name' => '', 'type' => 'clone' ) ) ) );
		$this->assertTrue( $this->read( array( $g ) )['ok'] );
		$this->assertFalse( $this->read( array() )['ok'] );
	}

	/**
	 * Warnings of a collection that is skipped are not reported.
	 */
	public function test_rejected_collection_leaves_no_warnings(): void {
		$g = $this->group( array( 'fields' => array(
			array( 'key' => 'field_x', 'name' => 'x', 'type' => 'acfe_forms' ),
			array( 'key' => 'field_f', 'name' => 'f', 'type' => 'flexible_content' ),
		) ) );
		$r = $this->read( array( $g ) );
		$this->assertSame( array(), $r['unknown_types'] );
		$this->assertSame( array( 'flexible_content' ), array_column( $r['warnings'], 'code' ) );
	}
}

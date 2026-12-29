<?php
/**
 * Schema reader and validator (WP 4.5a).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, NormalizedArrays, Universal.WhiteSpace.PrecisionAlignment

use NFields\Collections\CollectionSanitizer;
use NFields\SchemaIO\SchemaReader;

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
			array( 'nfields_schema_version' => 1, 'collections' => array( $g ) ),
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
		$this->assertFalse( $this->read( array( 'nfields_schema_version' => 2, 'collections' => array() ) )['ok'] );
		$this->assertFalse( $this->read( array( 'a' => 'b' ) )['ok'] );
	}

	/**
	 * Key, title, location, nfields block and name rules.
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
			'group key'       => array( $this->group( array( 'key' => 'events' ) ) ),
			'no title'        => array( $this->group( array( 'title' => ' ' ) ) ),
			'fields shape'    => array( $this->group( array( 'fields' => 'x' ) ) ),
			'location'        => array( $this->group( array( 'location' => array( array( array( 'param' => 'a', 'operator' => '>', 'value' => 'b' ) ) ) ) ) ),
			'bad hash'        => array( $this->group( array( 'nfields_hash' => 'md5:1' ) ) ),
			'field key'       => array( $f( array( 'key' => 'a' ) ) ),
			'no name'         => array( $f( array( 'name' => null ) ) ),
			'no type'         => array( $f( array( 'type' => '' ) ) ),
			'choices'         => array( $f( array( 'choices' => 'x' ) ) ),
			'unknown nfields' => array( $f( array( 'nfields' => array( 'bogus' => true ) ) ) ),
			'slot'            => array( $f( array( 'nfields' => array( 'slot' => 'z9' ) ) ) ),
			'storage'         => array( $f( array( 'nfields' => array( 'storage' => 'json' ) ) ) ),
			'sort mode'       => array( $f( array( 'nfields' => array( 'sort' => array( 'mode' => 'x' ) ) ) ) ),
			'rollup'          => array( $f( array( 'nfields' => array( 'rollups' => array( 'sum:a' ) ) ) ) ),
			'field type'      => array( $f( array( 'sub_fields' => 'x' ) ) ),
			'key newline'     => array( $f( array( 'key' => "field_a\n" ) ) ),
			'menu order'      => array( $this->group( array( 'menu_order' => 'first' ) ) ),
			'sort shape'      => array( $f( array( 'nfields' => array( 'sort' => 'asc' ) ) ) ),
			'rollups shape'   => array( $f( array( 'nfields' => array( 'rollups' => 'min:a' ) ) ) ),
			'filterable'      => array( $f( array( 'nfields' => array( 'filterable' => 'yes' ) ) ) ),
		);
	}

	/**
	 * Valid nfields settings and nameless layout fields pass.
	 */
	public function test_valid_nfields_and_nameless(): void {
		$g = $this->group(
			array(
				'fields' => array(
					array( 'key' => 'field_tab', 'name' => '', 'type' => 'tab' ),
					array(
						'key'     => 'field_a',
						'name'    => 'a',
						'type'    => 'repeater',
						'nfields' => array(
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
		$a = array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text' );
		$g = $this->group( array( 'fields' => array( $a, array_merge( $a, array( 'name' => 'b' ) ) ) ) );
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
		$flex   = array(
			'key'     => 'field_flex',
			'name'    => 'blocks',
			'type'    => 'flexible_content',
			'layouts' => array( array( 'key' => 'layout_1', 'sub_fields' => array( array( 'key' => 'field_l1', 'name' => 'l', 'type' => 'text' ) ) ) ),
		);
		$inner  = array( array( 'key' => 'field_g', 'name' => 'g', 'type' => 'group', 'sub_fields' => array( array_merge( $flex, array( 'key' => 'field_flex2' ) ) ) ) );
		$nested = $this->group( array( 'key' => 'group_nested', 'fields' => $inner ) );
		$r      = $this->read( array( $this->group( array( 'fields' => array( $flex ) ) ), $nested, $this->group( array( 'key' => 'group_ok' ) ) ) );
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
		for ( $i = 0; $i < CollectionSanitizer::MAX_DEPTH + 1; $i++ ) {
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
		$x = array( 'key' => 'field_x', 'name' => 'x', 'type' => 'acfe_forms' );
		$f = array( 'key' => 'field_f', 'name' => 'f', 'type' => 'flexible_content' );
		$r = $this->read( array( $this->group( array( 'fields' => array( $x, $f ) ) ) ) );
		$this->assertSame( array(), $r['unknown_types'] );
		$this->assertSame( array( 'flexible_content' ), array_column( $r['warnings'], 'code' ) );
	}

	/**
	 * What the collection builder stores is read back: an on/off setting is 1 there. Numbers come as numbers, and a tab
	 * may come without a name.
	 */
	public function test_normalises(): void {
		$sub = array( 'key' => 'field_a', 'name' => 'a', 'type' => 'icon_picker', 'nfields' => array( 'rest_filterable' => 1, 'count' => '0' ) );
		$g   = $this->group(
			array(
				'menu_order' => '-2',
				'location'   => array( array( array( 'param' => 'page', 'operator' => '==', 'value' => 12 ) ) ),
				'fields'     => array(
					array( 'key' => 'field_t', 'type' => 'tab' ),
					array( 'key' => 'field_g', 'name' => 'g', 'type' => 'group', 'sub_fields' => array( $sub ) ),
				),
			)
		);
		$r   = $this->read( $g );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( array(), $r['warnings'], 'icon_picker is known.' );
		$out = $r['collections'][0];
		$this->assertSame( -2, $out['menu_order'] );
		$this->assertSame( '12', $out['location'][0][0]['value'] );
		$this->assertSame( '', $out['fields'][0]['name'] );
		$this->assertSame( array( 'rest_filterable' => true, 'count' => false ), $out['fields'][1]['sub_fields'][0]['nfields'] );
	}

	/**
	 * A type another plugin adds to the builder is known here too.
	 */
	public function test_added_type_is_known(): void {
		$add = static fn( array $types ): array => array_merge( $types, array( 'acfe_forms' ) );
		add_filter( 'nfields/collections/field_types', $add );
		$r   = $this->read( $this->group( array( 'fields' => array( array( 'key' => 'field_x', 'name' => 'x', 'type' => 'acfe_forms' ) ) ) ) );
		remove_filter( 'nfields/collections/field_types', $add );
		$this->assertSame( array(), $r['unknown_types'] );
	}

	/**
	 * Keys of a collection that is not imported do not block another one, and its faults do not fail the file.
	 */
	public function test_skipped_collection_blocks_nothing(): void {
		$flex = $this->group( array( 'key' => 'group_flex' ) );

		$flex['fields'][] = array( 'key' => 'field_f', 'name' => 'f', 'type' => 'flexible_content' );
		$flex['fields'][] = array( 'key' => 'not a key', 'name' => 'b', 'type' => 'text' );
		$r                = $this->read( array( $flex, $this->group() ) );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( 'group_events' ), array_column( $r['collections'], 'key' ) );
	}

	/**
	 * The limits are those of saving a collection, errors say where they are, and their number is limited.
	 */
	public function test_limits_and_error_paths(): void {
		$field = static fn( int $i, string $type = 'text' ): array => array( 'key' => 'field_' . $i, 'name' => 'f' . $i, 'type' => $type );
		$most  = array_map( $field, range( 1, CollectionSanitizer::MAX_FIELDS ) );
		$this->assertTrue( $this->read( $this->group( array( 'fields' => $most ) ) )['ok'] );
		$r = $this->read( $this->group( array( 'fields' => array_merge( $most, array( $field( 9998 ), $field( 9999 ) ) ) ) ) );
		$this->assertSame( array( 'group_events' ), array_column( $r['errors'], 'path' ) );

		$bad = array_map( static fn( int $i ): array => $field( $i, '' ), range( 1, SchemaReader::MAX_ERRORS + 5 ) );
		$r   = $this->read( $this->group( array( 'fields' => $bad ) ) );
		$this->assertCount( SchemaReader::MAX_ERRORS, $r['errors'] );
		$this->assertSame( 'group_events/field_1', $r['errors'][0]['path'] );
	}
}

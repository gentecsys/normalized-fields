<?php
/**
 * The schema reader against files written by a real ACF.
 *
 * @package NormalizedFields
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing

declare(strict_types=1);

use NFields\SchemaIO\SchemaExporter;
use NFields\SchemaIO\SchemaReader;

/**
 * A field of every type ACF has, exported as ACF's Tools screen does it.
 */
class SchemaReaderExportTest extends WP_UnitTestCase {

	/**
	 * The export is read without errors or unknown types, and ACF's own settings come out unchanged.
	 */
	public function test_reads_every_field_type(): void {
		$types  = array_diff( array_keys( acf_get_field_types() ), array( 'flexible_content' ) );
		$fields = array();
		foreach ( $types as $type ) {
			$fields[] = array( 'key' => 'field_exp_' . $type, 'name' => 'exp_' . $type, 'label' => $type, 'type' => $type );
		}
		$this->assertGreaterThan( 25, count( $fields ) );
		acf_import_field_group(
			array(
				'key'      => 'group_nfields_export',
				'title'    => 'Export',
				'fields'   => $fields,
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
			)
		);
		$loaded           = acf_get_field_group( 'group_nfields_export' );
		$loaded['fields'] = acf_get_fields( $loaded );
		$group            = acf_prepare_field_group_for_export( $loaded );
		$json             = acf_json_encode( array( $group ) );

		$read = ( new SchemaReader() )->read( $json );
		$this->assertSame( array(), $read['errors'] );
		// SCF's menu field has no storage of its own in NF yet; it is kept as JSON like any other unknown type.
		$this->assertSame( array(), array_diff( array_keys( $read['unknown_types'] ), array( 'nav_menu' ) ) );
		$this->assertTrue( $read['ok'] );
		$this->assertSame( json_decode( $json, true ), $read['collections'] );

		// Written back as ACF JSON, the file is what ACF wrote; and the group as loaded exports as ACF exports it.
		$this->assertSame( json_decode( $json, true ), SchemaExporter::acf( $read['collections'] )['groups'] );
		$this->assertSame( array( $group ), SchemaExporter::acf( array( $loaded ) )['groups'] );
	}

	/**
	 * With ACF holding the collections, export reads ACF's groups and their fields, and keeps only the keys asked for.
	 */
	public function test_export_reads_acf_groups(): void {
		$this->assertFalse( \NFields\Plugin::standalone() );
		acf_import_field_group(
			array(
				'key'      => 'group_nfields_fromacf',
				'title'    => 'From ACF',
				'fields'   => array( array( 'key' => 'field_nfields_fromacf', 'name' => 'from_acf', 'label' => 'From ACF', 'type' => 'text' ) ),
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
			)
		);
		$groups = SchemaExporter::fromAcf( array( 'group_nfields_fromacf' ) );
		$this->assertCount( 1, $groups );
		$this->assertSame( array( 'field_nfields_fromacf' ), array_column( $groups[0]['fields'], 'key' ) );
		$bundle = SchemaExporter::nfields( $groups );
		$this->assertSame( 'From ACF', $bundle['collections'][0]['title'] );
		$this->assertTrue( ( new SchemaReader() )->read( SchemaExporter::encode( $bundle ) )['ok'] );
	}
}

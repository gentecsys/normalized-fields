<?php
/**
 * Schema export (WP 4.5c).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, NormalizedArrays, Universal.WhiteSpace.PrecisionAlignment, PEAR.Functions.FunctionCallSignature, Generic.Formatting.MultipleStatementAlignment

use NFields\SchemaIO\SchemaExporter;
use NFields\SchemaIO\SchemaReader;

/**
 * NF JSON, ACF JSON and the corpus round trip.
 */
class SchemaExporterTest extends WP_UnitTestCase {

	/**
	 * A collection with NF settings.
	 *
	 * @return array<string,mixed>
	 */
	private function group(): array {
		return array(
			'key'            => 'group_a',
			'title'          => 'A',
			'nfields_hash'   => 'sha256:abc',
			'nfields_source' => 'db',
			'ID'             => 0,
			'local'          => 'php',
			'_valid'         => true,
			'fields'         => array(
				array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text', 'nfields' => array( 'filterable' => 1, 'slot' => 's1' ), 'ID' => 0, 'parent' => 'group_a', 'menu_order' => 0, '_name' => 'a', '_valid' => 1, 'local' => 'php' ),
				array(
					'key'        => 'field_r',
					'name'       => 'r',
					'type'       => 'repeater',
					'nfields'    => array( 'storage' => 'normalized' ),
					'sub_fields' => array( array( 'key' => 'field_s', 'name' => 's', 'type' => 'fancy', 'nfields' => array( 'count' => true ) ) ),
				),
			),
		);
	}

	/**
	 * NF JSON keeps the nfields blocks and hash, drops the source marker.
	 */
	public function test_nfields_bundle(): void {
		$bundle = SchemaExporter::nfields( array( $this->group() ), array( 'taxonomies' => array( array( 'key' => 'taxonomy_x' ) ) ), 0 );
		$this->assertSame( 1, $bundle['nfields_schema_version'] );
		$this->assertSame( '1970-01-01T00:00:00Z', $bundle['exported'] );
		$this->assertArrayHasKey( 'nfields', $bundle['collections'][0]['fields'][0] );
		$this->assertSame( 'sha256:abc', $bundle['collections'][0]['nfields_hash'] );
		$this->assertSame( array( 'key', 'title', 'nfields_hash', 'fields' ), array_keys( $bundle['collections'][0] ), 'Keys ACF adds on load are dropped.' );
		$this->assertSame( array( 'key', 'name', 'type', 'nfields' ), array_keys( $bundle['collections'][0]['fields'][0] ) );
		$this->assertSame( array( 'filterable' => true, 'slot' => 's1' ), $bundle['collections'][0]['fields'][0]['nfields'] );
		$this->assertArrayNotHasKey( 'post_types', $bundle );
		$this->assertCount( 1, $bundle['taxonomies'] );
	}

	/**
	 * ACF JSON has no nfields keys at any depth.
	 */
	public function test_acf_strips_nf(): void {
		$out = SchemaExporter::acf( array( $this->group() ) );
		$this->assertStringNotContainsString( '"nfields', SchemaExporter::encode( $out['groups'] ) );
		$this->assertSame( array(), $out['warnings'] );
		$this->assertSame( array( 'key', 'title', 'fields' ), array_keys( $out['groups'][0] ) );
		$this->assertSame( array( 'key', 'name', 'type' ), array_keys( $out['groups'][0]['fields'][0] ) );
		$this->assertSame( 'fancy', $out['groups'][0]['fields'][1]['sub_fields'][0]['type'] );
	}

	/**
	 * NF-only types are downgraded with a warning.
	 */
	public function test_downgrade_warns(): void {
		$add = static fn(): array => array( 'fancy' => 'text' );
		add_filter( 'nfields/schema/acf_downgrades', $add );
		$out = SchemaExporter::acf( array( $this->group() ) );
		remove_filter( 'nfields/schema/acf_downgrades', $add );
		$this->assertSame( 'text', $out['groups'][0]['fields'][1]['sub_fields'][0]['type'] );
		$this->assertSame( 'downgraded_type', $out['warnings'][0]['code'] );
		$this->assertSame( 'group_a/field_s', $out['warnings'][0]['path'] );
	}

	/**
	 * Corpus files import, then export with the core keys unchanged.
	 */
	public function test_corpus_round_trip(): void {
		$files = glob( dirname( __DIR__, 2 ) . '/corpus/acf/*.json' );
		$this->assertNotEmpty( $files );
		foreach ( (array) $files as $file ) {
			$source = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$read   = ( new SchemaReader() )->readData( $source );
			$this->assertTrue( $read['ok'], basename( $file ) );
			$out = SchemaExporter::acf( $read['collections'] );
			$in  = array_is_list( $source ) ? $source : array( $source );
			$this->assertCount( count( $in ), $out['groups'], basename( $file ) );
			foreach ( $in as $i => $group ) {
				$this->assertSame( array(), self::lost( $group, $out['groups'][ $i ], basename( $file ) ), basename( $file ) );
			}
		}
	}

	/**
	 * Keys and values of the source missing from the export (the reader may add keys).
	 *
	 * @param mixed  $in   Source.
	 * @param mixed  $out  Export.
	 * @param string $path Where.
	 * @return string[]
	 */
	private static function lost( mixed $in, mixed $out, string $path ): array {
		if ( ! is_array( $in ) || ! is_array( $out ) ) {
			return ( (string) $in === (string) $out || $in === $out ) ? array() : array( $path );
		}
		$lost = array();
		foreach ( $in as $k => $v ) {
			if ( ! array_key_exists( $k, $out ) ) {
				$lost[] = $path . '.' . $k;
				continue;
			}
			array_push( $lost, ...self::lost( $v, $out[ $k ], $path . '.' . $k ) );
		}
		return $lost;
	}
}

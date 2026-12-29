<?php
/**
 * Content package export (WP 4.6d).
 *
 * @package NF
 */

use NFields\Migration\ContentExporter;
use NFields\Migration\ContentObjects;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Values by field name, identity manifest, Series rows and the zip.
 */
class ContentExporterTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Field definitions handed to the exporter.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $defs;

	/**
	 * Register fields.
	 */
	public function set_up() {
		parent::set_up();
		NFields\Install\Schema::install();
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t46d%' ) );
		$fields->flush();
		$fields->register( 'field_t46d_title', 'subtitle', DataTable::Str );
		$fields->register( 'field_t46d_hero', 'hero', DataTable::Int );
		$s = $fields->register( 'field_t46d_rows', 'blocks', DataTable::Rows );
		$fields->register( 'field_t46d_rows_txt', 'text', DataTable::Str, false, $s->id );
		$l = $fields->register( 'field_t46d_link', 'link', DataTable::None );
		$fields->register( 'field_t46d_link_url', 'url', DataTable::Str, false, $l->id );
		$fields->register( 'field_t46d_link_title', 'title', DataTable::Str, false, $l->id );
		$fields->register( 'field_t46d_clone_field_t46d_src', 'tagline', DataTable::Str );
		$this->store = new Store( $db, $fields );
		$this->defs  = array(
			array(
				'key'  => 'field_t46d_title',
				'name' => 'subtitle',
				'type' => 'text',
			),
			array(
				'key'  => 'field_t46d_hero',
				'name' => 'hero',
				'type' => 'image',
			),
			array(
				'key'        => 'field_t46d_rows',
				'name'       => 'blocks',
				'type'       => 'repeater',
				'sub_fields' => array(
					array(
						'key'  => 'field_t46d_rows_txt',
						'name' => 'text',
						'type' => 'text',
					),
				),
			),
		);
	}

	/**
	 * Read an NDJSON file.
	 *
	 * @param string $path File.
	 * @return array<int,array<string,mixed>>
	 */
	private function lines( string $path ): array {
		$out = array();
		foreach ( file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
			$out[] = json_decode( $line, true );
		}
		return $out;
	}

	/**
	 * Values by name, Series rows as lists, objects without values only in the manifest.
	 */
	public function test_values_by_field_name_and_manifest(): void {
		$a = self::factory()->post->create( array( 'post_name' => 't46d-a' ) );
		$b = self::factory()->post->create( array( 'post_name' => 't46d-b' ) );
		$this->store->set( ObjectType::Post, $a, 'field_t46d_title', 'Hello' );
		$this->store->set( ObjectType::Post, $a, 'field_t46d_hero', 77 );
		$this->store->setRows( ObjectType::Post, $a, 'field_t46d_rows', array( array( 'text' => 'one' ), array( 'text' => 'two' ) ) );
		$dir = get_temp_dir() . 'nfields-t46d-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$only   = array( $a, $b );
		$lister = static fn( string $t, int $after, int $limit ): array => 'post' === $t ? array_values( array_filter( ContentObjects::list( 'post', $after, max( $limit, 500 ) ), static fn( array $o ): bool => in_array( $o['id'], $only, true ) ) ) : array();
		$report = ( new ContentExporter( $this->store, fn(): array => $this->defs, $lister ) )->export( $dir, array( 'post' ) );

		$this->assertSame( 2, $report['counts']['post']['objects'] );
		$this->assertSame( 1, $report['counts']['post']['with_values'] );
		$values = $this->lines( $dir . '/values-posts.ndjson' );
		$this->assertCount( 1, $values );
		$this->assertSame( $a, $values[0]['id'] );
		$this->assertSame( 'Hello', $values[0]['values']['subtitle'] );
		$this->assertSame( 77, (int) $values[0]['values']['hero'] );
		$this->assertSame( array( 'one', 'two' ), array_column( $values[0]['values']['blocks'], 'text' ) );
		$man = $this->lines( $dir . '/manifest.ndjson' );
		$this->assertSame( array( $a, $b ), array_column( $man, 'id' ) );
		$this->assertSame( 't46d-a', $man[0]['slug'] );
		$this->assertSame( get_post( $a )->guid, $man[0]['guid'] );
		$meta = json_decode( (string) file_get_contents( $dir . '/manifest.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( ContentExporter::VERSION, $meta['nfields_content_version'] );
		$this->assertContains( 'hero', array_column( $meta['fields'], 'name' ) );
		$this->assertNotContains( 'values-terms.ndjson', $meta['files'] );

		$zip = $dir . '/p.zip';
		if ( class_exists( ZipArchive::class ) ) {
			$this->assertTrue( ContentExporter::zip( $dir, $zip, $report['files'] ) );
			$z = new ZipArchive();
			$z->open( $zip );
			$this->assertNotFalse( $z->locateName( 'manifest.ndjson' ) );
			$z->close();
		}
	}

	/**
	 * Batches: more objects than one batch are all written once, in ID order.
	 */
	public function test_batches_cover_every_object(): void {
		$dir = get_temp_dir() . 'nfields-t46d-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$all    = range( 1, 450 );
		$lister = static function ( string $t, int $after, int $limit ) use ( $all ): array {
			if ( 'user' !== $t ) {
				return array();
			}
			$ids = array_slice( array_filter( $all, static fn( int $i ): bool => $i > $after ), 0, $limit );
			return array_map(
				static fn( int $i ): array => array(
					'id'  => $i,
					'ref' => array( 'login' => 'u' . $i ),
				),
				$ids
			);
		};
		$report = ( new ContentExporter( $this->store, fn(): array => $this->defs, $lister ) )->export( $dir, array( 'user' ) );
		$this->assertSame( 450, $report['counts']['user']['objects'] );
		$this->assertCount( 450, $this->lines( $dir . '/manifest.ndjson' ) );
	}

	/**
	 * Run an export of two posts with extra field definitions; values lines by post ID.
	 *
	 * @param int[]                          $posts Post IDs.
	 * @param array<int,array<string,mixed>> $defs  Field definitions.
	 * @return array{report:array<string,mixed>,values:array<int,array<string,mixed>>}
	 */
	private function exportPosts( array $posts, array $defs ): array {
		$dir    = get_temp_dir() . 'nfields-t46d-' . wp_generate_password( 8, false );
		$lister = static fn( string $t, int $after, int $limit ): array => 'post' === $t ? array_values( array_filter( ContentObjects::list( 'post', $after, max( $limit, 500 ) ), static fn( array $o ): bool => in_array( $o['id'], $posts, true ) ) ) : array();
		wp_mkdir_p( $dir );
		$report = ( new ContentExporter( $this->store, static fn(): array => $defs, $lister ) )->export( $dir, array( 'post' ) );
		$values = array();
		foreach ( $this->lines( $dir . '/values-posts.ndjson' ) as $line ) {
			$values[ (int) $line['id'] ] = $line['values'];
		}
		return array(
			'report' => $report,
			'values' => $values,
		);
	}

	/**
	 * A link (or map, or group) whose parts are all empty is no value: the object gets no line and is not counted.
	 */
	public function test_empty_group_like_values_are_left_out(): void {
		$a = self::factory()->post->create();
		$b = self::factory()->post->create();
		$this->store->set( ObjectType::Post, $a, 'field_t46d_link_url', 'https://example.org/' );
		$link = array(
			'key'        => 'field_t46d_link',
			'name'       => 'link',
			'type'       => 'link',
			'sub_fields' => array(),
		);
		$out  = $this->exportPosts( array( $a, $b ), array( $link ) );
		$this->assertSame( 1, $out['report']['counts']['post']['with_values'] );
		$this->assertSame( array( $a ), array_keys( $out['values'] ) );
		$this->assertSame( 'https://example.org/', $out['values'][ $a ]['link']['url'] );
	}

	/**
	 * A seamless clone's fields are exported under the names ACF gives them, from their clone-scoped keys.
	 */
	public function test_seamless_clone_fields_are_exported(): void {
		$a = self::factory()->post->create();
		$this->store->set( ObjectType::Post, $a, 'field_t46d_clone_field_t46d_src', 'Cloned' );
		$clone = array(
			'key'        => 'field_t46d_clone',
			'name'       => 'shared',
			'type'       => 'clone',
			'display'    => 'seamless',
			'sub_fields' => array(
				array(
					'key'  => 'field_t46d_src',
					'name' => 'tagline',
					'type' => 'text',
				),
			),
		);
		$out   = $this->exportPosts( array( $a ), array( $clone ) );
		$this->assertSame( array( 'tagline' => 'Cloned' ), $out['values'][ $a ] );
	}
}

<?php
/**
 * Content package import (WP 4.6e).
 *
 * @package NF
 */

use NFields\Migration\ContentExporter;
use NFields\Migration\ContentImporter;
use NFields\Migration\ContentObjects;
use NFields\Migration\ContentResolver;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Matching by identity, ID remap in fields and Series sub-fields, unresolved list, dry run.
 */
class ContentImporterTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Field definitions.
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
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t46e%' ) );
		$fields->flush();
		$fields->register( 'field_t46e_title', 'subtitle', DataTable::Str );
		$fields->register( 'field_t46e_title2', 'subtitle', DataTable::Str );
		$fields->register( 'field_t46e_hero', 'hero', DataTable::Int );
		$fields->register( 'field_t46e_owner', 'owner', DataTable::Int );
		$s = $fields->register( 'field_t46e_rows', 'blocks', DataTable::Rows );
		$fields->register( 'field_t46e_rows_img', 'img', DataTable::Int, false, $s->id );
		$this->store = new Store( $db, $fields );
		$this->defs  = array(
			array(
				'key'  => 'field_t46e_title',
				'name' => 'subtitle',
				'type' => 'text',
			),
			array(
				'key'  => 'field_t46e_hero',
				'name' => 'hero',
				'type' => 'image',
			),
			array(
				'key'  => 'field_t46e_owner',
				'name' => 'owner',
				'type' => 'user',
			),
			array(
				'key'        => 'field_t46e_rows',
				'name'       => 'blocks',
				'type'       => 'repeater',
				'sub_fields' => array(
					array(
						'key'  => 'field_t46e_rows_img',
						'name' => 'img',
						'type' => 'image',
					),
				),
			),
		);
	}

	/**
	 * Write a package by hand: manifest and values of one post that references another post and a user.
	 *
	 * @param int    $old_post   Old ID of the described post.
	 * @param string $image_slug Slug of the referenced attachment.
	 * @return string Directory.
	 */
	private function package( int $old_post, string $image_slug = 't46e-image' ): string {
		$dir = get_temp_dir() . 'nfields-t46e-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$man  = ContentExporter::line(
			array(
				't'    => 'post',
				'id'   => $old_post,
				'guid' => 'http://old.example/?p=' . $old_post,
				'slug' => 't46e-target',
				'type' => 'post',
			)
		);
		$man .= ContentExporter::line(
			array(
				't'    => 'post',
				'id'   => 900,
				'guid' => 'http://old.example/?p=900',
				'slug' => $image_slug,
				'type' => 'attachment',
			)
		);
		$man .= ContentExporter::line(
			array(
				't'     => 'user',
				'id'    => 7,
				'login' => 't46e_author',
			)
		);
		file_put_contents( $dir . '/manifest.ndjson', $man ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$dir . '/values-posts.ndjson',
			ContentExporter::line(
				array(
					'id'     => $old_post,
					'values' => array(
						'subtitle' => 'Imported',
						'hero'     => 900,
						'owner'    => 7,
						'blocks'   => array(
							array( 'img' => 900 ),
							array( 'img' => 555 ),
						),
						'unknown'  => 'x',
					),
				)
			)
		);
		file_put_contents( $dir . '/manifest.json', (string) wp_json_encode( array( 'nfields_content_version' => ContentExporter::VERSION ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $dir;
	}

	/**
	 * Importer under test.
	 *
	 * @return ContentImporter
	 */
	private function importer(): ContentImporter {
		return new ContentImporter( $this->store, fn(): array => $this->defs, ContentResolver::find( ... ) );
	}

	/**
	 * Values land on the matching post with references remapped; a missing target is listed and kept.
	 */
	public function test_values_written_with_remapped_references(): void {
		$target = self::factory()->post->create(
			array(
				'post_name' => 't46e-target',
				'guid'      => 'http://old.example/?p=111',
			)
		);
		$img    = self::factory()->attachment->create( array( 'post_name' => 't46e-image' ) );
		$user   = self::factory()->user->create( array( 'user_login' => 't46e_author' ) );
		$dir    = $this->package( 111 );

		$report = $this->importer()->import( $dir );

		$this->assertSame( 'Imported', $this->store->get( ObjectType::Post, $target, 'field_t46e_title' ) );
		$this->assertSame( $img, (int) $this->store->get( ObjectType::Post, $target, 'field_t46e_hero' ) );
		$this->assertSame( $user, (int) $this->store->get( ObjectType::Post, $target, 'field_t46e_owner' ) );
		$rows = $this->store->getRows( ObjectType::Post, $target, 'field_t46e_rows' );
		$this->assertSame( $img, (int) $rows[0]['img'] );
		$this->assertSame( 555, (int) $rows[1]['img'] );
		$this->assertSame( 2, $report['matched']['post'] );
		$this->assertSame( 1, $report['matched']['user'] );
		$this->assertSame( array( 'unknown' ), $report['skipped_fields'] );
		$this->assertSame( 1, $report['unresolved_total'] );
		$this->assertSame( 'blocks.img', $report['unresolved'][0]['field'] );
		$this->assertSame( 555, $report['unresolved'][0]['old'] );
	}

	/**
	 * With `$kses`, imported text keeps only the HTML allowed in post content; without it the text is stored as it came.
	 */
	public function test_text_is_cleaned_on_request(): void {
		$target = self::factory()->post->create(
			array(
				'post_name' => 't46e-target',
				'guid'      => 'http://old.example/?p=113',
			)
		);
		$dir    = $this->package( 113 );
		$file   = $dir . '/values-posts.ndjson';
		$html   = '<b>Bold</b><script>x</script>';
		file_put_contents( $file, str_replace( '"Imported"', (string) wp_json_encode( $html ), (string) file_get_contents( $file ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->importer()->import( $dir, array( 'post' ) );
		$this->assertSame( $html, $this->store->get( ObjectType::Post, $target, 'field_t46e_title' ) );
		$this->importer()->import( $dir, array( 'post' ), false, true );
		$clean = (string) $this->store->get( ObjectType::Post, $target, 'field_t46e_title' );
		$this->assertStringStartsWith( '<b>Bold</b>', $clean );
		$this->assertStringNotContainsString( '<script', $clean );
	}

	/**
	 * A dry run matches and counts but writes nothing; an unmatched object is reported.
	 */
	public function test_dry_run_writes_nothing(): void {
		$target = self::factory()->post->create( array( 'post_name' => 't46e-target' ) );
		$dir    = $this->package( 112, 't46e-absent-image' );

		$report = $this->importer()->import( $dir, array( 'post' ), true );

		$this->assertTrue( $report['dry_run'] );
		$this->assertGreaterThan( 0, $report['written'] );
		$this->assertNull( $this->store->get( ObjectType::Post, $target, 'field_t46e_title' ) );
		$this->assertSame( 1, $report['unmatched']['post'] ); // The image post is not on this site.
	}

	/**
	 * Without a package manifest the import is refused.
	 */
	public function test_refuses_a_directory_without_manifest(): void {
		$dir = get_temp_dir() . 'nfields-t46e-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$this->expectException( RuntimeException::class );
		$this->importer()->import( $dir );
	}

	/**
	 * Round trip through the exporter: values exported by name come back on the matched post.
	 */
	public function test_round_trip_with_exporter(): void {
		$post = self::factory()->post->create( array( 'post_name' => 't46e-round' ) );
		$this->store->set( ObjectType::Post, $post, 'field_t46e_title', 'Round' );
		$dir = get_temp_dir() . 'nfields-t46e-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$lister = static fn( string $t, int $after, int $limit ): array => 'post' === $t ? array_values( array_filter( ContentObjects::list( 'post', $after, max( $limit, 500 ) ), static fn( array $o ): bool => $o['id'] === $post ) ) : array();
		( new ContentExporter( $this->store, fn(): array => $this->defs, $lister ) )->export( $dir, array( 'post' ) );
		$this->store->delete( ObjectType::Post, $post, 'field_t46e_title' );

		$this->importer()->import( $dir, array( 'post' ) );

		$this->assertSame( 'Round', $this->store->get( ObjectType::Post, $post, 'field_t46e_title' ) );
	}

	/**
	 * Options-page values travel in the package: exported once under the options object and written back to it, and a
	 * dry run writes nothing.
	 */
	public function test_options_values_round_trip(): void {
		$this->store->set( ObjectType::Option, 0, 'field_t46e_title', 'Site wide' );
		$dir = get_temp_dir() . 'nfields-t46g-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$none   = static fn( string $t, int $after, int $limit ): array => 'option' === $t ? ContentObjects::list( 'option', $after, $limit ) : array();
		$report = ( new ContentExporter( $this->store, fn(): array => $this->defs, $none ) )->export( $dir, array( 'option' ) );
		$this->assertSame( 1, $report['counts']['option']['with_values'] );
		$this->assertContains( 'values-options.ndjson', $report['files'] );
		$this->store->delete( ObjectType::Option, 0, 'field_t46e_title' );

		$dry = $this->importer()->import( $dir, array( 'option' ), true );
		$this->assertSame( 1, $dry['matched']['option'] );
		$this->assertNull( $this->store->get( ObjectType::Option, 0, 'field_t46e_title' ) );

		$this->importer()->import( $dir, array( 'option' ) );
		$this->assertSame( 'Site wide', $this->store->get( ObjectType::Option, 0, 'field_t46e_title' ) );
	}

	/**
	 * A name two fields share: the export records the key, and the import writes to that field only. Without the
	 * key the value is skipped rather than written to a field that may belong elsewhere.
	 */
	public function test_shared_field_name_goes_to_the_recorded_field(): void {
		$this->defs[] = array(
			'key'  => 'field_t46e_title2',
			'name' => 'subtitle',
			'type' => 'text',
		);
		$post         = self::factory()->post->create( array( 'post_name' => 't46e-shared' ) );
		$this->store->set( ObjectType::Post, $post, 'field_t46e_title2', 'Second' );
		$dir = get_temp_dir() . 'nfields-t46e-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$lister = static fn( string $t, int $after, int $limit ): array => 'post' === $t ? array_values( array_filter( ContentObjects::list( 'post', $after, max( $limit, 500 ) ), static fn( array $o ): bool => $o['id'] === $post ) ) : array();
		( new ContentExporter( $this->store, fn(): array => $this->defs, $lister ) )->export( $dir, array( 'post' ) );
		$line   = json_decode( trim( (string) file_get_contents( $dir . '/values-posts.ndjson' ) ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( array( 'subtitle' => 'field_t46e_title2' ), $line['keys'] );
		$this->store->delete( ObjectType::Post, $post, 'field_t46e_title2' );

		$this->importer()->import( $dir, array( 'post' ) );
		$this->assertSame( 'Second', $this->store->get( ObjectType::Post, $post, 'field_t46e_title2' ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $post, 'field_t46e_title' ) );

		$this->store->delete( ObjectType::Post, $post, 'field_t46e_title2' );
		unset( $line['keys'] );
		file_put_contents( $dir . '/values-posts.ndjson', ContentExporter::line( $line ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$report = $this->importer()->import( $dir, array( 'post' ) );
		$this->assertSame( array( 'subtitle' ), $report['skipped_fields'] );
		$this->assertNull( $this->store->get( ObjectType::Post, $post, 'field_t46e_title2' ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $post, 'field_t46e_title' ) );
	}

	/**
	 * Two old posts that resolve to one local post: the first keeps it, the second is reported and never overwrites.
	 */
	public function test_two_old_ids_for_one_local_object_are_reported(): void {
		$post = self::factory()->post->create( array( 'post_name' => 't46g2-same' ) );
		$dir  = get_temp_dir() . 'nfields-t46g2-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$dir . '/manifest.ndjson',
			ContentExporter::line(
				array(
					't'    => 'post',
					'id'   => 11,
					'slug' => 't46g2-same',
					'type' => 'post',
				)
			) . ContentExporter::line(
				array(
					't'    => 'post',
					'id'   => 12,
					'slug' => 't46g2-same',
					'type' => 'post',
				)
			)
		);
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$dir . '/values-posts.ndjson',
			ContentExporter::line(
				array(
					'id'     => 11,
					'values' => array( 'subtitle' => 'First' ),
				)
			) . ContentExporter::line(
				array(
					'id'     => 12,
					'values' => array( 'subtitle' => 'Second' ),
				)
			)
		);
		file_put_contents( $dir . '/manifest.json', (string) wp_json_encode( array( 'nfields_content_version' => ContentExporter::VERSION ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$report = $this->importer()->import( $dir, array( 'post' ) );
		$this->assertSame( 1, $report['matched']['post'] );
		$this->assertSame( 1, $report['unmatched']['post'] );
		$this->assertSame( 11, $report['unmatched_list'][0]['ambiguous'] );
		$this->assertSame( 'First', $this->store->get( ObjectType::Post, $post, 'field_t46e_title' ) );
	}

	/**
	 * A non-array Series value leaves the existing rows alone.
	 */
	public function test_non_array_series_value_keeps_rows(): void {
		$post = self::factory()->post->create( array( 'post_name' => 't46g2-series' ) );
		$this->store->setRows( ObjectType::Post, $post, 'field_t46e_rows', array( array( 'img' => 0 ) ) );
		$before = $this->store->getRows( ObjectType::Post, $post, 'field_t46e_rows' );
		$dir    = get_temp_dir() . 'nfields-t46g2-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$manifest = ContentExporter::line(
			array(
				't'    => 'post',
				'id'   => 21,
				'slug' => 't46g2-series',
				'type' => 'post',
			)
		);
		$values   = ContentExporter::line(
			array(
				'id'     => 21,
				'values' => array( 'blocks' => 'oops' ),
			)
		);
		file_put_contents( $dir . '/manifest.ndjson', $manifest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $dir . '/values-posts.ndjson', $values ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $dir . '/manifest.json', (string) wp_json_encode( array( 'nfields_content_version' => ContentExporter::VERSION ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$report = $this->importer()->import( $dir, array( 'post' ) );
		$this->assertSame( array( 'blocks' ), $report['skipped_fields'] );
		$this->assertSame( $before, $this->store->getRows( ObjectType::Post, $post, 'field_t46e_rows' ) );
	}

	/**
	 * Posts that share a slug: the GUID picks the right one; with no GUID match the first is used.
	 */
	public function test_resolver_uses_guid_to_pick_between_shared_slugs(): void {
		$a = self::factory()->post->create(
			array(
				'post_name' => 't46g2-dup',
				'guid'      => 'http://a.example/?p=1',
			)
		);
		$b = self::factory()->post->create(
			array(
				'post_name' => 't46g2-dup-2',
				'guid'      => 'http://b.example/?p=2',
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_name' => 't46g2-dup' ), array( 'ID' => $b ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$ref = array(
			'slug' => 't46g2-dup',
			'type' => 'post',
		);
		$this->assertSame( $b, ContentResolver::find( 'post', $ref + array( 'guid' => 'http://b.example/?p=2' ) ) );
		$this->assertSame( $a, ContentResolver::find( 'post', $ref + array( 'guid' => 'http://nowhere/' ) ) );
		$guid_only = array(
			'type' => 'post',
			'guid' => 'http://a.example/?p=1',
		);
		$this->assertSame( $a, ContentResolver::find( 'post', $guid_only ) );

		// A renamed post: its GUID matches a post with another slug, which wins over an unrelated post sharing the slug.
		$c = self::factory()->post->create(
			array(
				'post_name' => 't46g2-renamed',
				'guid'      => 'http://c.example/?p=3',
			)
		);
		$this->assertSame( $c, ContentResolver::find( 'post', $ref + array( 'guid' => 'http://c.example/?p=3' ) ) );
	}

	/**
	 * Unzip streams the known files and ignores anything else in the archive.
	 */
	public function test_unzip_extracts_known_files_only(): void {
		if ( ! class_exists( \ZipArchive::class ) ) {
			$this->markTestSkipped( 'ZipArchive is not available.' );
		}
		$zip = get_temp_dir() . 'nfields-t46g2-' . wp_generate_password( 8, false ) . '.zip';
		$a   = new \ZipArchive();
		$a->open( $zip, \ZipArchive::CREATE );
		$a->addFromString( 'manifest.json', '{"nfields_content_version":1}' );
		$a->addFromString( '../evil.php', 'x' );
		$a->close();
		$dir = get_temp_dir() . 'nfields-t46g2-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$this->assertTrue( ContentImporter::unzip( $zip, $dir ) );
		$this->assertSame( '{"nfields_content_version":1}', file_get_contents( $dir . '/manifest.json' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( array( 'manifest.json' ), array_values( array_diff( scandir( $dir ), array( '.', '..' ) ) ) );
	}

	/**
	 * One damaged file refuses the whole package and leaves none of it behind.
	 */
	public function test_unzip_leaves_nothing_of_a_damaged_package(): void {
		if ( ! class_exists( \ZipArchive::class ) ) {
			$this->markTestSkipped( 'ZipArchive is not available.' );
		}
		$zip = get_temp_dir() . 'nfields-unzip-' . wp_generate_password( 8, false ) . '.zip';
		$a   = new \ZipArchive();
		$a->open( $zip, \ZipArchive::CREATE );
		$a->addFromString( 'manifest.json', '{"nfields_content_version":1}' );
		$a->addFromString( 'schema.json', '{"collections":[]}' );
		$a->addFromString( 'values-posts.ndjson', '{}' );
		$a->close();
		// Make the archive's directory claim a longer schema.json than it holds.
		$bytes = (string) file_get_contents( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$entry = strrpos( $bytes, 'schema.json' ) - 46;
		$this->assertSame( "PK\x01\x02", substr( $bytes, $entry, 4 ) );
		file_put_contents( $zip, substr_replace( $bytes, pack( 'V', 900 ), $entry + 24, 4 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$dir = get_temp_dir() . 'nfields-unzip-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$this->assertFalse( ContentImporter::unzip( $zip, $dir ) );
		$this->assertSame( array(), array_values( array_diff( scandir( $dir ), array( '.', '..' ) ) ) );
		wp_delete_file( $zip );
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}

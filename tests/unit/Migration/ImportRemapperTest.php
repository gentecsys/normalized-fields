<?php
/**
 * Reference remapping after a WordPress import (WP 4.6a).
 *
 * @package NF
 */

use NFields\Migration\ImportRemapper;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Old-to-new post IDs recorded from the importer's hooks rewrite stored references.
 */
class ImportRemapperTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Service under test.
	 *
	 * @var ImportRemapper
	 */
	private ImportRemapper $remapper;

	/**
	 * Register fields and the service.
	 */
	public function set_up() {
		parent::set_up();
		NFields\Install\Schema::install();
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t46a%' ) );
		$fields->flush();
		$fields->register( 'field_t46a_img', 'hero', DataTable::Int );
		$fields->register( 'field_t46a_rel', 'related', DataTable::Int, true );
		$fields->register( 'field_t46a_url', 'link', DataTable::Str );
		$s = $fields->register( 'field_t46a_rows', 'blocks', DataTable::Rows );
		$fields->register( 'field_t46a_rows_img', 'pic', DataTable::Int, false, $s->id );
		$fields->register( 'field_t46a_rows_txt', 'text', DataTable::Str, false, $s->id );
		$this->store = new Store( $db, $fields );
		$defs        = array(
			array(
				'key'  => 'field_t46a_img',
				'name' => 'hero',
				'type' => 'image',
			),
			array(
				'key'  => 'field_t46a_rel',
				'name' => 'related',
				'type' => 'relationship',
			),
			array(
				'key'  => 'field_t46a_url',
				'name' => 'link',
				'type' => 'text',
			),
			array(
				'key'        => 'field_t46a_rows',
				'name'       => 'blocks',
				'type'       => 'repeater',
				'sub_fields' => array(
					array(
						'name' => 'pic',
						'type' => 'image',
					),
					array(
						'name' => 'text',
						'type' => 'text',
					),
				),
			),
		);
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		delete_option( ImportRemapper::UNRESOLVED_OPTION );
		delete_option( NFields\Install\Upgrader::NEEDS_RESYNC );
		$this->remapper = new ImportRemapper( $this->store, static fn(): array => $defs );
	}

	/**
	 * Feed the importer's hooks for one post: old ID, then the insert.
	 *
	 * @param int $old Old ID.
	 * @param int $created New ID.
	 */
	private function imported( int $old, int $created ): void {
		$this->remapper->onRawPost(
			array(
				'post_id'   => $old,
				'post_type' => 'post',
			)
		);
		$this->remapper->onInsert( $created, (object) array( 'post_type' => 'post' ), false );
		$this->remapper->onImported( $created, $old );
	}

	/**
	 * Feed the importer's hooks for one attachment: core fires add_attachment, not wp_insert_post.
	 *
	 * @param int $old Old ID.
	 * @param int $created New ID.
	 */
	private function attached( int $old, int $created ): void {
		$this->remapper->onRawPost(
			array(
				'post_id'   => $old,
				'post_type' => 'attachment',
			)
		);
		$this->remapper->onAttachment( $created );
	}

	/**
	 * Attachments are paired through add_attachment, so image, file and gallery values follow them.
	 */
	public function test_attachments_are_paired(): void {
		$this->remapper->reset();
		$this->attached( 50, 5050 );
		$this->imported( 51, 5051 );
		$this->store->set( ObjectType::Post, 5051, 'field_t46a_img', 50 );
		$this->remapper->onEnd();
		$this->assertSame( 5050, $this->store->get( ObjectType::Post, 5051, 'field_t46a_img' ) );
		$this->assertSame( 0, get_option( ImportRemapper::UNRESOLVED_OPTION )['unresolved_total'] );
	}

	/**
	 * A post the importer skips as already there is a target for references, but its own values are left alone.
	 */
	public function test_existing_posts_are_targets_only(): void {
		$existing = self::factory()->post->create();
		$this->remapper->reset();
		$raw = array(
			'post_id'   => 60,
			'post_type' => 'post',
		);
		$this->remapper->onRawPost( $raw );
		$this->assertSame( $existing, $this->remapper->onExisting( $existing, $raw ) );
		$this->imported( 61, 6061 );
		$this->store->set( ObjectType::Post, 6061, 'field_t46a_rel', array( 60, 61 ) );
		$this->store->set( ObjectType::Post, $existing, 'field_t46a_img', 61 );
		$this->remapper->onEnd();
		$this->assertSame( array( $existing, 6061 ), $this->store->get( ObjectType::Post, 6061, 'field_t46a_rel' ) );
		$this->assertSame( 61, $this->store->get( ObjectType::Post, $existing, 'field_t46a_img' ), 'Values of a skipped post are not rewritten.' );
	}

	/**
	 * The importer adds the file's postmeta to a post it skipped: NF field rows are dropped (the post keeps its values,
	 * which may hold new IDs equal to other posts' old IDs), rows of other plugins and of other posts pass.
	 */
	public function test_field_rows_readded_to_a_skipped_post_are_dropped(): void {
		$existing = self::factory()->post->create();
		$this->remapper->reset();
		$raw = array(
			'post_id'   => 70,
			'post_type' => 'post',
		);
		$this->remapper->onRawPost( $raw );
		$this->remapper->onExisting( $existing, $raw );
		$this->imported( 71, 7071 );
		foreach ( array( 'related', '_related', 'hero', 'blocks', 'blocks_0_pic', '_blocks_0_pic' ) as $key ) {
			$this->assertTrue( $this->remapper->onMetaAdd( null, $existing, $key ), $key . ' is dropped on a skipped post.' );
		}
		$this->assertNull( $this->remapper->onMetaAdd( null, $existing, 'seo_title' ), 'Other plugins\' rows pass.' );
		$this->assertNull( $this->remapper->onMetaAdd( null, $existing, 'hero_credit' ), 'A scalar field name is not a prefix.' );
		$this->assertNull( $this->remapper->onMetaAdd( null, 7071, 'related' ), 'Rows of created posts pass.' );
		$this->assertFalse( $this->remapper->onMetaAdd( false, $existing, 'related' ), 'An earlier short-circuit is kept.' );
		$this->remapper->onEnd();
		$this->assertNull( $this->remapper->onMetaAdd( null, $existing, 'related' ), 'Nothing is dropped after the import.' );
	}

	/**
	 * End to end through the meta API: a second import of the same file leaves a skipped post's values as they are,
	 * also where a new ID equals another post's old ID.
	 */
	public function test_second_import_keeps_values_of_skipped_posts(): void {
		add_filter( 'add_post_metadata', array( $this->remapper, 'onMetaAdd' ), 1, 3 );
		$existing = self::factory()->post->create();
		$this->store->set( ObjectType::Post, $existing, 'field_t46a_rel', array( 71 ) );
		$this->remapper->reset();
		$raw = array(
			'post_id'   => 70,
			'post_type' => 'post',
		);
		$this->remapper->onRawPost( $raw );
		$this->remapper->onExisting( $existing, $raw );
		$this->imported( 71, 7071 );
		add_post_meta( $existing, 'related', array( '70', '71' ) );
		add_post_meta( $existing, '_related', 'field_t46a_rel' );
		$this->remapper->onEnd();
		remove_filter( 'add_post_metadata', array( $this->remapper, 'onMetaAdd' ), 1 );
		$this->assertSame( array( 71 ), $this->store->get( ObjectType::Post, $existing, 'field_t46a_rel' ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test asserts nothing reached core meta.
		$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('related', '_related')", $existing ) );
		$this->assertSame( 0, $rows, 'Nothing reached wp_postmeta either.' );
	}

	/**
	 * A post another plugin inserts while the importer works is not mistaken for the imported one.
	 */
	public function test_stray_inserts_are_not_paired(): void {
		$this->remapper->reset();
		$this->remapper->onRawPost(
			array(
				'post_id'   => 70,
				'post_type' => 'post',
			)
		);
		$this->remapper->onInsert( 7000, (object) array( 'post_type' => 'page' ), false ); // Other type: ignored.
		$this->remapper->onInsert( 7001, (object) array( 'post_type' => 'post' ), false ); // Same type, nested: paired first.
		$this->remapper->onInsert( 7002, (object) array( 'post_type' => 'post' ), false );
		$this->remapper->onImported( 7002, 70 ); // The importer's own pairing wins.
		$this->imported( 71, 7071 );
		$this->store->set( ObjectType::Post, 7071, 'field_t46a_img', 70 );
		$this->store->set( ObjectType::Post, 7001, 'field_t46a_img', 71 );
		$this->remapper->onEnd();
		$this->assertSame( 7002, $this->store->get( ObjectType::Post, 7071, 'field_t46a_img' ) );
		$this->assertSame( 71, $this->store->get( ObjectType::Post, 7001, 'field_t46a_img' ), 'The stray post keeps its values.' );
	}

	/**
	 * A post with no stored value (null) is passed over; the miss list starts empty for every value.
	 */
	public function test_empty_values_do_not_break_the_remap(): void {
		$this->remapper->reset();
		$this->imported( 80, 8080 );
		$this->imported( 81, 8081 );
		$this->store->set( ObjectType::Post, 8081, 'field_t46a_img', 80 );
		$this->remapper->onEnd();
		$this->assertSame( 8080, $this->store->get( ObjectType::Post, 8081, 'field_t46a_img' ) );
		$this->assertNull( ImportRemapper::mapValue( null, array(), $undefined ) );
		$this->assertSame( array(), $undefined );
	}

	/**
	 * Single IDs, lists and Series sub-fields are rewritten; unknown IDs are kept and listed.
	 */
	public function test_references_are_rewritten_and_misses_listed(): void {
		$this->remapper->reset();
		$this->imported( 10, 1010 );
		$this->imported( 11, 1011 );
		$this->imported( 12, 1012 );
		$this->store->set( ObjectType::Post, 1010, 'field_t46a_img', 11 );
		$this->store->set( ObjectType::Post, 1010, 'field_t46a_rel', array( 12, 11, 99 ) );
		$this->store->set( ObjectType::Post, 1010, 'field_t46a_url', '12' );
		$this->store->setRows(
			ObjectType::Post,
			1011,
			'field_t46a_rows',
			array(
				array(
					'pic'  => 12,
					'text' => '10',
				),
				array(
					'pic'  => 77,
					'text' => 'x',
				),
			)
		);

		$this->remapper->onEnd();

		$this->assertSame( 1011, $this->store->get( ObjectType::Post, 1010, 'field_t46a_img' ) );
		$this->assertSame( array( 1012, 1011, 99 ), $this->store->get( ObjectType::Post, 1010, 'field_t46a_rel' ) );
		$this->assertSame( '12', $this->store->get( ObjectType::Post, 1010, 'field_t46a_url' ), 'Text fields are never touched.' );
		$rows = $this->store->getRows( ObjectType::Post, 1011, 'field_t46a_rows' );
		$this->assertSame( 1012, $rows[0]['pic'] );
		$this->assertSame( '10', $rows[0]['text'] );
		$this->assertSame( 77, $rows[1]['pic'] );

		$report = get_option( ImportRemapper::UNRESOLVED_OPTION );
		$this->assertSame( 2, $report['unresolved_total'] );
		$this->assertContains( 99, array_column( $report['unresolved'], 'old' ) );
		$this->assertContains( 'blocks.pic', array_column( $report['unresolved'], 'field' ) );
	}

	/**
	 * The map is cleared at the end, so a later import starts clean and nothing is remapped twice.
	 */
	public function test_map_is_cleared_after_the_import(): void {
		$this->remapper->reset();
		$this->imported( 20, 2020 );
		$this->imported( 21, 2021 );
		$this->store->set( ObjectType::Post, 2020, 'field_t46a_img', 21 );
		$this->remapper->onEnd();
		$this->assertSame( 2021, $this->store->get( ObjectType::Post, 2020, 'field_t46a_img' ) );
		$this->remapper->onEnd();
		$this->assertSame( 2021, $this->store->get( ObjectType::Post, 2020, 'field_t46a_img' ) );
	}

	/**
	 * Updates and revisions are not paired with an old ID.
	 */
	public function test_updates_and_revisions_are_ignored(): void {
		$this->remapper->reset();
		$this->remapper->onRawPost( array( 'post_id' => 30 ) );
		$this->remapper->onInsert( 3030, (object) array( 'post_type' => 'revision' ), false );
		$this->remapper->onInsert( 3031, (object) array( 'post_type' => 'post' ), true );
		$this->remapper->onInsert( 3032, (object) array( 'post_type' => 'post' ), false );
		$this->store->set( ObjectType::Post, 3032, 'field_t46a_img', 30 );
		$this->remapper->onEnd();
		$this->assertSame( 3032, $this->store->get( ObjectType::Post, 3032, 'field_t46a_img' ) );
	}

	/**
	 * Value mapping keeps the stored shape and leaves non-numeric entries alone.
	 */
	public function test_map_value_keeps_shape(): void {
		$map = array(
			5 => 50,
			6 => 60,
		);
		$this->assertSame( 50, ImportRemapper::mapValue( 5, $map ) );
		$this->assertSame( '60', ImportRemapper::mapValue( '6', $map ) );
		$miss = array();
		$this->assertSame( array( 50, 'https://x.test/', 0, 8 ), ImportRemapper::mapValue( array( 5, 'https://x.test/', 0, 8 ), $map, $miss ) );
		$this->assertSame( array( 8 ), $miss );
		$this->assertNull( ImportRemapper::mapValue( null, $map ) );
	}

	/**
	 * Chained IDs (old 5 to new 6, old 6 to new 7) are rewritten once, not twice.
	 */
	public function test_chained_ids_are_remapped_once(): void {
		$this->remapper->reset();
		$this->imported( 5, 6 );
		$this->imported( 6, 7 );
		$this->store->set( ObjectType::Post, 7, 'field_t46a_img', 5 );
		$this->remapper->onEnd();
		$this->assertSame( 6, $this->store->get( ObjectType::Post, 7, 'field_t46a_img' ) );
	}

	/**
	 * While the schema is behind nothing is written, a re-copy is requested and the action fires.
	 */
	public function test_skipped_while_schema_is_behind(): void {
		update_option( NFields\Install\Upgrader::OPTION, '0', false );
		$fired = 0;
		add_action(
			'nfields/import/schema_behind',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$this->remapper->reset();
		$this->imported( 40, 4040 );
		$this->remapper->onEnd();
		$this->assertSame( 1, $fired );
		$this->assertFalse( get_option( ImportRemapper::UNRESOLVED_OPTION ) );
		$this->assertNotFalse( get_option( NFields\Install\Upgrader::NEEDS_RESYNC ) );
	}

	/**
	 * Group sub-fields and internal links are rewritten through the store, as top-level references are.
	 */
	public function test_group_and_link_references_are_rewritten(): void {
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t418b%' ) );
		$fields->flush();
		$group = $fields->register( 'field_t418b_hero', 'hero_box', DataTable::None );
		$fields->register( 'field_t418b_hero_img', 'image', DataTable::Int, false, $group->id );
		$fields->register( 'field_t418b_hero_txt', 'caption', DataTable::Str, false, $group->id );
		$link = $fields->register( 'field_t418b_cta', 'cta', DataTable::None );
		foreach ( array( 'url', 'title', 'target', 'type' ) as $part ) {
			$fields->register( 'field_t418b_cta_' . $part, $part, DataTable::Str, false, $link->id );
		}
		$fields->register( 'field_t418b_cta_post_id', 'post_id', DataTable::Int, false, $link->id );
		$store    = new Store( $db, $fields );
		$defs     = array(
			array(
				'key'        => 'field_t418b_hero',
				'name'       => 'hero_box',
				'type'       => 'group',
				'sub_fields' => array(
					array(
						'name' => 'image',
						'type' => 'image',
					),
					array(
						'name' => 'caption',
						'type' => 'text',
					),
				),
			),
			array(
				'key'  => 'field_t418b_cta',
				'name' => 'cta',
				'type' => 'link',
			),
		);
		$remapper = new ImportRemapper( $store, static fn(): array => $defs );
		$remapper->reset();
		foreach ( array(
			20 => 1020,
			21 => 1021,
		) as $old => $created ) {
			$remapper->onRawPost(
				array(
					'post_id'   => $old,
					'post_type' => 'post',
				)
			);
			$remapper->onInsert( $created, (object) array( 'post_type' => 'post' ), false );
			$remapper->onImported( $created, $old );
		}
		$store->set(
			ObjectType::Post,
			1020,
			'field_t418b_hero',
			array(
				'image'   => 21,
				'caption' => '21',
			)
		);
		$store->set(
			ObjectType::Post,
			1020,
			'field_t418b_cta',
			array(
				'url'     => 'https://old.example/b',
				'title'   => 'B',
				'target'  => '',
				'type'    => 'internal',
				'post_id' => 21,
			)
		);
		$store->set(
			ObjectType::Post,
			1021,
			'field_t418b_cta',
			array(
				'url'     => 'https://old.example/gone',
				'title'   => 'Gone',
				'target'  => '',
				'type'    => 'internal',
				'post_id' => 66,
			)
		);

		$remapper->onEnd();

		$hero = $store->get( ObjectType::Post, 1020, 'field_t418b_hero' );
		$this->assertSame( 1021, $hero['image'] );
		$this->assertSame( '21', $hero['caption'] );
		$this->assertSame( 1021, $store->get( ObjectType::Post, 1020, 'field_t418b_cta' )['post_id'] );
		$this->assertSame( 66, $store->get( ObjectType::Post, 1021, 'field_t418b_cta' )['post_id'] );
		$report = get_option( ImportRemapper::UNRESOLVED_OPTION );
		$this->assertContains( 66, array_column( $report['unresolved'], 'old' ) );
		$this->assertContains( 'cta', array_column( $report['unresolved'], 'field' ) );
	}

	/**
	 * Term and user values follow the importer's own mapping tables; an unmapped user or term is listed, not kept silently.
	 */
	public function test_term_and_user_references_use_the_importer_maps(): void {
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t46b%' ) );
		$fields->flush();
		$fields->register( 'field_t46b_tax', 'topics', DataTable::Int, true );
		$fields->register( 'field_t46b_usr', 'editor', DataTable::Int );
		$store = new Store( $db, $fields );
		$defs  = array(
			array(
				'key'  => 'field_t46b_tax',
				'name' => 'topics',
				'type' => 'taxonomy',
			),
			array(
				'key'  => 'field_t46b_usr',
				'name' => 'editor',
				'type' => 'user',
			),
		);
		$remap = new ImportRemapper( $store, static fn(): array => $defs );
		add_action( 'import_start', array( $remap, 'start' ) );
		add_action( 'import_end', array( $remap, 'onEnd' ) );

		$importer = new class( $remap ) {
			/**
			 * Term map.
			 *
			 * @var array<int,int>
			 */
			public array $processed_terms = array(
				5 => 105,
				6 => 106,
			);

			/**
			 * Author map.
			 *
			 * @var array<int,int>
			 */
			public array $processed_authors = array( 2 => 12 );

			/**
			 * Constructor.
			 *
			 * @param ImportRemapper $remap Service.
			 */
			public function __construct( private ImportRemapper $remap ) {}

			/**
			 * Fire the start as the importer's import_start does.
			 */
			public function begin(): void {
				do_action( 'import_start' );
			}
		};
		$importer->begin();
		$remap->onRawPost(
			array(
				'post_id'   => 20,
				'post_type' => 'post',
			)
		);
		$remap->onInsert( 2020, (object) array( 'post_type' => 'post' ), false );
		$remap->onImported( 2020, 20 );
		$store->set( ObjectType::Post, 2020, 'field_t46b_tax', array( 5, 6, 9 ) );
		$store->set( ObjectType::Post, 2020, 'field_t46b_usr', 3 );
		$remap->onRawPost(
			array(
				'post_id'   => 21,
				'post_type' => 'post',
			)
		);
		$remap->onInsert( 2021, (object) array( 'post_type' => 'post' ), false );
		$remap->onImported( 2021, 21 );
		$store->set( ObjectType::Post, 2021, 'field_t46b_usr', 2 );

		do_action( 'import_end' );
		remove_action( 'import_start', array( $remap, 'start' ) );
		remove_action( 'import_end', array( $remap, 'onEnd' ) );
		$this->assertSame( 12, $store->get( ObjectType::Post, 2021, 'field_t46b_usr' ), 'A mapped user is rewritten.' );

		$this->assertSame( array( 105, 106, 9 ), $store->get( ObjectType::Post, 2020, 'field_t46b_tax' ) );
		$this->assertSame( 3, $store->get( ObjectType::Post, 2020, 'field_t46b_usr' ), 'An unmapped user stays as stored.' );
		$report = get_option( ImportRemapper::UNRESOLVED_OPTION );
		$this->assertSame( 2, $report['unresolved_total'] );
		$this->assertEqualsCanonicalizing( array( 9, 3 ), array_column( $report['unresolved'], 'old' ) );
		$this->assertEqualsCanonicalizing( array( 'topics', 'editor' ), array_column( $report['unresolved'], 'field' ) );
	}

	/**
	 * With no importer known, term and user values are left alone.
	 */
	public function test_term_and_user_values_untouched_without_an_importer(): void {
		$this->remapper->reset();
		$this->imported( 30, 3030 );
		$this->remapper->onEnd();
		$report = get_option( ImportRemapper::UNRESOLVED_OPTION );
		$this->assertSame( 0, $report['unresolved_total'] );
	}
}

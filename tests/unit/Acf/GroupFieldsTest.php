<?php
/**
 * Group fields and taxonomy term sync in the standalone ACF API (WP 3.6e2).
 *
 * @package NF
 */

use NFields\Acf\FieldNames;
use NFields\Acf\LocalRegistry;
use NFields\Acf\Reader;
use NFields\Acf\TaxonomyTerms;
use NFields\Acf\Writer;
use NFields\Loading\FieldLoader;
use NFields\Loading\Primer;
use NFields\Loading\ResultSetRegistry;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

/**
 * Reads and writes of a group and its sub-fields, and `load_terms` / `save_terms`.
 */
class GroupFieldsTest extends WP_UnitTestCase {

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private Store $store;

	/**
	 * Reader.
	 *
	 * @var Reader
	 */
	private Reader $reader;

	/**
	 * Writer.
	 *
	 * @var Writer
	 */
	private Writer $writer;

	/**
	 * Install tables and register a group with a nested group, plus a taxonomy field.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db     = nfields_db();
		$fields = new FieldMap( $db );
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field_t36e2%' ) );
		$fields->flush();
		$hero  = $fields->register( 'field_t36e2_hero', 't36e2_hero', DataTable::None );
		$inner = $fields->register( 'field_t36e2_cta', 'cta', DataTable::None, false, $hero->id );
		$fields->register( 'field_t36e2_title', 'title', DataTable::Str, false, $hero->id );
		$fields->register( 'field_t36e2_count', 'count', DataTable::Int, false, $hero->id );
		$fields->register( 'field_t36e2_label', 'label', DataTable::Str, false, $inner->id );
		$fields->register( 'field_t36e2_cats', 't36e2_cats', DataTable::Int, true );
		$sel = $fields->register( 'field_t36e2_sel', 't36e2_sel', DataTable::None );
		$fields->register( 'field_t36e2_selterm', 'term', DataTable::Int, false, $sel->id );
		$this->store = new Store( $db, $fields );
		$local       = new LocalRegistry();
		$local->addGroup(
			array(
				'key'    => 'group_t36e2',
				'title'  => 'T36e2',
				'fields' => array(
					array(
						'key'        => 'field_t36e2_hero',
						'name'       => 't36e2_hero',
						'type'       => 'group',
						'sub_fields' => array(
							array(
								'key'  => 'field_t36e2_title',
								'name' => 'title',
								'type' => 'text',
							),
							array(
								'key'  => 'field_t36e2_count',
								'name' => 'count',
								'type' => 'number',
							),
							array(
								'key'        => 'field_t36e2_cta',
								'name'       => 'cta',
								'type'       => 'group',
								'sub_fields' => array(
									array(
										'key'  => 'field_t36e2_label',
										'name' => 'label',
										'type' => 'text',
									),
								),
							),
						),
					),
					array(
						'key'        => 'field_t36e2_sel',
						'name'       => 't36e2_sel',
						'type'       => 'group',
						'sub_fields' => array(
							array(
								'key'        => 'field_t36e2_selterm',
								'name'       => 'term',
								'type'       => 'taxonomy',
								'taxonomy'   => 'category',
								'field_type' => 'select',
							),
						),
					),
					array(
						'key'        => 'field_t36e2_cats',
						'name'       => 't36e2_cats',
						'type'       => 'taxonomy',
						'taxonomy'   => 'category',
						'field_type' => 'checkbox',
						'load_terms' => 1,
						'save_terms' => 1,
					),
				),
			)
		);
		$names  = new FieldNames( $db, $fields );
		$loader = new FieldLoader( $this->store, new ResultSetRegistry(), new Primer() );
		$loader->register(); // Store writes drop loaded values, as in the plugin.
		$this->reader = new Reader(
			$this->store,
			$loader,
			$names,
			fn( string $key ) => $local->field( $key )
		);
		$this->writer = new Writer( $this->store, $this->reader, $names );
		( new TaxonomyTerms() )->register();
	}

	/**
	 * Remove this test's filters.
	 */
	public function tear_down() {
		remove_all_filters( 'acf/load_value/type=taxonomy' );
		remove_all_filters( 'acf/update_value/type=taxonomy' );
		parent::tear_down();
	}

	/**
	 * A group saved through update_field() reads back as ACF's array, and its children by `group_sub` name.
	 *
	 * @return void
	 */
	public function test_group_round_trip(): void {
		$id = self::factory()->post->create();
		$this->assertTrue(
			$this->writer->updateField(
				'field_t36e2_hero',
				array(
					'title' => 'Welcome',
					'count' => '3',
					'cta'   => array( 'label' => 'Go' ),
				),
				$id
			)
		);
		$this->reader->flush();
		$this->assertSame(
			array(
				'title' => 'Welcome',
				'count' => '3',
				'cta'   => array( 'label' => 'Go' ),
			),
			$this->reader->getField( 't36e2_hero', $id )
		);
		$this->assertSame( 'Welcome', $this->reader->getField( 't36e2_hero_title', $id ) );
		$this->assertSame( 'Go', $this->reader->getField( 't36e2_hero_cta_label', $id ) );
		$this->assertArrayHasKey( 't36e2_hero', (array) $this->reader->getFields( $id ) );
		$object = $this->reader->getFieldObject( 't36e2_hero', $id );
		$this->assertSame( 'Welcome', $object['value']['title'] );
	}

	/**
	 * Writing one child by `group_sub` name keeps the others; deleting the group clears them all.
	 *
	 * @return void
	 */
	public function test_child_write_and_delete(): void {
		$id = self::factory()->post->create();
		$this->writer->updateField( 'field_t36e2_hero', array( 'title' => 'A' ), $id );
		$this->assertTrue( $this->writer->updateField( 't36e2_hero_count', 7, $id ) );
		$this->reader->flush();
		$value = $this->reader->getField( 't36e2_hero', $id );
		$this->assertSame( 'A', $value['title'] );
		$this->assertSame( '7', $value['count'] );
		$this->writer->deleteField( 't36e2_hero', $id );
		$this->reader->flush();
		$this->assertEmpty( $this->reader->getField( 't36e2_hero', $id ) );
		$this->assertNull( $this->store->get( ObjectType::Post, $id, 'field_t36e2_title' ) );
	}

	/**
	 * Saving some sub-fields of a group keeps the ones the value leaves out.
	 *
	 * @return void
	 */
	public function test_partial_group_write_keeps_other_children(): void {
		$id = self::factory()->post->create();
		$this->writer->updateField(
			'field_t36e2_hero',
			array(
				'title' => 'A',
				'count' => 2,
			),
			$id
		);
		$this->writer->updateField( 'field_t36e2_hero', array( 'title' => 'B' ), $id );
		$this->reader->flush();
		$value = $this->reader->getField( 't36e2_hero', $id );
		$this->assertSame( 'B', $value['title'] );
		$this->assertSame( '2', $value['count'] );
	}

	/**
	 * A group with nothing stored is empty and has no meta entry.
	 *
	 * @return void
	 */
	public function test_empty_group(): void {
		$id = self::factory()->post->create();
		$this->assertEmpty( $this->reader->getField( 't36e2_hero', $id ) );
		$this->assertArrayNotHasKey( 't36e2_hero', $this->reader->meta( $id ) );
	}

	/**
	 * `save_terms` sets the post's terms; `load_terms` reads them back, whatever the stored value says.
	 *
	 * @return void
	 */
	public function test_taxonomy_terms(): void {
		$id = self::factory()->post->create();
		$a  = self::factory()->category->create();
		$b  = self::factory()->category->create();
		$this->writer->updateField( 'field_t36e2_cats', array( $a, $b ), $id );
		$this->assertEqualSets( array( $a, $b ), wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) ) );
		wp_set_object_terms( $id, array( $b ), 'category' );
		$this->reader->flush();
		$this->assertEquals( array( $b ), $this->reader->getField( 't36e2_cats', $id, false ) );
		$this->writer->updateField( 'field_t36e2_cats', '', $id );
		$this->assertSame( array(), wp_get_object_terms( $id, 'category', array( 'fields' => 'ids' ) ) );
	}

	/**
	 * A taxonomy select child of a Group reads raw as a scalar int, as ACF does for a single term.
	 *
	 * @return void
	 */
	public function test_group_taxonomy_select_child_raw_is_scalar(): void {
		$id   = self::factory()->post->create();
		$term = self::factory()->category->create();
		$this->writer->updateField( 'field_t36e2_sel', array( 'term' => $term ), $id );
		$this->reader->flush();
		$raw = $this->reader->getField( 't36e2_sel', $id, false );
		$this->assertIsArray( $raw );
		$this->assertSame( $term, $raw['field_t36e2_selterm'] ?? null );
		$this->assertSame( $term, $this->reader->getField( 't36e2_sel_term', $id, false ) );
	}
}

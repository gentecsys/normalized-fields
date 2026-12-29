<?php
/**
 * Tests for post types and taxonomies kept in the definitions table.
 *
 * @package NF
 */

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionReader;
use NFields\Install\Upgrader;
use NFields\PostTypes\PostTypeRegistry;
use NFields\PostTypes\PostTypeValidator;
use NFields\Taxonomies\TaxonomyRegistry;

/**
 * Registries on the definitions table.
 */
class DefinitionReaderTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Names of options written during a test.
	 *
	 * @var string[]
	 */
	private array $written = array();

	/**
	 * Empty table, no legacy options.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		foreach ( array( 'nfields_post_types', 'nfields_post_types_compiled', 'nfields_taxonomies', 'nfields_taxonomies_compiled' ) as $name ) {
			delete_option( $name );
		}
		$this->written = array();
		$log           = function ( $name ): void {
			$this->written[] = (string) $name;
		};
		add_action( 'added_option', $log );
		add_action( 'updated_option', $log );
	}

	/**
	 * Leave the cache flag and the schema as they were.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		wp_using_ext_object_cache( false );
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		DefinitionReader::forget();
		parent::tear_down();
	}

	/**
	 * Raw input for a save.
	 *
	 * @param string              $key      Key.
	 * @param string              $singular Singular label.
	 * @param string              $plural   Plural label.
	 * @param array<string,mixed> $extra    More fields.
	 * @return array<string,mixed>
	 */
	private function input( string $key, string $singular, string $plural, array $extra = array() ): array {
		return array(
			'key'      => $key,
			'singular' => $singular,
			'plural'   => $plural,
		) + $extra;
	}

	/**
	 * Saving a post type or a taxonomy writes the table and no definition option.
	 */
	public function test_save_writes_no_definition_option(): void {
		$types = new PostTypeRegistry();
		$this->assertIsArray( $types->save( $this->input( 'nfdr_book', 'Book', 'Books' ) ) );
		$taxes = new TaxonomyRegistry();
		$this->assertIsArray( $taxes->save( $this->input( 'nfdr_genre', 'Genre', 'Genres', array( 'object_types' => array( 'post' ) ) ) ) );
		$names = array_intersect( $this->written, array( 'nfields_post_types', 'nfields_post_types_compiled', 'nfields_taxonomies', 'nfields_taxonomies_compiled' ) );
		$this->assertSame( array(), array_values( $names ) );
		$rows = nfields_db()->select( 'SELECT def_key FROM ' . nfields_db()->table( 'nfields_definitions' ) . ' WHERE kind = ?', array( 'post_type' ) );
		$this->assertSame( 'nfdr_book', $rows[0]['def_key'] );
		$this->assertArrayHasKey( 'nfdr_book', PostTypeRegistry::compiled() );
		$this->assertArrayHasKey( 'nfdr_genre', TaxonomyRegistry::compiled() );
		$this->assertTrue( $types->delete( 'nfdr_book' ) );
		$this->assertArrayNotHasKey( 'nfdr_book', PostTypeRegistry::compiled() );
	}

	/**
	 * With a persistent object cache a save is visible to the next read.
	 */
	public function test_cache_is_cleared_on_save(): void {
		wp_using_ext_object_cache( true );
		$types = new PostTypeRegistry();
		$types->save( $this->input( 'nfdr_one', 'One', 'Ones' ) );
		$this->assertArrayHasKey( 'nfdr_one', PostTypeRegistry::compiled() );
		$types->save( $this->input( 'nfdr_two', 'Two', 'Twos' ) );
		$this->assertSame( array( 'nfdr_one', 'nfdr_two' ), array_keys( PostTypeRegistry::compiled() ) );
		$types->save( array( 'active' => false ), 'nfdr_one' );
		$this->assertSame( array( 'nfdr_two' ), array_keys( PostTypeRegistry::compiled() ) );
	}

	/**
	 * A second read in one request issues no query for the definitions.
	 */
	public function test_active_is_read_once_per_request(): void {
		( new PostTypeRegistry() )->save( $this->input( 'nfdr_once', 'Once', 'Onces' ) );
		DefinitionReader::forget();
		DefinitionReader::active( DefinitionKind::PostType );
		global $wpdb;
		$before = $wpdb->num_queries;
		PostTypeRegistry::compiled();
		TaxonomyRegistry::compiled();
		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * Definitions an earlier version kept in options are read until the first save, which moves them.
	 */
	public function test_legacy_options_are_read_and_moved(): void {
		$def = array(
			'key'      => 'nfdr_old',
			'singular' => 'Old',
			'plural'   => 'Olds',
			'active'   => true,
		) + PostTypeValidator::defaults();
		update_option( 'nfields_post_types', array( 'nfdr_old' => $def ), false );
		update_option( 'nfields_post_types_compiled', array( 'nfdr_old' => PostTypeRegistry::args( $def ) ), true );
		DefinitionReader::forget();
		$this->assertSame( array( 'nfdr_old' ), array_keys( ( new PostTypeRegistry() )->all() ) );
		$this->assertSame( array( 'nfdr_old' ), array_keys( PostTypeRegistry::compiled() ) );

		( new PostTypeRegistry() )->save( $this->input( 'nfdr_new', 'New', 'News' ) );
		DefinitionReader::forget();
		$this->assertFalse( get_option( 'nfields_post_types' ) );
		$this->assertFalse( get_option( 'nfields_post_types_compiled' ) );
		$this->assertSame( array( 'nfdr_new', 'nfdr_old' ), array_keys( ( new PostTypeRegistry() )->all() ) );
	}

	/**
	 * While the schema is behind a save fails with an error and changes nothing.
	 */
	public function test_save_fails_cleanly_when_schema_is_behind(): void {
		update_option( Upgrader::OPTION, 0 );
		$result = ( new PostTypeRegistry() )->save( $this->input( 'nfdr_late', 'Late', 'Lates' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'nfields_definitions_unavailable', $result->get_error_code() );
		$result = ( new TaxonomyRegistry() )->save( $this->input( 'nfdr_late', 'Late', 'Lates', array( 'object_types' => array( 'post' ) ) ) );
		$this->assertWPError( $result );
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		DefinitionReader::forget();
		$this->assertSame( array(), ( new PostTypeRegistry() )->all() );
	}

	/**
	 * Collections and options pages are saved to the table and no option is written.
	 */
	public function test_collections_and_options_pages_save_to_the_table(): void {
		delete_option( 'nfields_collections' );
		delete_option( 'nfields_options_pages' );
		$this->written = array();
		( new \NFields\Collections\CollectionRepository() )->save(
			array(
				'key'    => 'group_x',
				'title'  => 'X',
				'fields' => array(
					array(
						'key'  => 'field_x',
						'name' => 'x',
						'type' => 'text',
					),
				),
			)
		);
		( new \NFields\Admin\OptionsPageRegistry() )->save( array( 'title' => 'Site Settings' ) );
		$this->assertArrayHasKey( 'group_x', DefinitionReader::all( DefinitionKind::Collection ) );
		$this->assertSame( 'text', ( new \NFields\Collections\CollectionRepository() )->get( 'group_x' )['fields'][0]['type'] );
		$this->assertArrayHasKey( 'site-settings', DefinitionReader::all( DefinitionKind::OptionsPage ) );
		$this->assertNotContains( 'nfields_collections', $this->written );
		$this->assertNotContains( 'nfields_options_pages', $this->written );
	}

	/**
	 * Collections an earlier version kept in the option are read, then moved by the first save; the option goes.
	 */
	public function test_legacy_collection_option_is_read_then_moved(): void {
		update_option(
			'nfields_collections',
			array(
				'group_old' => array(
					'key'    => 'group_old',
					'title'  => 'Old',
					'fields' => array(),
				),
			),
			false
		);
		DefinitionReader::forget();
		$repo = new \NFields\Collections\CollectionRepository();
		$this->assertNotNull( $repo->get( 'group_old' ) );
		$repo->save(
			array(
				'key'    => 'group_new',
				'title'  => 'New',
				'fields' => array(),
			)
		);
		$this->assertFalse( get_option( 'nfields_collections' ) );
		$this->assertSame( array( 'group_new', 'group_old' ), array_keys( $repo->all() ) );
		$this->assertTrue( DefinitionReader::all( DefinitionKind::Collection )['group_old']['active'] );
		$this->assertTrue( $repo->delete( 'group_old' ) );
		$this->assertNull( $repo->get( 'group_old' ) );
	}

	/**
	 * With the schema behind, saving a collection or an options page reports failure instead of success.
	 */
	public function test_saves_fail_when_the_schema_is_behind(): void {
		update_option( Upgrader::OPTION, 1 );
		$saved = ( new \NFields\Collections\CollectionRepository() )->save(
			array(
				'key'    => 'group_z',
				'title'  => 'Z',
				'fields' => array(),
			)
		);
		$this->assertFalse( $saved );
		$page = ( new \NFields\Admin\OptionsPageRegistry() )->save( array( 'title' => 'Blocked' ) );
		$this->assertWPError( $page );
		$this->assertSame( 'nfields_definitions_unavailable', $page->get_error_code() );
	}

	/**
	 * A save of one definition leaves a row another request added after this request read the set.
	 */
	public function test_put_keeps_row_added_behind_the_cache(): void {
		$kind = DefinitionKind::PostType;
		$this->assertTrue( DefinitionReader::put( $kind, 'a', array( 'label' => 'A' ) ) );
		DefinitionReader::all( $kind ); // Warm the request cache.
		( new \NFields\Definitions\DefinitionStore( nfields_db() ) )->put( $kind, 'b', array( 'label' => 'B' ) );
		$this->assertTrue( DefinitionReader::put( $kind, 'c', array( 'label' => 'C' ) ) );
		DefinitionReader::forget();
		$this->assertSame( array( 'a', 'b', 'c' ), array_keys( DefinitionReader::all( $kind ) ) );
	}

	/**
	 * A removal deletes only its own row.
	 */
	public function test_remove_keeps_row_added_behind_the_cache(): void {
		$kind = DefinitionKind::PostType;
		DefinitionReader::put( $kind, 'a', array( 'label' => 'A' ) );
		DefinitionReader::put( $kind, 'c', array( 'label' => 'C' ) );
		DefinitionReader::all( $kind );
		( new \NFields\Definitions\DefinitionStore( nfields_db() ) )->put( $kind, 'b', array( 'label' => 'B' ) );
		$this->assertTrue( DefinitionReader::remove( $kind, 'a' ) );
		DefinitionReader::forget();
		$this->assertSame( array( 'b', 'c' ), array_keys( DefinitionReader::all( $kind ) ) );
	}

	/**
	 * Post types, taxonomies and options pages: create, rename and delete leave a row added behind the cache, and
	 * listeners get it too.
	 */
	public function test_registries_keep_rows_added_behind_the_cache(): void {
		$store = new \NFields\Definitions\DefinitionStore( nfields_db() );
		$types = new PostTypeRegistry();
		$taxes = new TaxonomyRegistry();
		$pages = new \NFields\Admin\OptionsPageRegistry();
		$types->save( $this->input( 'nfdr_one', 'One', 'Ones' ) );
		$taxes->save( $this->input( 'nfdr_tax', 'Tax', 'Taxes', array( 'object_types' => array( 'post' ) ) ) );
		$pages->save( array( 'title' => 'Parent page' ) );
		$pages->save(
			array(
				'title'  => 'Child page',
				'parent' => 'parent-page',
			)
		);
		$seen = array();
		foreach ( array( 'post_types', 'taxonomies', 'options_pages' ) as $name ) {
			add_action(
				"nfields/$name/saved",
				static function ( array $stored ) use ( &$seen, $name ): void {
					$seen[ $name ] = array_map( 'strval', array_keys( $stored ) );
				}
			);
		}
		$other = function ( string $n ) use ( $types, $taxes, $pages, $store ): void {
			$types->all();
			$taxes->all();
			$pages->stored();
			$store->put( DefinitionKind::PostType, "nfdr_p$n", array( 'key' => "nfdr_p$n" ) + $this->input( '', 'P', 'Ps' ) );
			$store->put( DefinitionKind::Taxonomy, "nfdr_t$n", array( 'key' => "nfdr_t$n" ) + $this->input( '', 'T', 'Ts' ) );
			$store->put( DefinitionKind::OptionsPage, "other-$n", array( 'title' => "Other $n" ) );
		};

		$other( '1' );
		$this->assertIsArray( $types->save( $this->input( 'nfdr_two', 'Two', 'Twos' ) ) );
		$this->assertIsArray( $taxes->save( $this->input( 'nfdr_tax2', 'Tax2', 'Taxes2', array( 'object_types' => array( 'post' ) ) ) ) );
		$this->assertIsArray( $pages->save( array( 'title' => 'Second page' ) ) );
		$this->assertContains( 'nfdr_p1', $seen['post_types'] );
		$this->assertContains( 'nfdr_t1', $seen['taxonomies'] );
		$this->assertContains( 'other-1', $seen['options_pages'] );

		$other( '2' );
		$this->assertIsArray( $types->rekey( 'nfdr_one', array( 'key' => 'nfdr_uno' ) ) );
		$this->assertIsArray( $pages->save( array( 'slug' => 'top-page' ), 'parent-page' ) );
		$this->assertTrue( $taxes->delete( 'nfdr_tax' ) );

		$other( '3' );
		$this->assertTrue( $types->delete( 'nfdr_two' ) );
		$this->assertTrue( $pages->delete( 'second-page' ) );

		DefinitionReader::forget();
		$this->assertEqualsCanonicalizing( array( 'nfdr_uno', 'nfdr_p1', 'nfdr_p2', 'nfdr_p3' ), array_keys( $types->all() ) );
		$this->assertEqualsCanonicalizing( array( 'nfdr_tax2', 'nfdr_t1', 'nfdr_t2', 'nfdr_t3' ), array_keys( $taxes->all() ) );
		$this->assertEqualsCanonicalizing( array( 'top-page', 'child-page', 'other-1', 'other-2', 'other-3' ), array_keys( $pages->stored() ) );
		$this->assertSame( 'top-page', $pages->stored()['child-page']['parent'] );
	}

	/**
	 * Deleting a definition still kept in options moves the others and does not bring it back.
	 */
	public function test_remove_moves_the_other_legacy_definitions(): void {
		$defs = array();
		foreach ( array( 'group_a', 'group_b' ) as $key ) {
			$defs[ $key ] = array(
				'key'    => $key,
				'title'  => $key,
				'fields' => array(),
			);
		}
		update_option( 'nfields_collections', $defs, false );
		DefinitionReader::forget();
		$this->assertTrue( DefinitionReader::remove( DefinitionKind::Collection, 'group_a' ) );
		$this->assertFalse( get_option( 'nfields_collections' ) );
		$this->assertSame( array( 'group_b' ), array_keys( DefinitionReader::all( DefinitionKind::Collection ) ) );
	}
}

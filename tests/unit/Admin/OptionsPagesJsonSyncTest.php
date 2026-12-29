<?php
/**
 * JSON sync of options pages and rule follow-up on a slug change (WP 4.3gc).
 *
 * @package NF
 */

use NFields\Admin\OptionsPageRegistry;
use NFields\Admin\OptionsPagesJsonSync;
use NFields\Collections\CollectionRepository;
use NFields\Collections\JsonSync;
use NFields\Collections\OptionsPageRules;

/**
 * The file follows the database when the sync is on, is read back when edited, and is left alone on a conflict.
 */
class OptionsPagesJsonSyncTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Temporary folder.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Registry under test.
	 *
	 * @var OptionsPageRegistry
	 */
	private OptionsPageRegistry $registry;

	/**
	 * Sync under test.
	 *
	 * @var OptionsPagesJsonSync
	 */
	private OptionsPagesJsonSync $sync;

	/**
	 * Fresh folder, sync on, hooks added.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		$this->dir = get_temp_dir() . 'nfields-opt-json-' . wp_generate_password( 8, false );
		add_filter( 'nfields/collections/json_dir', fn() => $this->dir );
		update_option( JsonSync::OPTION, '1' );
		$this->registry = new OptionsPageRegistry();
		$this->sync     = new OptionsPagesJsonSync( $this->registry, new JsonSync( new CollectionRepository() ) );
		$this->sync->register();
		( new OptionsPageRules( new CollectionRepository() ) )->register();
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		$files = glob( $this->dir . '/*' );
		foreach ( is_array( $files ) ? $files : array() as $f ) {
			wp_delete_file( $f );
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		$this->reset_definitions();
		delete_option( OptionsPagesJsonSync::HASH );
		delete_option( JsonSync::OPTION );
		$this->reset_definitions();
		remove_all_actions( 'nfields/options_pages/saved' );
		remove_all_actions( 'nfields/options_pages/renamed' );
		remove_all_actions( 'admin_init' );
		parent::tear_down();
	}

	/**
	 * A save writes the file; deleting the last page removes it.
	 */
	public function test_save_writes_and_last_delete_removes(): void {
		$page = $this->registry->save( array( 'title' => 'Site settings' ) );
		$this->assertIsArray( $page );
		$data = json_decode( (string) file_get_contents( $this->sync->file() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 'site-settings', $data['options_pages'][0]['slug'] );
		$this->assertArrayNotHasKey( 'source', $data['options_pages'][0] );
		$this->registry->delete( 'site-settings' );
		$this->assertFileDoesNotExist( $this->sync->file() );
	}

	/**
	 * Nothing is written while the sync is off.
	 */
	public function test_off_writes_nothing(): void {
		update_option( JsonSync::OPTION, '0' );
		$this->registry->save( array( 'title' => 'Site settings' ) );
		$this->assertFileDoesNotExist( $this->sync->file() );
	}

	/**
	 * An edited file replaces the stored pages; an unchanged one does nothing.
	 */
	public function test_edited_file_is_read_back(): void {
		$this->registry->save( array( 'title' => 'Site settings' ) );
		$this->assertSame( 'none', $this->sync->import() );
		$data                              = json_decode( (string) file_get_contents( $this->sync->file() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data['options_pages'][0]['title'] = 'Renamed in file';
		$data['options_pages'][]           = array( 'title' => 'Footer' );
		file_put_contents( $this->sync->file(), wp_json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 'imported', $this->sync->import() );
		$stored = $this->registry->stored();
		$this->assertSame( 'Renamed in file', $stored['site-settings']['title'] );
		$this->assertArrayHasKey( 'footer', $stored );
		$this->assertSame( 'none', $this->sync->import() );
	}

	/**
	 * A file edit and a database change since the last sync is a conflict: the database wins and the file is kept.
	 */
	public function test_conflict_leaves_both(): void {
		$this->registry->save( array( 'title' => 'Site settings' ) );
		remove_all_actions( 'nfields/options_pages/saved' ); // The database changes without the file following.
		$this->registry->save( array( 'title' => 'Changed in database' ), 'site-settings' );
		file_put_contents( $this->sync->file(), wp_json_encode( array( 'options_pages' => array( array( 'title' => 'From file' ) ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 'conflict', $this->sync->import() );
		$this->assertSame( 'Changed in database', $this->registry->stored()['site-settings']['title'] );
	}

	/**
	 * A file with a page that is not valid changes nothing: no stored page is lost and the file stays as it was.
	 */
	public function test_invalid_page_changes_nothing(): void {
		$this->registry->save( array( 'title' => 'Site settings' ) );
		foreach ( array(
			array( array( 'title' => '' ) ),
			array(
				array( 'title' => 'Good' ),
				array(
					'slug'  => 'x',
					'title' => array( 'y' ),
				),
			),
			array( 'text' ),
		) as $pages ) {
			$raw = (string) wp_json_encode( array( 'options_pages' => $pages ) );
			file_put_contents( $this->sync->file(), $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$this->assertSame( 'error', $this->sync->import() );
			$this->assertSame( array( 'site-settings' ), array_keys( $this->registry->stored() ) );
			$this->assertStringEqualsFile( $this->sync->file(), $raw );
		}
	}

	/**
	 * A stored page whose slug a page added in code uses too survives reading the file back.
	 */
	public function test_page_behind_a_code_page_is_kept(): void {
		$this->registry->save(
			array(
				'title' => 'Stored',
				'slug'  => 'both',
			)
		);
		$this->registry->addCodePage(
			array(
				'page_title' => 'Coded',
				'menu_slug'  => 'both',
			)
		);
		$data                              = json_decode( (string) file_get_contents( $this->sync->file() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data['options_pages'][0]['title'] = 'Edited';
		file_put_contents( $this->sync->file(), wp_json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 'imported', $this->sync->import() );
		$this->assertSame( 'Edited', $this->registry->stored()['both']['title'] );
		$this->assertSame( 'Coded', $this->registry->find( 'both' )['title'] );
	}

	/**
	 * A renamed slug is followed by the location rules of stored collections.
	 */
	public function test_rename_updates_rules(): void {
		$repo = new CollectionRepository();
		$repo->save(
			array(
				'key'      => 'group_one',
				'title'    => 'One',
				'fields'   => array(),
				'location' => array(
					array(
						array(
							'param'    => 'options_page',
							'operator' => '==',
							'value'    => 'site-settings',
						),
					),
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'site-settings',
						),
					),
					array(
						array(
							'param'    => 'options_page',
							'operator' => '==',
							'value'    => 'Site-Settings',
						),
					),
				),
			)
		);
		$this->registry->save( array( 'title' => 'Site settings' ) );
		$this->registry->save( array( 'slug' => 'brand' ), 'site-settings' );
		$rules = $repo->get( 'group_one' )['location'];
		$this->assertSame( 'brand', $rules[0][0]['value'] );
		$this->assertSame( 'site-settings', $rules[1][0]['value'], 'Only options page rules follow.' );
		$this->assertSame( 'brand', $rules[2][0]['value'], 'Matched as the menu matches it.' );
	}
}

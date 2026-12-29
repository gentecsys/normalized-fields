<?php
/**
 * JSON sync of post types and the pivot follow-up on a post move (WP 4.19a3).
 *
 * @package NF
 */

use NFields\Collections\CollectionRepository;
use NFields\Collections\JsonSync;
use NFields\PostTypes\PostTypeRegistry;
use NFields\PostTypes\PostTypesJsonSync;

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

/**
 * The file follows the database when the sync is on, is read back when edited, and is left alone on a conflict.
 */
class PostTypesJsonSyncTest extends WP_UnitTestCase {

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
	 * @var PostTypeRegistry
	 */
	private PostTypeRegistry $registry;

	/**
	 * Sync under test.
	 *
	 * @var PostTypesJsonSync
	 */
	private PostTypesJsonSync $sync;

	/**
	 * Fresh folder, sync on, hooks added.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->dir = get_temp_dir() . 'nfields-pt-json-' . wp_generate_password( 8, false );
		add_filter( 'nfields/collections/json_dir', fn() => $this->dir );
		$this->reset_definitions();
		update_option( JsonSync::OPTION, '1' );
		$this->registry = new PostTypeRegistry();
		$this->sync     = new PostTypesJsonSync( $this->registry, new JsonSync( new CollectionRepository() ) );
		$this->sync->register();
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
		delete_option( PostTypeRegistry::OPTION );
		delete_option( PostTypeRegistry::COMPILED );
		delete_option( PostTypeRegistry::FLUSH );
		delete_option( PostTypesJsonSync::HASH );
		delete_option( JsonSync::OPTION );
		remove_all_actions( 'nfields/post_types/saved' );
		parent::tear_down();
	}

	/**
	 * A save writes the file; deleting the last type removes it.
	 */
	public function test_save_writes_and_last_delete_removes(): void {
		$def = $this->registry->save(
			array(
				'key'      => 'nfevent',
				'plural'   => 'Events',
				'singular' => 'Event',
			)
		);
		$this->assertIsArray( $def );
		$data = json_decode( (string) file_get_contents( $this->sync->file() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 'nfevent', $data['post_types'][0]['key'] );
		$this->registry->delete( 'nfevent' );
		$this->assertFileDoesNotExist( $this->sync->file() );
	}

	/**
	 * Nothing is written while the sync is off.
	 */
	public function test_off_writes_nothing(): void {
		update_option( JsonSync::OPTION, '0' );
		$this->registry->save(
			array(
				'key'      => 'nfevent',
				'plural'   => 'Events',
				'singular' => 'Event',
			)
		);
		$this->assertFileDoesNotExist( $this->sync->file() );
	}

	/**
	 * An edited file replaces the stored types; an unchanged one does nothing.
	 */
	public function test_edited_file_is_read_back(): void {
		$this->registry->save(
			array(
				'key'      => 'nfevent',
				'plural'   => 'Events',
				'singular' => 'Event',
			)
		);
		$this->assertSame( 'none', $this->sync->import() );
		$data                            = json_decode( (string) file_get_contents( $this->sync->file() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data['post_types'][0]['plural'] = 'Happenings';
		$data['post_types'][]            = array(
			'key'      => 'nfvenue',
			'plural'   => 'Venues',
			'singular' => 'Venue',
		);
		file_put_contents( $this->sync->file(), wp_json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 'imported', $this->sync->import() );
		$stored = $this->registry->all();
		$this->assertSame( 'Happenings', $stored['nfevent']['plural'] );
		$this->assertArrayHasKey( 'nfvenue', $stored );
		$this->assertSame( 'none', $this->sync->import() );
	}

	/**
	 * A file edit and a database change since the last sync is a conflict: the database wins and the file is kept.
	 */
	public function test_conflict_leaves_both(): void {
		$base = array(
			'key'      => 'nfevent',
			'plural'   => 'Events',
			'singular' => 'Event',
		);
		$this->registry->save( $base );
		remove_all_actions( 'nfields/post_types/saved' );
		$this->registry->save( array( 'plural' => 'Changed in database' ) + $base, 'nfevent' );
		file_put_contents( $this->sync->file(), wp_json_encode( array( 'post_types' => array( array( 'key' => 'nffile' ) ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 'conflict', $this->sync->import() );
		$this->assertSame( 'Changed in database', $this->registry->all()['nfevent']['plural'] );
	}

	/**
	 * A file with a definition that is not valid changes nothing.
	 */
	public function test_invalid_definition_changes_nothing(): void {
		$this->registry->save(
			array(
				'key'      => 'nfevent',
				'plural'   => 'Events',
				'singular' => 'Event',
			)
		);
		$data                         = json_decode( (string) file_get_contents( $this->sync->file() ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data['post_types'][0]['key'] = 'Not Valid!';
		file_put_contents( $this->sync->file(), wp_json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->assertSame( 'error', $this->sync->import() );
		$this->assertArrayHasKey( 'nfevent', $this->registry->all() );
	}
}

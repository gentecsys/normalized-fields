<?php
/**
 * `nfields/v1/admin/tools/meta-backups`.
 *
 * @package NF
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery

use NFields\Install\Upgrader;
use NFields\Migration\MetaBackup;

/**
 * List, restore and delete over REST; administrators only.
 */
class AdminMetaBackupRestTest extends WP_UnitTestCase {

	/**
	 * Backup.
	 *
	 * @var MetaBackup
	 */
	private MetaBackup $backup;

	/**
	 * Fields moved by the tests.
	 *
	 * @var array<int,array<string,string>>
	 */
	private array $fields = array(
		array(
			'key'  => 'field_title',
			'name' => 'subtitle',
			'type' => 'text',
		),
	);

	/**
	 * Set up: a backup of one post.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$db = new \NFields\Backend\MysqlBackend();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_meta_backup' ) );
		$this->backup              = new MetaBackup( $db );
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * A post whose rows are in the backup.
	 *
	 * @return int
	 */
	private function backedUp(): int {
		$id = self::factory()->post->create();
		add_post_meta( $id, 'subtitle', 'Hello' );
		add_post_meta( $id, '_subtitle', 'field_title' );
		$this->backup->move( 'group_t', $this->fields, array(), get_current_user_id() );
		return $id;
	}

	/**
	 * Send a request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route below the namespace.
	 * @param array<string,string> $params Body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/nfields/v1/admin/tools/meta-backups' . $route );
		$request->set_body_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The list names the collection, its rows and who took them.
	 */
	public function test_list(): void {
		$this->assertSame( array(), $this->call( 'GET', '' )->get_data() );
		$this->backedUp();
		$response = $this->call( 'GET', '' );
		$data     = $response->get_data();
		$this->assertSame( 'group_t', $data[0]['collection'] );
		$this->assertSame( '', $data[0]['title'] ); // No stored collection of that key.
		$this->assertSame( 2, $data[0]['rows'] );
		( new \NFields\Collections\CollectionRepository() )->save(
			array(
				'key'    => 'group_t',
				'title'  => 'Team',
				'fields' => array(),
			)
		);
		$this->assertSame( 'Team', $this->call( 'GET', '' )->get_data()[0]['title'] );
		$this->assertNotSame( '', $data[0]['taken_by'] );
		$this->assertStringContainsString( 'no-store', (string) $response->get_headers()['Cache-Control'] );
	}

	/**
	 * Restore puts the rows back and empties the list.
	 */
	public function test_restore(): void {
		$id = $this->backedUp();
		$this->assertSame( '', get_post_meta( $id, 'subtitle', true ) );
		$data = $this->call( 'POST', '/restore', array( 'collection' => 'group_t' ) )->get_data();
		$this->assertSame( 2, $data['restored'] );
		$this->assertSame( 0, $data['skipped_total'] );
		$this->assertSame( array(), $data['backups'] );
		$this->assertSame( 'Hello', get_post_meta( $id, 'subtitle', true ) );
	}

	/**
	 * A key that has a value again is skipped and reported, and its backup stays.
	 */
	public function test_restore_reports_skipped(): void {
		$id = $this->backedUp();
		add_post_meta( $id, 'subtitle', 'New' );
		$data = $this->call( 'POST', '/restore', array( 'collection' => 'group_t' ) )->get_data();
		$this->assertSame( 1, $data['restored'] );
		$this->assertSame( 1, $data['skipped_total'] );
		$this->assertSame( 'subtitle', $data['skipped'][0]['meta_key'] );
		$this->assertSame( 'has_value', $data['skipped'][0]['reason'] );
		$this->assertSame( 1, $data['backups'][0]['rows'] );
		$this->assertSame( 'New', get_post_meta( $id, 'subtitle', true ) );
	}

	/**
	 * Delete removes the backup and restores nothing.
	 */
	public function test_delete(): void {
		$id   = $this->backedUp();
		$data = $this->call( 'POST', '/delete', array( 'collection' => 'group_t' ) )->get_data();
		$this->assertSame( 2, $data['deleted'] );
		$this->assertSame( array(), $data['backups'] );
		$this->assertSame( '', get_post_meta( $id, 'subtitle', true ) );
	}

	/**
	 * A collection without a backup is a 404, for both actions.
	 */
	public function test_unknown_collection(): void {
		$this->backedUp();
		$this->assertSame( 404, $this->call( 'POST', '/restore', array( 'collection' => 'group_none' ) )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/delete', array( 'collection' => 'group_none' ) )->get_status() );
		$this->assertCount( 1, $this->call( 'GET', '' )->get_data() );
	}

	/**
	 * Only administrators.
	 */
	public function test_permissions(): void {
		$this->backedUp();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'GET', '' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/delete', array( 'collection' => 'group_t' ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/restore', array( 'collection' => 'group_t' ) )->get_status() );
		$this->assertSame( 2, $this->backup->lists()[0]['rows'] );
	}

	/**
	 * With the schema behind the actions refuse and the list is empty.
	 */
	public function test_schema_behind(): void {
		$this->backedUp();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION - 1 );
		$this->assertSame( array(), $this->call( 'GET', '' )->get_data() );
		$this->assertSame( 409, $this->call( 'POST', '/delete', array( 'collection' => 'group_t' ) )->get_status() );
		$this->assertSame( 409, $this->call( 'POST', '/restore', array( 'collection' => 'group_t' ) )->get_status() );
	}

	/**
	 * On multisite each site lists its own backups.
	 */
	public function test_multisite_lists_per_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		NFields\Install\Schema::install();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		restore_current_blog();
		$this->backedUp();
		switch_to_blog( $blog );
		$this->assertSame( array(), ( new NFields\Rest\AdminMetaBackupController() )->index()->get_data() );
		restore_current_blog();
		$this->assertCount( 1, ( new NFields\Rest\AdminMetaBackupController() )->index()->get_data() );
	}
}

<?php
/**
 * Content package download from the admin (WP 4.6f).
 *
 * @package NF
 */

use NFields\Admin\ContentDownload;
use NFields\Migration\ContentPackage;

/**
 * Who may download, the link, the file name and the package written.
 */
class ContentDownloadTest extends WP_UnitTestCase {

	/**
	 * Install NF's tables.
	 */
	public function set_up() {
		parent::set_up();
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
	}

	/**
	 * The link goes to admin-post with the action and a nonce for it.
	 */
	public function test_url_has_action_and_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$url = ContentDownload::url();
		$this->assertStringNotContainsString( '&amp;', $url, 'The script uses the link as is.' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( ContentDownload::ACTION, $query['action'] );
		$this->assertSame( 1, wp_verify_nonce( $query['_wpnonce'], ContentDownload::ACTION ) );
	}

	/**
	 * The file name carries the site name and the date.
	 */
	public function test_filename(): void {
		update_option( 'blogname', 'My Site' );
		$this->assertSame( 'my-site-nfields-content-' . gmdate( 'Y-m-d' ) . '.zip', ContentDownload::filename() );
	}

	/**
	 * A user who may not manage NF gets a 403, before anything is built.
	 */
	public function test_editor_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( ContentDownload::ACTION );
		try {
			( new ContentDownload() )->prepare();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
	}

	/**
	 * On multisite a site administrator cannot export everything (it carries network-wide definitions), but may
	 * export chosen collections.
	 */
	public function test_site_admin_cannot_export_everything_on_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$_REQUEST['_wpnonce'] = wp_create_nonce( ContentDownload::ACTION );
		try {
			( new ContentDownload() )->prepare();
			$this->fail( 'Expected wp_die.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'network administrator', $e->getMessage() );
		}
		grant_super_admin( $admin );
		$zip = ( new ContentDownload() )->prepare();
		$this->assertFileExists( $zip );
		wp_delete_file( $zip );
	}

	/**
	 * Without a valid nonce an administrator is refused too.
	 */
	public function test_bad_nonce_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = 'nope';
		$this->expectException( WPDieException::class );
		( new ContentDownload() )->prepare();
	}

	/**
	 * An administrator with the nonce gets a zip with the package files; the CLI builds the same.
	 */
	public function test_administrator_gets_the_package(): void {
		if ( ! class_exists( ZipArchive::class ) ) {
			$this->markTestSkipped( 'No zip extension.' );
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin ); // Exporting everything needs a network admin there.
		}
		wp_set_current_user( $admin );
		$_REQUEST['_wpnonce'] = wp_create_nonce( ContentDownload::ACTION );
		$zip                  = ( new ContentDownload() )->prepare();
		$archive              = new ZipArchive();
		$this->assertTrue( $archive->open( $zip ) );
		foreach ( array( 'schema.json', 'manifest.json', 'manifest.ndjson', 'values-posts.ndjson' ) as $name ) {
			$this->assertNotFalse( $archive->locateName( $name ), $name );
		}
		$archive->close();
		wp_delete_file( $zip );

		$again  = get_temp_dir() . 'nfields-t46f-' . wp_generate_password( 8, false ) . '.zip';
		$report = ContentPackage::build( $again, array( 'post' ) );
		$this->assertFileExists( $again );
		$this->assertSame( array( 'post' ), array_keys( $report['counts'] ) );
		wp_delete_file( $again );
	}

	/**
	 * Clean the request.
	 */
	public function tear_down() {
		unset( $_REQUEST['_wpnonce'] );
		parent::tear_down();
	}
}

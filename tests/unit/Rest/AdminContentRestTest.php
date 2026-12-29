<?php
/**
 * `nfields/v1/admin/tools/content/import` (WP 4.6f).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, NormalizedArrays, Universal.WhiteSpace.PrecisionAlignment, PEAR.Functions.FunctionCallSignature, Generic.Formatting.MultipleStatementAlignment

use NFields\Rest\AdminContentController;

/**
 * Upload, preview and permissions.
 */
class AdminContentRestTest extends WP_UnitTestCase {

	/**
	 * Zip files made by a test.
	 *
	 * @var string[]
	 */
	private array $zips = array();

	/**
	 * Reset state.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		if ( ! class_exists( \ZipArchive::class ) ) {
			$this->markTestSkipped( 'The zip extension is missing.' );
		}
		( new AdminContentController() )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		foreach ( $this->zips as $zip ) {
			wp_delete_file( $zip );
		}
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Build a package zip.
	 *
	 * @param array<string,string> $entries File name => content.
	 * @return string Path.
	 */
	private function zip( array $entries ): string {
		$path = trailingslashit( get_temp_dir() ) . 'nfields-test-' . wp_generate_password( 8, false ) . '.zip';
		$zip  = new \ZipArchive();
		$zip->open( $path, \ZipArchive::CREATE );
		foreach ( $entries as $name => $content ) {
			$zip->addFromString( $name, $content );
		}
		$zip->close();
		$this->zips[] = $path;
		return $path;
	}

	/**
	 * A full package needs a network admin on multisite: make the current administrator one there.
	 *
	 * @return void
	 */
	private function networkAdmin(): void {
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
	}

	/**
	 * Send an upload.
	 *
	 * @param string|null          $path  Zip path, or null for no file.
	 * @param array<string,string> $query Extra parameters.
	 * @return WP_REST_Response
	 */
	private function call( ?string $path, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/nfields/v1/admin/tools/content/import' );
		$request->set_body_params( $query );
		if ( null !== $path ) {
			$request->set_file_params(
				array(
					'file' => array(
						'name'     => 'package.zip',
						'tmp_name' => $path,
						'error'    => UPLOAD_ERR_OK,
						'size'     => (int) filesize( $path ),
					),
				)
			);
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Only administrators.
	 */
	public function test_administrators_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( null )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( null )->get_status() );
	}

	/**
	 * No file, a bad type and a zip that is not a package are refused.
	 */
	public function test_refusals(): void {
		$this->assertSame( 400, $this->call( null )->get_status() );
		$good = $this->zip( array( 'manifest.json' => '{"nfields_content_version":1}' ) );
		$this->assertSame( 400, $this->call( $good, array( 'types' => 'post,bogus' ) )->get_status() );
		$bad      = $this->zip( array( 'readme.txt' => 'x' ) );
		$response = $this->call( $bad );
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'nfields_content_invalid', $response->get_data()['code'] );
	}

	/**
	 * A schema that is behind blocks the import.
	 */
	public function test_schema_behind(): void {
		update_option( \NFields\Install\Upgrader::OPTION, 1 );
		$good = $this->zip( array( 'manifest.json' => '{"nfields_content_version":1}' ) );
		$this->assertSame( 409, $this->call( $good )->get_status() );
	}

	/**
	 * A package is matched by default as a dry run, and nothing is written.
	 */
	public function test_dry_run_is_the_default(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'nfields-content-rest' ) );
		$zip  = $this->zip(
			array(
				'manifest.json'   => '{"nfields_content_version":1}',
				'manifest.ndjson' => wp_json_encode( array( 't' => 'post', 'id' => 900, 'slug' => 'nfields-content-rest', 'type' => 'post', 'guid' => get_post_field( 'guid', $post ) ) ) . "\n",
			)
		);
		$response = $this->call( $zip );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['dry_run'] );
		$this->assertSame( 1, $data['matched']['post'] );
		$this->assertSame( 0, $data['written'] );
		$this->assertStringContainsString( 'no-store', (string) $response->get_headers()['Cache-Control'] );
	}

	/**
	 * The dry_run flag is read from the form value.
	 */
	public function test_dry_run_flag_values(): void {
		self::factory()->post->create( array( 'post_name' => 'nfields-content-flag' ) );
		$zip = $this->zip(
			array(
				'manifest.json'       => '{"nfields_content_version":1}',
				'manifest.ndjson'     => wp_json_encode( array( 't' => 'post', 'id' => 901, 'slug' => 'nfields-content-flag', 'type' => 'post' ) ) . "\n",
				'values-posts.ndjson' => wp_json_encode( array( 'id' => 901, 'values' => array( 'nfields_no_such_field_rest' => 'x' ) ) ) . "\n",
			)
		);
		foreach ( array( '1', 'true' ) as $flag ) {
			$this->assertTrue( $this->call( $zip, array( 'dry_run' => $flag ) )->get_data()['dry_run'], $flag );
		}
		foreach ( array( '0', 'false' ) as $flag ) {
			$data = $this->call( $zip, array( 'dry_run' => $flag ) )->get_data();
			$this->assertFalse( $data['dry_run'], $flag );
			$this->assertSame( 0, $data['written'] );
		}
	}

	/**
	 * A full package: with `definitions` the report also carries the collection and definition counts (or the call is
	 * refused while ACF is active), and without it the report has neither.
	 */
	public function test_definitions_flag(): void {
		$zip   = $this->zip( array( 'manifest.json' => '{"nfields_content_version":1}' ) );
		$plain = $this->call( $zip )->get_data();
		$this->networkAdmin();
		$this->assertArrayNotHasKey( 'collections', $plain );
		$this->assertArrayNotHasKey( 'definitions', $plain );
		$response = $this->call( $zip, array( 'definitions' => '1' ) );
		if ( ! \NFields\Plugin::standalone() ) {
			$this->assertSame( 409, $response->get_status() );
			return;
		}
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['dry_run'] );
		$this->assertFalse( $data['collections']['found'] );
		$this->assertFalse( $data['definitions']['found'] );
	}

	/**
	 * On multisite a full package needs a network admin; a plain values import does not.
	 */
	public function test_definitions_need_a_network_admin_on_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$zip = $this->zip( array( 'manifest.json' => '{"nfields_content_version":1}' ) );
		$this->assertSame( 403, $this->call( $zip, array( 'definitions' => '1' ) )->get_status() );
		$this->assertSame( 200, $this->call( $zip )->get_status() );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
		if ( \NFields\Plugin::standalone() ) {
			$this->assertSame( 200, $this->call( $zip, array( 'definitions' => '1' ) )->get_status() );
		}
	}

	/**
	 * A package zip carrying one collection in schema.json.
	 *
	 * @param bool $valid False for a file that is not valid JSON.
	 * @return string Path.
	 */
	private function schemaZip( bool $valid = true ): string {
		$schema = wp_json_encode(
			array(
				'nfields_schema_version' => 1,
				'collections'            => array(
					array(
						'key'      => 'group_restpkg1',
						'title'    => 'Rest package',
						'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
						'fields'   => array( array( 'key' => 'field_restpkg1_a', 'label' => 'A', 'name' => 'restpkg_a', 'type' => 'text' ) ),
					),
				),
			)
		);
		return $this->zip(
			array(
				'manifest.json' => '{"nfields_content_version":1}',
				'schema.json'   => $valid ? (string) $schema : '{not json',
			)
		);
	}

	/**
	 * A dry run counts the package's collections and stores nothing; a real run stores them in the same request.
	 */
	public function test_definitions_import_applies_collections(): void {
		if ( ! \NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'Definitions are imported only without ACF.' );
		}
		$this->networkAdmin();
		$repo = new \NFields\Collections\CollectionRepository();
		$zip  = $this->schemaZip();
		$dry  = $this->call( $zip, array( 'definitions' => '1' ) )->get_data();
		$this->assertTrue( $dry['collections']['found'] );
		$this->assertSame( 1, $dry['collections']['created'] );
		$this->assertSame( 0, $dry['collections']['written'] );
		$this->assertArrayNotHasKey( 'group_restpkg1', $repo->all() );
		$real = $this->call( $zip, array( 'definitions' => '1', 'dry_run' => '0' ) );
		$this->assertSame( 200, $real->get_status() );
		$this->assertSame( 1, $real->get_data()['collections']['written'] );
		$this->assertArrayHasKey( 'group_restpkg1', $repo->all() );
		$repo->delete( 'group_restpkg1' );
	}

	/**
	 * A schema.json that cannot be read stops the import with 422 and writes nothing.
	 */
	public function test_definitions_import_refuses_a_bad_schema(): void {
		if ( ! \NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'Definitions are imported only without ACF.' );
		}
		$this->networkAdmin();
		$response = $this->call( $this->schemaZip( false ), array( 'definitions' => '1', 'dry_run' => '0' ) );
		$this->assertSame( 422, $response->get_status() );
		$this->assertArrayNotHasKey( 'group_restpkg1', ( new \NFields\Collections\CollectionRepository() )->all() );
	}

	/**
	 * A real full import writes the values of a collection the same package creates, in one request (REST requests
	 * are not is_admin(), so the field registration cannot wait for the next admin page load).
	 */
	public function test_definitions_import_writes_values_of_new_collections(): void {
		if ( ! \NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'Definitions are imported only without ACF.' );
		}
		$this->networkAdmin();
		$post   = self::factory()->post->create( array( 'post_name' => 'nfields-restpkg-values' ) );
		$schema = wp_json_encode(
			array(
				'nfields_schema_version' => 1,
				'collections'            => array(
					array(
						'key'      => 'group_restpkg2',
						'title'    => 'Rest package values',
						'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
						'fields'   => array( array( 'key' => 'field_restpkg2_a', 'label' => 'A', 'name' => 'restpkg2_a', 'type' => 'text' ) ),
					),
				),
			)
		);
		$zip    = $this->zip(
			array(
				'manifest.json'       => '{"nfields_content_version":1}',
				'schema.json'         => (string) $schema,
				'manifest.ndjson'     => wp_json_encode( array( 't' => 'post', 'id' => 902, 'slug' => 'nfields-restpkg-values', 'type' => 'post', 'guid' => get_post_field( 'guid', $post ) ) ) . "\n",
				'values-posts.ndjson' => wp_json_encode( array( 'id' => 902, 'values' => array( 'restpkg2_a' => 'from the package' ) ) ) . "\n",
			)
		);
		$dry    = $this->call( $zip, array( 'definitions' => '1' ) )->get_data();
		$this->assertSame( 1, $dry['written'], 'The dry run counts the value of the new collection.' );
		$real = $this->call( $zip, array( 'definitions' => '1', 'dry_run' => '0' ) );
		$this->assertSame( 200, $real->get_status() );
		$this->assertSame( 1, $real->get_data()['written'] );
		$this->assertSame( array(), $real->get_data()['skipped_fields'] );
		$this->assertSame( 'from the package', \NFields\Plugin::store()->get( \NFields\Storage\ObjectType::Post, $post, 'field_restpkg2_a' ) );
		( new \NFields\Collections\CollectionRepository() )->delete( 'group_restpkg2' );
	}

	/**
	 * A bad definitions.json stops a full import before the collections are written.
	 */
	public function test_definitions_import_checks_definitions_before_collections(): void {
		if ( ! \NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'Definitions are imported only without ACF.' );
		}
		$this->networkAdmin();
		$schema = wp_json_encode(
			array(
				'nfields_schema_version' => 1,
				'collections'            => array(
					array(
						'key'      => 'group_restpkg3',
						'title'    => 'Rest package order',
						'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
						'fields'   => array( array( 'key' => 'field_restpkg3_a', 'label' => 'A', 'name' => 'restpkg3_a', 'type' => 'text' ) ),
					),
				),
			)
		);
		$zip    = $this->zip(
			array(
				'manifest.json'    => '{"nfields_content_version":1}',
				'schema.json'      => (string) $schema,
				'definitions.json' => '{not json',
			)
		);
		$response = $this->call( $zip, array( 'definitions' => '1', 'dry_run' => '0' ) );
		$this->assertSame( 422, $response->get_status() );
		$this->assertArrayNotHasKey( 'group_restpkg3', ( new \NFields\Collections\CollectionRepository() )->all(), 'Nothing is written when a definition is refused.' );
	}
}

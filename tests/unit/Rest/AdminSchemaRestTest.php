<?php
/**
 * `nfields/v1/admin/tools/schema/*` (WP 4.5e).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, NormalizedArrays, Universal.WhiteSpace.PrecisionAlignment, PEAR.Functions.FunctionCallSignature, Generic.Formatting.MultipleStatementAlignment

use NFields\Collections\CollectionRepository;
use NFields\Rest\AdminSchemaController;

/**
 * Preview, import and export for administrators.
 */
class AdminSchemaRestTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Reset state.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		update_option( \NFields\Install\Upgrader::OPTION, \NFields\Install\Upgrader::SCHEMA_VERSION );
		if ( ! \NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is active.' );
		}
		( new AdminSchemaController( \NFields\Plugin::localRegistry() ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * A file with one collection.
	 *
	 * @param string $key   Collection key.
	 * @param string $field Field key.
	 * @return string
	 */
	private function file( string $key = 'group_rest_a', string $field = 'field_rest_a' ): string {
		return (string) wp_json_encode( array( 'key' => $key, 'title' => 'Rest A', 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ), 'fields' => array( array( 'key' => $field, 'label' => 'A', 'name' => substr( $field, 6 ), 'type' => 'text' ) ) ) );
	}

	/**
	 * Send a request.
	 *
	 * @param string              $method Method.
	 * @param string              $path   Path under nfields/v1/admin/tools/schema.
	 * @param array<string,mixed> $body   JSON body or query.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/nfields/v1/admin/tools/schema/' . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Visitors and editors are refused.
	 */
	public function test_administrators_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'GET', 'export' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', 'preview', array( 'json' => $this->file() ) )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', 'import', array( 'json' => $this->file() ) )->get_status() );
	}

	/**
	 * A preview writes nothing and says what would be created.
	 */
	public function test_preview_changes_nothing(): void {
		$res  = $this->call( 'POST', 'preview', array( 'json' => $this->file() ) );
		$data = $res->get_data();
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'private, no-store', $res->get_headers()['Cache-Control'] );
		$this->assertSame( 'created', $data['plan'][0]['action'] );
		$this->assertSame( 'new', $data['diff']['collections'][0]['status'] );
		$this->assertSame( array(), ( new CollectionRepository() )->all() );
	}

	/**
	 * Import writes, and an export reads it back.
	 */
	public function test_import_then_export(): void {
		$res = $this->call( 'POST', 'import', array( 'json' => $this->file(), 'mode' => 'create' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 1, $res->get_data()['written'] );
		$this->assertArrayHasKey( 'group_rest_a', ( new CollectionRepository() )->all() );
		\NFields\Plugin::localRegistry()->loadStored(); // A later request would load the stored collections.
		foreach ( array( 'nfields', 'acf', 'php' ) as $format ) {
			$out = $this->call( 'GET', 'export', array( 'format' => $format, 'collections' => 'group_rest_a' ) )->get_data();
			$this->assertSame( 1, $out['count'] );
			$this->assertStringContainsString( 'field_rest_a', $out['content'] );
		}
		$this->assertSame( 0, $this->call( 'GET', 'export', array( 'collections' => 'group_none' ) )->get_data()['count'] );
		$this->assertSame( 400, $this->call( 'GET', 'export', array( 'format' => 'xml' ) )->get_status() );
	}

	/**
	 * Only the chosen collections are written, with the chosen mode per collection.
	 */
	public function test_import_chosen_collections_and_modes(): void {
		$both = (string) wp_json_encode( array_map( 'json_decode', array( $this->file( 'group_rest_a' ), $this->file( 'group_rest_b', 'field_rest_b' ) ) ) );
		$res  = $this->call( 'POST', 'import', array( 'json' => $both, 'collections' => array( 'group_rest_b' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( 'group_rest_b' ), array_keys( ( new CollectionRepository() )->all() ) );
		$res = $this->call( 'POST', 'import', array( 'json' => $both, 'modes' => array( 'group_rest_b' => 'skip' ) ) );
		$by  = array_column( $res->get_data()['results'], 'action', 'key' );
		$this->assertSame( 'skipped', $by['group_rest_b'] );
		$this->assertSame( 'created', $by['group_rest_a'] );
	}

	/**
	 * Bad input: no file, invalid JSON, a bad mode, problems in the file, an outdated schema.
	 */
	public function test_errors(): void {
		$this->assertSame( 'nfields_schema_no_file', $this->call( 'POST', 'preview', array() )->get_data()['code'] );
		$bad = $this->call( 'POST', 'import', array( 'json' => 'not json' ) );
		$this->assertSame( 422, $bad->get_status() );
		$this->assertSame( 'nfields_schema_mode', $this->call( 'POST', 'import', array( 'json' => $this->file(), 'mode' => 'merge' ) )->get_data()['code'] );
		$this->assertSame( array(), ( new CollectionRepository() )->all() );
		update_option( \NFields\Install\Upgrader::OPTION, 1 );
		$this->assertSame( 'nfields_schema_behind', $this->call( 'POST', 'import', array( 'json' => $this->file() ) )->get_data()['code'] );
		$this->assertSame( 200, $this->call( 'POST', 'preview', array( 'json' => $this->file() ) )->get_status() );
	}
}

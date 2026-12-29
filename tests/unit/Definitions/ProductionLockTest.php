<?php
/**
 * Tests for the production lock on post type, taxonomy and options page definitions.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Core\PluginSettings;
use NFields\Definitions\ProductionLock;

/**
 * Locked by environment type and setting, for admin REST and abilities' internal requests.
 */
class ProductionLockTest extends WP_UnitTestCase {

	/**
	 * Clean state.
	 */
	public function tear_down(): void {
		remove_all_filters( 'nfields/definitions/locked' );
		delete_option( PluginSettings::OPTION );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Lock for an environment type.
	 *
	 * @param string $env Environment type.
	 * @return ProductionLock
	 */
	private function lock( string $env ): ProductionLock {
		return new ProductionLock( new PluginSettings(), static fn(): string => $env );
	}

	/**
	 * Only production is locked, and the setting lifts it.
	 */
	public function test_locked_only_in_production_unless_allowed(): void {
		$this->assertTrue( $this->lock( 'production' )->locked() );
		$this->assertFalse( $this->lock( 'staging' )->locked() );
		$this->assertFalse( $this->lock( 'local' )->locked() );
		( new PluginSettings() )->update( array( 'allow_definition_edits' => '1' ) );
		$this->assertFalse( $this->lock( 'production' )->locked() );
	}

	/**
	 * Writes to the three kinds are refused with 403; reads and other routes pass.
	 */
	public function test_guard_refuses_writes_on_definition_routes_only(): void {
		$lock = $this->lock( 'production' );
		foreach ( array(
			array( 'POST', '/nfields/v1/admin/post-types' ),
			array( 'PUT', '/nfields/v1/admin/post-types/book' ),
			array( 'DELETE', '/nfields/v1/admin/taxonomies/genre' ),
			array( 'POST', '/nfields/v1/admin/taxonomies/genre/duplicate' ),
			array( 'POST', '/nfields/v1/admin/options-pages/site/deactivate' ),
			array( 'POST', '/nfields/v1/admin/post-types/book/collections' ),
		) as [ $method, $route ] ) {
			$error = $lock->guard( null, rest_get_server(), new WP_REST_Request( $method, $route ) );
			$this->assertWPError( $error, "$method $route" );
			$this->assertSame( ProductionLock::CODE, $error->get_error_code() );
			$this->assertSame( 403, $error->get_error_data()['status'] );
		}
		foreach ( array(
			array( 'GET', '/nfields/v1/admin/post-types' ),
			array( 'GET', '/nfields/v1/admin/options-pages/site' ),
			array( 'POST', '/nfields/v1/admin/definitions/import' ),
			array( 'PUT', '/nfields/v1/admin/settings' ),
		) as [ $method, $route ] ) {
			$this->assertNull( $lock->guard( null, rest_get_server(), new WP_REST_Request( $method, $route ) ), "$method $route" );
		}
	}

	/**
	 * Not production: nothing is refused.
	 */
	public function test_guard_passes_outside_production(): void {
		$this->assertNull( $this->lock( 'local' )->guard( null, rest_get_server(), new WP_REST_Request( 'POST', '/nfields/v1/admin/post-types' ) ) );
	}

	/**
	 * A real route refuses the write and stores nothing; the settings route stays open to lift the lock.
	 */
	public function test_rest_write_is_refused_and_the_settings_route_stays_open(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'nfields/definitions/locked', '__return_true' );
		$request = new WP_REST_Request( 'POST', '/nfields/v1/admin/taxonomies' );
		$request->set_header( 'Content-Type', 'application/json' );
		$body = array(
			'key'          => 'genre',
			'singular'     => 'Genre',
			'plural'       => 'Genres',
			'object_types' => array( 'post' ),
		);
		$request->set_body( (string) wp_json_encode( $body ) );
		$response = rest_do_request( $request );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( ProductionLock::CODE, $response->as_error()->get_error_code() );
		$this->assertNull( ( new NFields\Taxonomies\TaxonomyRegistry() )->find( 'genre' ) );

		$settings = new WP_REST_Request( 'PUT', '/nfields/v1/admin/settings' );
		$settings->set_header( 'Content-Type', 'application/json' );
		$settings->set_body( (string) wp_json_encode( array( 'allow_definition_edits' => '1' ) ) );
		$this->assertSame( 200, rest_do_request( $settings )->get_status() );
		$this->assertSame( '1', ( new PluginSettings() )->all()['allow_definition_edits'] );
	}
}

<?php
/**
 * Global date and time formats: sanitising, resolution order and the admin route.
 *
 * @package NF
 */

use NFields\Core\PluginSettings;

/**
 * Plugin settings.
 */
class PluginSettingsTest extends WP_UnitTestCase {

	/**
	 * Clean option.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( PluginSettings::OPTION );
	}

	/**
	 * A date picker field with a return format.
	 *
	 * @param string $format Return format.
	 * @return array<string,string>
	 */
	private function field( string $format ): array {
		$field                  = array( 'type' => 'date_picker' );
		$field['return_format'] = $format;
		return $field;
	}

	/**
	 * Changes with an unknown key and a time format.
	 *
	 * @param string $format Time return format.
	 * @return array<string,string>
	 */
	private function changes( string $format ): array {
		$changes                       = array( 'evil' => 'x' );
		$changes['time_return_format'] = $format;
		return $changes;
	}

	/**
	 * Without any setting the ACF defaults apply.
	 */
	public function test_defaults(): void {
		$s = new PluginSettings();
		$this->assertSame( 'd/m/Y', $s->format( array( 'type' => 'date_picker' ) ) );
		$this->assertSame( 'd/m/Y g:i a', $s->format( array( 'type' => 'date_time_picker' ), 'display' ) );
		$this->assertSame( 'g:i a', $s->format( array( 'type' => 'time_picker' ) ) );
		$this->assertSame( '', $s->format( array( 'type' => 'text' ) ) );
	}

	/**
	 * Field override beats global beats default.
	 */
	public function test_resolution_order(): void {
		$s = new PluginSettings();
		$s->update( array( 'date_return_format' => 'Y-m-d' ) );
		$this->assertSame( 'Y-m-d', $s->format( array( 'type' => 'date_picker' ) ) );
		$this->assertSame( 'F j, Y', $s->format( $this->field( 'F j, Y' ) ) );
		$this->assertSame( 'Y-m-d', $s->format( $this->field( '' ) ) );
		$this->assertSame( 'd/m/Y', $s->format( array( 'type' => 'date_picker' ), 'display' ) );
	}

	/**
	 * The admin screens get the global formats with the ACF default filled in.
	 */
	public function test_effective_fills_defaults(): void {
		$s = new PluginSettings();
		$s->update( array( 'date_display_format' => 'Y-m-d' ) );
		$effective = $s->effective();
		$this->assertSame( 'Y-m-d', $effective['date']['display'] );
		$this->assertSame( 'd/m/Y', $effective['date']['return'] );
		$this->assertSame( 'g:i a', $effective['time']['display'] );
		$this->assertSame( 'd/m/Y g:i a', $effective['date_time']['return'] );
	}

	/**
	 * Unknown keys are dropped, values are trimmed and capped.
	 */
	public function test_sanitize(): void {
		$s   = new PluginSettings();
		$out = $s->update( $this->changes( "<b>H:i</b>\n" . str_repeat( 'a', 100 ) ) );
		$this->assertArrayNotHasKey( 'evil', $out );
		$this->assertLessThanOrEqual( 40, strlen( $out['time_return_format'] ) );
		$this->assertStringNotContainsString( '<', $out['time_return_format'] );
	}

	/**
	 * Formatter uses the global format for an inheriting field and keeps an explicit one.
	 */
	public function test_formatter_inherits(): void {
		( new PluginSettings() )->update( array( 'date_return_format' => 'Y-m-d' ) );
		$fmt = new NFields\Acf\Formatters();
		$this->assertSame( '2026-12-15', $fmt->datePicker( '20261215', 1, array( 'type' => 'date_picker' ) ) );
		$this->assertSame( '15/12/2026', $fmt->datePicker( '20261215', 1, $this->field( 'd/m/Y' ) ) );
	}

	/**
	 * Only administrators read or write the route.
	 */
	public function test_route_requires_manage_options(): void {
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/settings' ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$put = new WP_REST_Request( 'PUT', '/nfields/v1/admin/settings' );
		$put->set_header( 'content-type', 'application/json' );
		$put->set_body( wp_json_encode( array( 'time_return_format' => 'H:i' ) ) );
		$res = rest_do_request( $put );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'H:i', $res->get_data()['settings']['time_return_format'] );
	}
}

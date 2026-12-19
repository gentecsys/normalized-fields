<?php
/**
 * Options page history: recording, pruning, restore and the off state (WP 4.3g2).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NF\Acf\LocalRegistry;
use NF\Admin\OptionsHistory;
use NF\Core\PluginSettings;
use NF\Rest\AdminObjectFormController;
use NF\Rest\Headers;

/**
 * Saves through the options routes with an in-memory value store.
 */
class OptionsHistoryRestTest extends WP_UnitTestCase {

	/**
	 * In-memory values: "<acf id>|<field key>" => value.
	 *
	 * @var array<string,mixed>
	 */
	private array $values = array();

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		delete_option( PluginSettings::OPTION );
		( new OptionsHistory( new PluginSettings() ) )->deleteAll();
		parent::tear_down();
	}

	/**
	 * Register the routes with a private registry and the in-memory store.
	 *
	 * @param array<string,string> $settings Plugin settings to store.
	 */
	private function boot( array $settings = array( 'options_history' => '1' ) ): void {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_opts',
				'title'    => 'Options',
				'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'acf-options' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_o', 'name' => 'o', 'label' => 'Phone', 'type' => 'text' ),
					array( 'key' => 'field_pw', 'name' => 'pw', 'label' => 'Secret', 'type' => 'password' ),
					array(
						'key'        => 'field_rows',
						'name'       => 'rows',
						'label'      => 'Rows',
						'type'       => 'repeater',
						'sub_fields' => array(
							array( 'key' => 'field_r1', 'name' => 'r1', 'type' => 'text' ),
							array( 'key' => 'field_r2', 'name' => 'r2', 'type' => 'password' ),
						),
					),
				),
			)
		);
		$this->values = array();
		update_option( \NF\Install\Upgrader::OPTION, \NF\Install\Upgrader::SCHEMA_VERSION );
		update_option( PluginSettings::OPTION, $settings );
		$read  = fn( string $key, mixed $id ): mixed => $this->values[ $id . '|' . $key ] ?? null;
		$write = function ( string $key, mixed $value, mixed $id ): bool {
			$this->values[ $id . '|' . $key ] = $value;
			return true;
		};
		global $wp_filter;
		if ( isset( $wp_filter['rest_api_init'] ) ) {
			foreach ( $wp_filter['rest_api_init']->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn = $callback['function'];
					if ( is_array( $fn ) && $fn[0] instanceof AdminObjectFormController ) {
						remove_action( 'rest_api_init', $fn, $priority );
					}
				}
			}
		}
		( new AdminObjectFormController( $r, new Headers(), $read, $write, new OptionsHistory( new PluginSettings() ) ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string              $method Method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $params JSON body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( 'PUT' === $method ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Save values to the default options page.
	 *
	 * @param array<string,mixed> $values Values by field key.
	 * @return WP_REST_Response
	 */
	private function save( array $values ): WP_REST_Response {
		return $this->call( 'PUT', '/nf/v1/admin/objects/options/option/values', array( 'values' => $values ) );
	}

	/**
	 * A save records the user and the changed fields with old and new values; an unchanged field is left out.
	 */
	public function test_records_changes(): void {
		$this->boot();
		$this->save( array( 'field_o' => '111' ) );
		$this->save( array( 'field_o' => '222' ) );
		$this->save( array( 'field_o' => '222' ) );
		$entries = ( new OptionsHistory( new PluginSettings() ) )->entries( 'option' );
		$this->assertCount( 2, $entries, 'The save that changed nothing is not recorded.' );
		$this->assertSame( get_current_user_id(), $entries[0]['user_id'] );
		$this->assertSame( 'Phone', $entries[0]['fields'][0]['label'] );
		$this->assertSame( '111', $entries[0]['fields'][0]['old'] );
		$this->assertSame( '222', $entries[0]['fields'][0]['new'] );
		$this->assertSame( 200, $this->call( 'GET', '/nf/v1/admin/objects/options/option/history' )->get_status() );
	}

	/**
	 * Off by default: nothing is recorded.
	 */
	public function test_off_records_nothing(): void {
		$this->boot( array() );
		$this->save( array( 'field_o' => '111' ) );
		$this->assertSame( array(), ( new OptionsHistory( new PluginSettings() ) )->entries( 'option' ) );
		$this->assertFalse( $this->call( 'GET', '/nf/v1/admin/objects/options/option/history' )->get_data()['enabled'] );
	}

	/**
	 * Password fields are never stored, not at the top level and not inside Series rows.
	 */
	public function test_passwords_are_never_stored(): void {
		$this->boot();
		$this->save( array( 'field_pw' => 'hunter2' ) );
		$this->save(
			array(
				'field_o'    => 'x',
				'field_pw'   => 'hunter3',
				'field_rows' => array( array( 'field_r1' => 'a', 'field_r2' => 'topsecret' ) ),
			)
		);
		global $wpdb;
		$stored = (string) $wpdb->get_var( 'SELECT GROUP_CONCAT(changes) FROM ' . nf_db()->table( 'nf_options_history' ) ); // phpcs:ignore WordPress.DB
		$this->assertStringNotContainsString( 'hunter', $stored );
		$this->assertStringNotContainsString( 'topsecret', $stored );
		$entries = ( new OptionsHistory( new PluginSettings() ) )->entries( 'option' );
		$this->assertCount( 1, $entries );
		$this->assertSame( array( 'field_o' ), array_column( $entries[0]['fields'], 'key' ), 'A Series with a password inside is not recorded, so a restore cannot drop the password.' );
	}

	/**
	 * Only the newest saves of a page are kept.
	 */
	public function test_prunes_to_the_retention_setting(): void {
		$this->boot( array( 'options_history' => '1', 'options_history_keep' => '3' ) );
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->save( array( 'field_o' => 'v' . $i ) );
		}
		$entries = ( new OptionsHistory( new PluginSettings() ) )->entries( 'option' );
		$this->assertCount( 3, $entries );
		$this->assertSame( 'v5', $entries[0]['fields'][0]['new'] );
		$this->assertSame( 'v3', $entries[2]['fields'][0]['new'] );
	}

	/**
	 * Restore puts the old values back through the normal save and is itself recorded.
	 */
	public function test_restore(): void {
		$this->boot();
		$this->save( array( 'field_o' => 'first' ) );
		$this->save( array( 'field_o' => 'second' ) );
		$history = new OptionsHistory( new PluginSettings() );
		$entry   = $history->entries( 'option' )[0];
		$this->assertSame( 200, $this->call( 'POST', '/nf/v1/admin/objects/options/option/history/' . $entry['id'] . '/restore' )->get_status() );
		$this->assertSame( 'first', $this->values['option|field_o'] );
		$this->assertCount( 3, $history->entries( 'option' ) );
		$this->assertSame( 404, $this->call( 'POST', '/nf/v1/admin/objects/options/option/history/999999/restore' )->get_status() );
	}

	/**
	 * Visitors and users without the options capability cannot read or restore.
	 */
	public function test_permissions(): void {
		$this->boot();
		wp_set_current_user( 0 );
		$this->assertContains( $this->call( 'GET', '/nf/v1/admin/objects/options/option/history' )->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/nf/v1/admin/objects/options/option/history/1/restore' )->get_status() );
	}

	/**
	 * Turning the history off and deleting it leaves no rows; writes skip while the schema is behind.
	 */
	public function test_delete_all_and_schema_behind(): void {
		$this->boot();
		$this->save( array( 'field_o' => 'a' ) );
		$history = new OptionsHistory( new PluginSettings() );
		update_option( \NF\Install\Upgrader::OPTION, \NF\Install\Upgrader::SCHEMA_VERSION - 1 );
		$this->assertSame( 0, $history->record( 'option', 1, array( 'field_o' => array( 'label' => 'x', 'old' => 'a', 'new' => 'b' ) ) ) );
		$this->assertSame( array(), $history->entries( 'option' ) );
		update_option( \NF\Install\Upgrader::OPTION, \NF\Install\Upgrader::SCHEMA_VERSION );
		$this->assertSame( 1, $history->deleteAll() );
		$this->assertSame( array(), $history->entries( 'option' ) );
	}

	/**
	 * Settings: off by default, retention clamped.
	 */
	public function test_settings_sanitize(): void {
		$s = new PluginSettings();
		$this->assertSame( '0', $s->sanitize( array() )['options_history'] );
		$this->assertSame( '50', $s->sanitize( array() )['options_history_keep'] );
		$this->assertSame( '1000', $s->sanitize( array( 'options_history_keep' => '99999' ) )['options_history_keep'] );
		$this->assertSame( '1', $s->sanitize( array( 'options_history' => '1' ) )['options_history'] );
	}
}

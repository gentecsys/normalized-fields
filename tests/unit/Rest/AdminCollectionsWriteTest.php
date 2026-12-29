<?php
/**
 * Admin collection storage routes and repository (WP 4.2b).
 *
 * @package NF
 */

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Collections\CollectionRepository;
use NFields\Rest\AdminCollectionsController;

/**
 * Create, read, update, duplicate and delete database-held collections.
 */
class AdminCollectionsWriteTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Start with no stored definitions.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
	}

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		$this->reset_definitions();
		wp_set_current_user( 0 );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Server with the write routes, as an administrator.
	 *
	 * @param LocalRegistry|null $registry Registry.
	 * @return WP_REST_Server
	 */
	private function server( ?LocalRegistry $registry = null ): WP_REST_Server {
		global $wp_filter;
		foreach ( $wp_filter['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( is_array( $fn ) && $fn[0] instanceof AdminCollectionsController ) {
					remove_action( 'rest_api_init', $fn, $priority );
				}
			}
		}
		( new AdminCollectionsController( $registry ?? new LocalRegistry(), null, null, new CollectionRepository() ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		return rest_get_server();
	}

	/**
	 * Send a JSON request.
	 *
	 * @param WP_REST_Server      $server Server.
	 * @param string              $method Method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $body   Body.
	 * @return WP_REST_Response
	 */
	private function send( WP_REST_Server $server, string $method, string $route, array $body = array() ): WP_REST_Response {
		$req = new WP_REST_Request( $method, $route );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( (string) wp_json_encode( $body ) );
		return $server->dispatch( $req );
	}

	/**
	 * A valid body.
	 *
	 * @return array<string,mixed>
	 */
	private function body(): array {
		return array(
			'title'    => 'Event <b>x</b>',
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'event' ) ) ),
			'fields'   => array(
				array( 'name' => 'Price', 'label' => 'Price', 'type' => 'number' ),
				array(
					'label'      => 'Sessions',
					'name'       => 'sessions',
					'type'       => 'repeater',
					'sub_fields' => array( array( 'label' => 'L', 'name' => 'title', 'type' => 'text' ) ),
				),
			),
		);
	}

	/**
	 * Editors cannot write.
	 */
	public function test_refuses_non_admins(): void {
		$server = $this->server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->send( $server, 'POST', '/nfields/v1/admin/collections', $this->body() )->get_status() );
		wp_set_current_user( 0 );
		$this->assertContains( $this->send( $server, 'DELETE', '/nfields/v1/admin/collections/group_x' )->get_status(), array( 401, 403 ) );
	}

	/**
	 * Create sanitises, generates keys and survives a reload into the registry.
	 */
	public function test_create_stores_and_loads_into_the_registry(): void {
		$server = $this->server();
		$res    = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $this->body() );
		$this->assertSame( 201, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 'Event x', $data['title'] );
		$this->assertMatchesRegularExpression( '/^group_[a-z0-9]+$/', $data['key'] );
		$this->assertSame( 'Price', $data['fields'][0]['name'] );
		$this->assertMatchesRegularExpression( '/^field_[a-z0-9]+$/', $data['fields'][1]['sub_fields'][0]['key'] );
		$this->assertStringContainsString( 'no-store', $res->get_headers()['Cache-Control'] );

		$registry = new LocalRegistry();
		$registry->loadStored();
		$this->assertIsArray( $registry->group( $data['key'] ) );
		$this->assertSame( 'database', $registry->group( $data['key'] )['nfields_source'] );
		$this->assertCount( 2, $registry->fields( $data['key'] ) );
	}

	/**
	 * Bad input is refused.
	 */
	public function test_validation(): void {
		$server = $this->server();
		$this->assertSame( 400, $this->send( $server, 'POST', '/nfields/v1/admin/collections', array( 'title' => '' ) )->get_status() );
		$this->assertSame( 400, $this->send( $server, 'POST', '/nfields/v1/admin/collections', array( 'title' => 'A', 'key' => 'bad key' ) )->get_status() );
		$flex = $this->send( $server, 'POST', '/nfields/v1/admin/collections', array( 'title' => 'A', 'fields' => array( array( 'label' => 'L', 'name' => 'f', 'type' => 'flexible_content' ) ) ) );
		$this->assertSame( 400, $flex->get_status() );
		$this->assertSame( 'nfields_field_flexible', $flex->get_data()['code'] );
		$this->assertSame( 400, $this->send( $server, 'POST', '/nfields/v1/admin/collections', array( 'title' => 'A', 'fields' => array( array( 'name' => 'f' ) ) ) )->get_status() );
		foreach ( array( '', '   ', '<b></b>' ) as $blank ) {
			$unlabelled = $this->send( $server, 'POST', '/nfields/v1/admin/collections', array( 'title' => 'A', 'fields' => array( array( 'label' => $blank, 'name' => 'f', 'type' => 'relationship' ) ) ) );
			$this->assertSame( 'nfields_field_label', $unlabelled->get_data()['code'] ?? null, 'Blank label: ' . $blank );
		}
		$nested = $this->send( $server, 'POST', '/nfields/v1/admin/collections', array( 'title' => 'A', 'fields' => array( array( 'label' => 'G', 'name' => 'g', 'type' => 'group', 'sub_fields' => array( array( 'name' => 's', 'type' => 'text' ) ) ) ) ) );
		$this->assertSame( 'nfields_field_label', $nested->get_data()['code'] ?? null );
		$this->send( $server, 'POST', '/nfields/v1/admin/collections', array( 'title' => 'A', 'key' => 'group_dup' ) );
		$this->assertSame( 409, $this->send( $server, 'POST', '/nfields/v1/admin/collections', array( 'title' => 'B', 'key' => 'group_dup' ) )->get_status() );
	}

	/**
	 * Update replaces, show reads, delete removes, and missing keys give 404.
	 */
	public function test_update_show_delete(): void {
		$server = $this->server();
		$key    = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $this->body() )->get_data()['key'];
		$upd    = $this->send( $server, 'PUT', '/nfields/v1/admin/collections/' . $key, array( 'title' => 'Renamed', 'fields' => array() ) );
		$this->assertSame( 200, $upd->get_status() );
		$this->assertSame( $key, $upd->get_data()['key'] );
		$this->assertSame( 'Renamed', $this->send( $server, 'GET', '/nfields/v1/admin/collections/' . $key )->get_data()['title'] );
		$this->assertSame( 200, $this->send( $server, 'DELETE', '/nfields/v1/admin/collections/' . $key )->get_status() );
		$this->assertSame( 404, $this->send( $server, 'GET', '/nfields/v1/admin/collections/' . $key )->get_status() );
		$this->assertSame( 404, $this->send( $server, 'PUT', '/nfields/v1/admin/collections/group_none', array( 'title' => 'x' ) )->get_status() );
	}

	/**
	 * Changing a field's type is allowed. When values saved under the old type would go, the save asks for a
	 * confirmation (409 with the counts); confirmed, the field moves to its new storage and the old values are gone.
	 * A field with no values changes without asking.
	 */
	public function test_type_change_confirms_then_clears_old_values(): void {
		$server = $this->server();
		$group  = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $this->body() )->get_data();
		$price  = $group['fields'][0];
		( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $price );
		$def = \NFields\Plugin::fields()->byKey( $price['key'] );
		$this->assertSame( \NFields\Storage\DataTable::Dec, $def->table );
		$post = self::factory()->post->create();
		// A plain insert, not Store::set(), which commits the test transaction.
		nfields_db()->execute( 'INSERT INTO ' . nfields_db()->table( 'nfields_dec' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)', array( \NFields\Storage\ObjectType::Post->value, $post, $def->id, '12.5' ) );
		$this->assertSame( 1, \NFields\Plugin::retype()->valueCount( $def ) );

		$moved                      = $group;
		$moved['fields'][0]['type'] = 'text';
		$res                        = $this->send( $server, 'PUT', '/nfields/v1/admin/collections/' . $group['key'], $moved );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'nfields_field_type_change', $res->get_data()['code'] );
		$this->assertSame( 1, $res->get_data()['data']['fields'][0]['values'] );
		$this->assertSame( 'number', $this->send( $server, 'GET', '/nfields/v1/admin/collections/' . $group['key'] )->get_data()['fields'][0]['type'] );

		$req = new WP_REST_Request( 'PUT', '/nfields/v1/admin/collections/' . $group['key'] );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_query_params( array( 'confirm_type_change' => '1' ) );
		$req->set_body( (string) wp_json_encode( $moved ) );
		$res = $server->dispatch( $req );
		$this->assertSame( 200, $res->get_status() );
		$after = \NFields\Plugin::fields()->byKey( $price['key'] );
		$this->assertSame( \NFields\Storage\DataTable::Str, $after->table );
		$this->assertNotSame( $def->id, $after->id, 'A retyped field gets a new id; the old one is only purged.' );
		$this->assertSame( 0, (int) nfields_db()->select( 'SELECT COUNT(*) AS n FROM ' . nfields_db()->table( 'nfields_dec' ) . ' WHERE field_id = ?', array( $def->id ) )[0]['n'] );

		// No values: changes straight away.
		$moved['fields'][0]['type'] = 'number';
		$this->assertSame( 200, $this->send( $server, 'PUT', '/nfields/v1/admin/collections/' . $group['key'], $moved )->get_status() );
		$this->assertSame( \NFields\Storage\DataTable::Dec, \NFields\Plugin::fields()->byKey( $price['key'] )->table );
	}

	/**
	 * Turning Select multiple off warns with the number of values after the first, then keeps the first one.
	 */
	public function test_multiple_off_confirms_and_keeps_the_first_value(): void {
		$server                        = $this->server();
		$body                          = $this->body();
		$body['fields'][0]['type']     = 'select';
		$body['fields'][0]['multiple'] = 1;
		$body['fields'][0]['choices']  = array(
			'a' => 'A',
			'b' => 'B',
		);
		$group                         = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $body )->get_data();
		$field                         = $group['fields'][0];
		( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $field );
		$def = \NFields\Plugin::fields()->byKey( $field['key'] );
		$this->assertTrue( $def->multi );
		$post = self::factory()->post->create();
		foreach ( array( 'b', 'a' ) as $position => $value ) {
			nfields_db()->execute( 'INSERT INTO ' . nfields_db()->table( 'nfields_str' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, ?, ?)', array( \NFields\Storage\ObjectType::Post->value, $post, $def->id, $position, $value ) );
		}
		$group['fields'][0]['multiple'] = 0;
		$path                           = '/nfields/v1/admin/collections/' . $group['key'];
		$res                            = $this->send( $server, 'PUT', $path, $group );
		$this->assertSame( 409, $res->get_status() );
		$this->assertStringContainsString( 'first saved value', $res->get_data()['message'] );
		$this->assertSame( 1, $res->get_data()['data']['fields'][0]['values'] );
		$this->assertTrue( $res->get_data()['data']['fields'][0]['flag'] );

		$req = new WP_REST_Request( 'PUT', $path );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_query_params( array( 'confirm_type_change' => '1' ) );
		$req->set_body( (string) wp_json_encode( $group ) );
		$this->assertSame( 200, $server->dispatch( $req )->get_status() );
		$after = \NFields\Plugin::fields()->byKey( $field['key'] );
		$this->assertSame( $def->id, $after->id );
		$this->assertFalse( $after->multi );
		$this->assertSame( array( 'b' ), array_column( nfields_db()->select( 'SELECT value FROM ' . nfields_db()->table( 'nfields_str' ) . ' WHERE field_id = ?', array( $def->id ) ), 'value' ) );

		// Turning it on again loses nothing and does not ask.
		$group['fields'][0]['multiple'] = 1;
		$this->assertSame( 200, $this->send( $server, 'PUT', $path, $group )->get_status() );
		$this->assertTrue( \NFields\Plugin::fields()->byKey( $field['key'] )->multi );
		$this->assertSame( 1, \NFields\Plugin::retype()->valueCount( $after ) );
	}

	/**
	 * A type change within the same storage (number to range) also removes the values (owner: a field whose type
	 * changes loses its values); the field stays registered as it was.
	 */
	public function test_type_change_in_same_storage_clears_values(): void {
		$server = $this->server();
		$group  = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $this->body() )->get_data();
		$price  = $group['fields'][0];
		( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $price );
		$def  = \NFields\Plugin::fields()->byKey( $price['key'] );
		$post = self::factory()->post->create();
		nfields_db()->execute( 'INSERT INTO ' . nfields_db()->table( 'nfields_dec' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)', array( \NFields\Storage\ObjectType::Post->value, $post, $def->id, '7' ) );

		$ranged                      = $group;
		$ranged['fields'][0]['type'] = 'range';
		$res                         = $this->send( $server, 'PUT', '/nfields/v1/admin/collections/' . $group['key'], $ranged );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 1, $res->get_data()['data']['fields'][0]['values'] );

		$req = new WP_REST_Request( 'PUT', '/nfields/v1/admin/collections/' . $group['key'] );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_query_params( array( 'confirm_type_change' => '1' ) );
		$req->set_body( (string) wp_json_encode( $ranged ) );
		$this->assertSame( 200, $server->dispatch( $req )->get_status() );
		$this->assertSame( 0, \NFields\Plugin::retype()->valueCount( $def ) );
		$this->assertSame( \NFields\Storage\DataTable::Dec, \NFields\Plugin::fields()->byKey( $price['key'] )->table );

		// Same type, new label: values stay.
		nfields_db()->execute( 'INSERT INTO ' . nfields_db()->table( 'nfields_dec' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)', array( \NFields\Storage\ObjectType::Post->value, $post, $def->id, '8' ) );
		$ranged['fields'][0]['label'] = 'Price (EUR)';
		$this->assertSame( 200, $this->send( $server, 'PUT', '/nfields/v1/admin/collections/' . $group['key'], $ranged )->get_status() );
		$this->assertSame( 1, \NFields\Plugin::retype()->valueCount( $def ) );
	}

	/**
	 * Renaming a registered field renames it in the field map at once; its values stay.
	 */
	public function test_rename_keeps_values(): void {
		$server = $this->server();
		$group  = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $this->body() )->get_data();
		$price  = $group['fields'][0];
		( new \NFields\Acf\FieldRegistrar( \NFields\Plugin::fields() ) )->ensure( $price );
		$def  = \NFields\Plugin::fields()->byKey( $price['key'] );
		$post = self::factory()->post->create();
		nfields_db()->execute( 'INSERT INTO ' . nfields_db()->table( 'nfields_dec' ) . ' (object_type, object_id, field_id, row_id, position, value) VALUES (?, ?, ?, 0, 0, ?)', array( \NFields\Storage\ObjectType::Post->value, $post, $def->id, '9' ) );

		$renamed                       = $group;
		$renamed['fields'][0]['label'] = 'Cost';
		$renamed['fields'][0]['name']  = 'cost';
		$this->assertSame( 200, $this->send( $server, 'PUT', '/nfields/v1/admin/collections/' . $group['key'], $renamed )->get_status() );
		$after = \NFields\Plugin::fields()->byKey( $price['key'] );
		$this->assertSame( 'cost', $after->name );
		$this->assertSame( $def->id, $after->id );
		$this->assertSame( 1, \NFields\Plugin::retype()->valueCount( $after ) );
	}

	/**
	 * Duplicate gets a new key, new field keys, a copy title and is inactive.
	 */
	public function test_duplicate(): void {
		$server = $this->server();
		$orig   = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $this->body() )->get_data();
		$res    = $this->send( $server, 'POST', '/nfields/v1/admin/collections/' . $orig['key'] . '/duplicate' );
		$this->assertSame( 201, $res->get_status() );
		$copy = $res->get_data();
		$this->assertNotSame( $orig['key'], $copy['key'] );
		$this->assertNotSame( $orig['fields'][0]['key'], $copy['fields'][0]['key'] );
		$this->assertNotSame( $orig['fields'][1]['sub_fields'][0]['key'], $copy['fields'][1]['sub_fields'][0]['key'] );
		$this->assertFalse( $copy['active'] );
		$this->assertStringEndsWith( '(copy)', $copy['title'] );
	}

	/**
	 * A copy's conditional logic and clone references name the copy's own new field keys.
	 */
	public function test_duplicate_remaps_conditions_and_clone_references(): void {
		$server = $this->server();
		$body   = array(
			'title'    => 'Event',
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'event' ) ) ),
			'fields'   => array(
				array( 'key' => 'field_pricekey', 'name' => 'price', 'label' => 'Price', 'type' => 'number' ),
				array(
					'key'        => 'field_sessionskey',
					'label'      => 'Sessions',
					'name'       => 'sessions',
					'type'       => 'repeater',
					'collapsed'  => 'field_titlekey',
					'sub_fields' => array(
						array(
							'key'               => 'field_titlekey',
							'label'             => 'L',
							'name'              => 'title',
							'type'              => 'text',
							'conditional_logic' => array( array( array( 'field' => 'field_pricekey', 'operator' => '==', 'value' => '1' ) ) ),
						),
					),
				),
				array(
					'label'             => 'Extra',
					'name'              => 'extra',
					'type'              => 'text',
					'conditional_logic' => array( array( array( 'field' => 'field_sessionskey', 'operator' => '!=empty' ), array( 'field' => 'field_other', 'operator' => '==', 'value' => 'x' ) ) ),
					'clone'             => array( 'field_pricekey', 'group_elsewhere' ),
				),
			),
		);
		$orig   = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $body );
		$this->assertSame( 201, $orig->get_status() );
		$orig = $orig->get_data();
		$copy = $this->send( $server, 'POST', '/nfields/v1/admin/collections/' . $orig['key'] . '/duplicate' )->get_data();
		$f    = $copy['fields'];
		$this->assertSame( $f[0]['key'], $f[1]['sub_fields'][0]['conditional_logic'][0][0]['field'] );
		$this->assertSame( $f[1]['sub_fields'][0]['key'], $f[1]['collapsed'] );
		$this->assertSame( $f[1]['key'], $f[2]['conditional_logic'][0][0]['field'] );
		$this->assertSame( 'field_other', $f[2]['conditional_logic'][0][1]['field'] );
		$this->assertSame( array( $f[0]['key'], 'group_elsewhere' ), $f[2]['clone'] );
		$this->assertNotSame( 'field_pricekey', $f[0]['key'] );
	}

	/**
	 * The list shows inactive stored collections (a fresh copy is inactive), marked inactive.
	 */
	public function test_index_lists_inactive_stored_collections(): void {
		$server = $this->server();
		$orig   = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $this->body() )->get_data();
		$copy   = $this->send( $server, 'POST', '/nfields/v1/admin/collections/' . $orig['key'] . '/duplicate' )->get_data();
		$list   = $this->send( $server, 'GET', '/nfields/v1/admin/collections' )->get_data()['collections'];
		$by_key = array_column( $list, null, 'key' );
		$this->assertArrayHasKey( $copy['key'], $by_key );
		$this->assertFalse( $by_key[ $copy['key'] ]['active'] );
		$this->assertSame( 'database', $by_key[ $copy['key'] ]['source'] );
		$this->assertSame( 'nfields', $by_key[ $copy['key'] ]['owner'] );
		$this->assertSame( count( $copy['fields'] ), $by_key[ $copy['key'] ]['field_count'] );
		$this->assertCount( 1, array_filter( $list, static fn( $c ) => $c['key'] === $orig['key'] ) );
	}

	/**
	 * Choice values keep their keys; markup is stripped from labels and instructions.
	 */
	public function test_choices_keep_keys_and_settings_are_sanitised(): void {
		$server = $this->server();
		$body   = array(
			'title'  => 'C',
			'fields' => array(
				array(
					'label'        => 'Colour',
					'name'         => 'colour',
					'type'         => 'select',
					'instructions' => 'Pick<script>alert(1)</script>',
					'choices'      => array( 'dark-blue' => 'Dark <b>blue</b>', 'col-md-6' => 'Six' ),
				),
			),
		);
		$data   = $this->send( $server, 'POST', '/nfields/v1/admin/collections', $body )->get_data();
		$f      = $data['fields'][0];
		$this->assertSame( array( 'dark-blue', 'col-md-6' ), array_keys( $f['choices'] ) );
		$this->assertStringNotContainsString( '<', $f['choices']['dark-blue'] );
		$this->assertStringNotContainsString( '<script', $f['instructions'] );
	}

	/**
	 * Field keys are kept on update, bad keys, duplicate keys and unknown types are refused.
	 */
	public function test_field_keys_and_types(): void {
		$server = $this->server();
		$route  = '/nfields/v1/admin/collections';
		$first  = $this->send( $server, 'POST', $route, $this->body() )->get_data();
		$key    = $first['key'];
		$fkey   = $first['fields'][0]['key'];
		$upd    = $this->send( $server, 'PUT', $route . '/' . $key, array( 'title' => 'Kept', 'fields' => $first['fields'] ) );
		$this->assertSame( 200, $upd->get_status() );
		$this->assertSame( $fkey, $upd->get_data()['fields'][0]['key'] );

		$bad = $this->send( $server, 'PUT', $route . '/' . $key, array( 'title' => 'x', 'fields' => array( array( 'label' => 'L', 'key' => 'Bad Key', 'name' => 'a', 'type' => 'text' ) ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'nfields_field_key', $bad->get_data()['code'] );

		$dup = $this->send(
			$server,
			'PUT',
			$route . '/' . $key,
			array(
				'title'  => 'x',
				'fields' => array(
					array( 'label' => 'L', 'key' => 'field_same', 'name' => 'a', 'type' => 'text' ),
					array( 'label' => 'L', 'key' => 'field_x', 'name' => 'g', 'type' => 'group', 'sub_fields' => array( array( 'label' => 'L', 'key' => 'field_same', 'name' => 'b', 'type' => 'text' ) ) ),
				),
			)
		);
		$this->assertSame( 'nfields_field_key_duplicate', $dup->get_data()['code'] );

		$type = $this->send( $server, 'PUT', $route . '/' . $key, array( 'title' => 'x', 'fields' => array( array( 'name' => 'a', 'type' => 'nope' ) ) ) );
		$this->assertSame( 400, $type->get_status() );
		$this->assertSame( 'nfields_field_type_unknown', $type->get_data()['code'] );
	}

	/**
	 * A field key held by another collection gives 409, on create and on update.
	 */
	public function test_field_key_in_another_collection(): void {
		$server = $this->server();
		$route  = '/nfields/v1/admin/collections';
		$first  = $this->send( $server, 'POST', $route, $this->body() )->get_data();
		$clash  = array( array( 'label' => 'L', 'key' => $first['fields'][0]['key'], 'name' => 'a', 'type' => 'text' ) );
		$this->assertSame( 409, $this->send( $server, 'POST', $route, array( 'title' => 'Other', 'fields' => $clash ) )->get_status() );
		$other = $this->send( $server, 'POST', $route, array( 'title' => 'Other', 'fields' => array() ) )->get_data()['key'];
		$res   = $this->send( $server, 'PUT', $route . '/' . $other, array( 'title' => 'Other', 'fields' => $clash ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'nfields_field_key_taken', $res->get_data()['code'] );
	}

	/**
	 * Imports and duplicates repair bad keys and accept any type; only admin saves are strict.
	 */
	public function test_lenient_sanitizing_repairs_keys(): void {
		$input = array(
			'title'  => 'Imported',
			'fields' => array(
				array( 'label' => 'L', 'key' => 'field_Bad-Key', 'name' => 'a', 'type' => 'icon_picker' ),
				array( 'label' => 'L', 'key' => 'field_same', 'name' => 'b', 'type' => 'text' ),
				array( 'label' => 'L', 'key' => 'field_same', 'name' => 'c', 'type' => 'text' ),
			),
		);
		$group = ( new \NFields\Collections\CollectionSanitizer() )->sanitize( $input );
		$this->assertIsArray( $group );
		$keys = \NFields\Collections\CollectionSanitizer::fieldKeys( $group );
		$this->assertCount( 3, array_unique( $keys ) );
		$this->assertSame( 'icon_picker', $group['fields'][0]['type'] );
		$this->assertInstanceOf( \WP_Error::class, ( new \NFields\Collections\CollectionSanitizer() )->sanitize( $input, null, true ) );
	}

	/**
	 * The field cap is enforced.
	 */
	public function test_field_cap(): void {
		$server = $this->server();
		$fields = array_fill( 0, 501, array( 'label' => 'L', 'name' => 'f', 'type' => 'text' ) );
		$res    = $this->send( $server, 'POST', '/nfields/v1/admin/collections', array( 'title' => 'Big', 'fields' => $fields ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'nfields_collection_too_big', $res->get_data()['code'] );
	}

	/**
	 * Without a repository the write routes do not exist.
	 */
	public function test_no_write_routes_without_repository(): void {
		global $wp_filter;
		foreach ( $wp_filter['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( is_array( $fn ) && $fn[0] instanceof AdminCollectionsController ) {
					remove_action( 'rest_api_init', $fn, $priority );
				}
			}
		}
		( new AdminCollectionsController( new LocalRegistry() ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = $this->send( rest_get_server(), 'POST', '/nfields/v1/admin/collections', array( 'title' => 'x' ) );
		$this->assertSame( 404, $res->get_status() );
		$this->assertNull( ( new CollectionRepository() )->get( 'group_x' ) );
		$this->assertSame( array(), ( new CollectionRepository() )->all() );
	}

	/**
	 * Create an ACF field group with fields as ACF's database posts.
	 *
	 * @param string $key Group key.
	 * @return int[] Post IDs: group, field, sub-field.
	 */
	private function acfGroup( string $key ): array {
		$group  = self::factory()->post->create(
			array(
				'post_type'    => 'acf-field-group',
				'post_status'  => 'publish',
				'post_title'   => 'Books',
				'post_name'    => $key,
				'post_content' => serialize( array( 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'book' ) ) ) ) ),
			)
		);
		$series = self::factory()->post->create(
			array(
				'post_type'    => 'acf-field',
				'post_status'  => 'publish',
				'post_title'   => 'Chapters',
				'post_name'    => 'field_adopt_series',
				'post_excerpt' => 'chapters',
				'post_parent'  => $group,
				'post_content' => serialize( array( 'type' => 'repeater', 'label' => 'Chapters' ) ),
			)
		);
		$sub    = self::factory()->post->create(
			array(
				'post_type'    => 'acf-field',
				'post_status'  => 'publish',
				'post_title'   => 'Heading',
				'post_name'    => 'field_adopt_heading',
				'post_excerpt' => 'heading',
				'post_parent'  => $series,
				'post_content' => serialize( array( 'type' => 'text', 'label' => 'Heading' ) ),
			)
		);
		return array( $group, $series, $sub );
	}

	/**
	 * Adopting copies the group with the same keys and trashes the ACF posts.
	 */
	public function test_adopt_copies_keys_and_trashes_the_posts(): void {
		$ids    = $this->acfGroup( 'group_adopt' );
		$server = $this->server();
		$res    = $this->send( $server, 'POST', '/nfields/v1/admin/collections/group_adopt/adopt' );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 'group_adopt', $data['key'] );
		$this->assertSame( 'field_adopt_series', $data['fields'][0]['key'] );
		$this->assertSame( 'chapters', $data['fields'][0]['name'] );
		$this->assertSame( 'field_adopt_heading', $data['fields'][0]['sub_fields'][0]['key'] );
		$this->assertNotNull( ( new CollectionRepository() )->get( 'group_adopt' ) );
		foreach ( $ids as $id ) {
			$this->assertSame( 'trash', get_post_status( $id ) );
		}
		$this->assertSame( 409, $this->send( $server, 'POST', '/nfields/v1/admin/collections/group_adopt/adopt' )->get_status() );
	}

	/**
	 * Groups ACF does not hold in the database, or held by someone else, are refused; so are non-admins.
	 */
	public function test_adopt_refuses_other_groups_and_editors(): void {
		$server = $this->server();
		$this->assertSame( 404, $this->send( $server, 'POST', '/nfields/v1/admin/collections/group_code_only/adopt' )->get_status() );
		$this->assertNull( ( new CollectionRepository() )->get( 'group_code_only' ) );
		$this->acfGroup( 'group_adopt2' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->send( $server, 'POST', '/nfields/v1/admin/collections/group_adopt2/adopt' )->get_status() );
		$this->assertNull( ( new CollectionRepository() )->get( 'group_adopt2' ) );
	}

	/**
	 * A field key used by another stored collection stops the move and leaves the posts alone.
	 */
	public function test_adopt_refuses_a_taken_field_key(): void {
		$ids    = $this->acfGroup( 'group_adopt3' );
		$server = $this->server();
		( new CollectionRepository() )->save( array( 'key' => 'group_other', 'title' => 'Other', 'fields' => array( array( 'key' => 'field_adopt_heading', 'name' => 'x', 'type' => 'text' ) ) ) );
		$this->assertSame( 409, $this->send( $server, 'POST', '/nfields/v1/admin/collections/group_adopt3/adopt' )->get_status() );
		$this->assertSame( 'publish', get_post_status( $ids[0] ) );
		$this->assertNull( ( new CollectionRepository() )->get( 'group_adopt3' ) );
	}

	/**
	 * Stored ACF groups are labelled as held by ACF.
	 */
	public function test_stored_acf_groups_are_labelled_acf(): void {
		$this->acfGroup( 'group_adopt4' );
		$groups = ( new \NFields\Migration\StoredDefinitions() )->groups();
		$by     = array_column( $groups, null, 'key' );
		$this->assertSame( 'acf', $by['group_adopt4']['nfields_source'] );
	}

	/**
	 * With ACF active the controller has no repository: no adopt route.
	 */
	public function test_no_adopt_route_without_repository(): void {
		$ids = $this->acfGroup( 'group_adopt5' );
		global $wp_filter;
		foreach ( $wp_filter['rest_api_init']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'];
				if ( is_array( $fn ) && $fn[0] instanceof AdminCollectionsController ) {
					remove_action( 'rest_api_init', $fn, $priority );
				}
			}
		}
		( new AdminCollectionsController( new LocalRegistry(), null, null, null ) )->register();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 404, $this->send( rest_get_server(), 'POST', '/nfields/v1/admin/collections/group_adopt5/adopt' )->get_status() );
		$this->assertSame( 'publish', get_post_status( $ids[0] ) );
	}

	/**
	 * A group registered in code (no ACF posts) is refused and nothing is stored.
	 */
	public function test_adopt_refuses_code_registered_group(): void {
		$registry = new LocalRegistry();
		$registry->addGroup( array( 'key' => 'group_in_code', 'title' => 'Code', 'fields' => array( array( 'key' => 'field_in_code', 'name' => 'c', 'type' => 'text' ) ) ) );
		$server = $this->server( $registry );
		$this->assertSame( 404, $this->send( $server, 'POST', '/nfields/v1/admin/collections/group_in_code/adopt' )->get_status() );
		$this->assertNull( ( new CollectionRepository() )->get( 'group_in_code' ) );
	}

	/**
	 * The list reports a stored ACF group with source "acf", and the adopted copy keeps the field keys, so saved values stay attached.
	 */
	public function test_list_source_and_keys_stay_after_adopt(): void {
		$this->acfGroup( 'group_adopt6' );
		$registry = new LocalRegistry();
		$registry->addGroup( ( new \NFields\Migration\StoredDefinitions() )->groups()[0] );
		$server = $this->server( $registry );
		$by     = array_column( $this->send( $server, 'GET', '/nfields/v1/admin/collections' )->get_data()['collections'], null, 'key' );
		$this->assertSame( 'acf', $by['group_adopt6']['source'] );
		$data = $this->send( $server, 'POST', '/nfields/v1/admin/collections/group_adopt6/adopt' )->get_data();
		$this->assertEqualsCanonicalizing( array( 'field_adopt_series', 'field_adopt_heading' ), \NFields\Collections\CollectionSanitizer::fieldKeys( $data ) );
	}

	/**
	 * A failed save returns 503 and trashes nothing.
	 */
	public function test_adopt_save_failure_returns_503_and_trashes_nothing(): void {
		$ids = $this->acfGroup( 'group_adopt7' );
		\NFields\Definitions\DefinitionReader::forget();
		\NFields\Definitions\DefinitionReader::useStore(
			// phpcs:disable Squiz.Commenting,Generic.Commenting,WordPress.NamingConventions.ValidVariableName,Generic.CodeAnalysis.UnusedFunctionParameter -- a store double that fails like an outage.
			new class() extends \NFields\Definitions\DefinitionStore {
				public function __construct() {}
				public function all( \NFields\Definitions\DefinitionKind $kind ): array {
					throw new \NFields\Backend\Pgsql\PgsqlUnavailableException( 'down' );
				}
				public function allActive(): array {
					throw new \NFields\Backend\Pgsql\PgsqlUnavailableException( 'down' );
				}
				public function version(): string {
					throw new \NFields\Backend\Pgsql\PgsqlUnavailableException( 'down' );
				}
				public function put( \NFields\Definitions\DefinitionKind $kind, string $key, array $settings, bool $active = true, ?int $updatedBy = null ): bool {
					return false;
				}
			}
			// phpcs:enable
		);
		$res = ( new \NFields\Collections\AcfAdopter( new CollectionRepository() ) )->adopt( 'group_adopt7' );
		\NFields\Definitions\DefinitionReader::useStore( null );
		$this->assertWPError( $res );
		$this->assertSame( 503, $res->get_error_data()['status'] );
		foreach ( $ids as $id ) {
			$this->assertSame( 'publish', get_post_status( $id ) );
		}
	}

	/**
	 * Capital letters in names stay when a group is moved and when the admin saves it.
	 */
	public function test_names_keep_their_case(): void {
		$ids = $this->acfGroup( 'group_adopt9' );
		wp_update_post(
			array(
				'ID'           => $ids[1],
				'post_excerpt' => 'heroRows',
			)
		);
		wp_update_post(
			array(
				'ID'           => $ids[2],
				'post_excerpt' => 'Heading-Text',
			)
		);
		$server = $this->server();
		$group  = $this->send( $server, 'POST', '/nfields/v1/admin/collections/group_adopt9/adopt' )->get_data();
		$saved  = $this->send( $server, 'PUT', '/nfields/v1/admin/collections/group_adopt9', $group )->get_data();
		foreach ( array( $group, $saved ) as $data ) {
			$this->assertSame( 'heroRows', $data['fields'][0]['name'] );
			$this->assertSame( 'Heading-Text', $data['fields'][0]['sub_fields'][0]['name'] );
		}
	}

	/**
	 * A group whose field name or key would be rewritten is refused, naming the fields, with nothing changed.
	 */
	public function test_adopt_refuses_names_the_sanitizer_would_change(): void {
		$ids = $this->acfGroup( 'group_adopt8' );
		wp_update_post(
			array(
				'ID'           => $ids[1],
				'post_excerpt' => 'Prénom field',
			)
		);
		$res = ( new \NFields\Collections\AcfAdopter( new CollectionRepository() ) )->adopt( 'group_adopt8' );
		$this->assertWPError( $res );
		$this->assertSame( 'nfields_adopt_names', $res->get_error_code() );
		$this->assertSame( 409, $res->get_error_data()['status'] );
		$this->assertStringContainsString( 'Prénom field', $res->get_error_message() );
		$this->assertNull( ( new CollectionRepository() )->get( 'group_adopt8' ) );
		foreach ( $ids as $id ) {
			$this->assertSame( 'publish', get_post_status( $id ) );
		}
	}
}

<?php
/**
 * The admin tools routes against a real ACF: scan, verify, port and verify again.
 *
 * @package NormalizedFields
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing

declare(strict_types=1);

use NF\Pivot\Pivot;
use NF\Plugin;
use NF\Storage\ObjectType;

/**
 * Values that only ACF holds are found by a verify, copied by a port and equal afterwards.
 */
class AdminToolsPortTest extends WP_UnitTestCase {

	/**
	 * Send a request and return its data.
	 *
	 * @param string              $method Method.
	 * @param string              $route  Route below admin/tools.
	 * @param array<string,mixed> $body   JSON body.
	 * @param int                 $status Expected status.
	 * @return array<string,mixed>
	 */
	private function send( string $method, string $route, array $body, int $status ): array {
		$request = new WP_REST_Request( $method, '/nf/v1/admin/tools/' . $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return $response->get_data();
	}

	/**
	 * Start an action, run its job to the end and return the status answer.
	 *
	 * @param string $action port or verify.
	 * @param string $group  Field group.
	 * @return array<string,mixed>
	 */
	private function run_action( string $action, string $group = 'group_nf_Tools' ): array {
		$id = $this->send( 'POST', 'port', array( 'action' => $action, 'group' => $group ), 202 )['id'];
		$this->assertSame( 'done', Plugin::jobs()->run( $id ) );
		$data = $this->send( 'GET', 'jobs/' . $id, array(), 200 );
		$this->assertSame( '', $data['error'] );
		return $data['state'];
	}

	/**
	 * The whole path: a field group with values on two post types, a term, a user, a comment and the options page.
	 */
	public function test_scan_verify_port_verify(): void {
		register_post_type( 'nf_tools', array( 'public' => true ) );
		$group = static fn( string $key, array $fields ): array => array(
			'key'      => $key,
			'title'    => $key,
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'nf_tools' ) ) ),
			'fields'   => $fields,
		);
		acf_add_local_field_group(
			$group(
				'group_nf_Tools',
				array(
					array( 'key' => 'field_nf_tools_n', 'name' => 'nf_tools_n', 'label' => 'Number', 'type' => 'number' ),
					array( 'key' => 'field_nf_tools_t', 'name' => 'nf_tools_t', 'label' => 'Text', 'type' => 'text' ),
				)
			)
		);
		acf_add_local_field_group( $group( 'group_nf_other', array( array( 'key' => 'field_nf_other', 'name' => 'nf_other', 'label' => 'Other', 'type' => 'text' ) ) ) );
		$posts   = self::factory()->post->create_many( 3, array( 'post_type' => 'nf_tools' ) );
		$page    = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$user    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$term    = self::factory()->category->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $page ) );
		// Plain meta, as ACF stored it before NF was there.
		$hold = static function ( string $kind, int $id, string $name, string $value, string $key ): void {
			add_metadata( $kind, $id, $name, $value );
			add_metadata( $kind, $id, '_' . $name, $key );
		};
		foreach ( $posts as $i => $id ) {
			$hold( 'post', $id, 'nf_tools_n', (string) ( 10 + $i ), 'field_nf_tools_n' );
			$hold( 'post', $id, 'nf_tools_t', 'text ' . $i, 'field_nf_tools_t' );
		}
		foreach ( array( array( 'post', $page ), array( 'term', $term ), array( 'user', $user ), array( 'comment', $comment ) ) as [ $kind, $id ] ) {
			$hold( $kind, $id, 'nf_tools_t', 'on a ' . $kind, 'field_nf_tools_t' );
		}
		update_option( 'options_nf_tools_t', 'on options' );
		update_option( '_options_nf_tools_t', 'field_nf_tools_t' );
		$hold( 'post', $page, 'nf_other', 'other', 'field_nf_other' );
		// The same name on another group's field, and a revision, are not this group's values.
		$stray = self::factory()->post->create();
		$hold( 'post', $stray, 'nf_tools_t', 'stray', 'field_of_another_group' );
		$revision = self::factory()->post->create( array( 'post_type' => 'revision', 'post_parent' => $page ) );
		$hold( 'post', $revision, 'nf_tools_t', 'old', 'field_nf_tools_t' );

		wp_set_current_user( $user );
		$GLOBALS['wp_rest_server'] = null;
		$this->assertContains( 'group_nf_Tools', array_column( $this->send( 'GET', 'scan', array(), 200 )['collections'], 'key' ) );
		$this->send( 'POST', 'port', array( 'action' => 'port', 'group' => 'group_nf_tools' ), 400 );

		$counts = array( 'post' => 4, 'term' => 1, 'user' => 1, 'comment' => 1, 'option' => 1 );
		$before = $this->run_action( 'verify' );
		$this->assertSame( array( $counts, 11 ), array( $before['counts'], $before['mismatches'] ) );
		$ported = $this->run_action( 'port' );
		$this->assertSame( array( $counts, 8, 11 ), array( $ported['counts'], $ported['objects'], $ported['values'] ) );
		$after = $this->run_action( 'verify' );
		$this->assertSame( array( 8, 0 ), array( $after['objects'], $after['mismatches'] ) );

		$store = Plugin::store();
		$this->assertSame(
			array( 'on a post', 'on a term', 'on a user', 'on a comment' ),
			array( $store->get( ObjectType::Post, $page, 'field_nf_tools_t' ), $store->get( ObjectType::Term, $term, 'field_nf_tools_t' ), $store->get( ObjectType::User, $user, 'field_nf_tools_t' ), $store->get( ObjectType::Comment, $comment, 'field_nf_tools_t' ) )
		);
		$this->assertNull( $store->get( ObjectType::Post, $stray, 'field_nf_tools_t' ) );
		$this->assertSame( array( 1, array( 'nf_other' ) ), array( $this->run_action( 'verify', 'group_nf_other' )['mismatches'], array_column( $this->run_action( 'verify', 'all' )['list'], 'field' ) ), 'The other group was not ported with it.' );

		$pivot = new Pivot( Plugin::db(), Plugin::fields(), $store );
		$set   = $pivot->findSetId( ObjectType::Post, 'nf_tools' );
		$this->assertNotNull( $set, 'A port started from the admin assigns slots, as the command does.' );
		$this->assertContains( 'field_nf_tools_n', array_column( $pivot->slots( $set ), 'key' ) );
		$this->assertSame( 10, (int) get_field( 'nf_tools_n', $posts[0] ) );
	}

	/**
	 * A field of a type NF does not know is flagged with ACF's own field list, and stays listed with its decision.
	 */
	public function test_switch_lists_and_decides(): void {
		acf_add_local_field_group(
			array(
				'key'      => 'group_nf_switch',
				'title'    => 'NF switch',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_nf_Switch_u', 'name' => 'nf_switch_u', 'label' => 'Unknown', 'type' => 'nf_unknown_type' ),
					array( 'key' => 'field_nf_switch_t', 'name' => 'nf_switch_t', 'label' => 'Text', 'type' => 'text' ),
				),
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['wp_rest_server'] = null;

		$find = static fn( array $data ): array => array_column( $data['collections'], null, 'key' )['group_nf_switch'];
		$now  = $find( $this->send( 'GET', 'switch', array(), 200 ) );
		$this->assertSame( array( 'field_nf_Switch_u' => array( 'type' ) ), array_column( $now['fields'], 'reasons', 'key' ) );
		$this->assertSame( array( 'undecided' ), $now['blockers'] );
		$now = $find( $this->send( 'POST', 'switch', array( 'field_key' => 'field_nf_Switch_u', 'decision' => 'unsupported' ), 200 ) );
		$this->assertSame( array( 'unsupported', array() ), array( $now['fields'][0]['decision'], $now['blockers'] ) );
	}
}

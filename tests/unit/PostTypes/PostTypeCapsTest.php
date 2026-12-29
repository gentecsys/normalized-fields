<?php
/**
 * Tests for the capabilities post types with their own capability names grant to roles.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

use NFields\PostTypes\PostTypeCaps;
use NFields\PostTypes\PostTypeRegistry;
use NFields\PostTypes\PostTypeValidator;

/**
 * Post type capability grants.
 */
class PostTypeCapsTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Clean the options and the roles.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( array( PostTypeRegistry::OPTION, PostTypeRegistry::COMPILED, PostTypeRegistry::FLUSH, PostTypeCaps::OPTION ) as $option ) {
			delete_option( $option );
		}
		$this->reset_definitions();
	}

	/**
	 * Take the grants back.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		PostTypeCaps::sync( array() );
		parent::tear_down();
	}

	/**
	 * Core capability types need no grants; a custom one does.
	 */
	public function test_custom_detection(): void {
		$this->assertFalse( PostTypeCaps::isCustom( 'post' ) );
		$this->assertFalse( PostTypeCaps::isCustom( 'page' ) );
		$this->assertTrue( PostTypeCaps::isCustom( 'book' ) );
		$this->assertContains( 'edit_books', PostTypeCaps::names( 'book' ) );
		$this->assertContains( 'publish_books', PostTypeCaps::names( 'book' ) );
		$this->assertNotContains( 'edit_book', PostTypeCaps::names( 'book' ) );
	}

	/**
	 * Administrator is always in the list, unknown roles are dropped and "own" uses the key.
	 */
	public function test_validator_roles(): void {
		$base = array(
			'key'              => 'nfbook',
			'singular'         => 'Book',
			'capability_own'   => true,
			'capability_roles' => array( 'editor', 'nonexistent' ),
		);
		$def  = PostTypeValidator::validate( $base, array(), array( 'roles' => static fn(): array => array( 'administrator', 'editor' ) ) );
		$this->assertSame( 'nfbook', $def['capability_type'] );
		$this->assertSame( array( 'administrator', 'editor' ), $def['capability_roles'] );
		$none = PostTypeValidator::validate( array( 'capability_roles' => array() ) + $base );
		$this->assertSame( array( 'administrator' ), $none['capability_roles'] );
	}

	/**
	 * Saving grants the ticked roles, a change takes back, and a delete takes back everything it granted.
	 */
	public function test_grant_change_and_delete(): void {
		$registry = new PostTypeRegistry();
		$def      = $registry->save(
			array(
				'key'              => 'nfbook',
				'singular'         => 'Book',
				'capability_own'   => true,
				'capability_roles' => array( 'editor' ),
			)
		);
		$this->assertIsArray( $def );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'edit_nfbooks' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'edit_nfbooks' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'edit_nfbooks' ) );

		$registry->save( array( 'capability_roles' => array() ), 'nfbook' );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'edit_nfbooks' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'edit_nfbooks' ) );

		$registry->save(
			array(
				'capability_type' => 'post',
				'capability_own'  => false,
			),
			'nfbook'
		);
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'edit_nfbooks' ) );
		$this->assertSame( array(), get_option( PostTypeCaps::OPTION ) );
	}

	/**
	 * A capability a person gave a role by hand is not taken back.
	 */
	public function test_manual_capability_kept(): void {
		get_role( 'author' )->add_cap( 'edit_nfbooks' );
		$registry = new PostTypeRegistry();
		$registry->save(
			array(
				'key'            => 'nfbook',
				'singular'       => 'Book',
				'capability_own' => true,
			)
		);
		$registry->delete( 'nfbook' );
		$this->assertTrue( get_role( 'author' )->has_cap( 'edit_nfbooks' ) );
		get_role( 'author' )->remove_cap( 'edit_nfbooks' );
	}

	/**
	 * A capability type that would produce WordPress's own capabilities is refused and never granted.
	 */
	public function test_core_capability_clash(): void {
		$this->assertTrue( PostTypeCaps::clashes( 'user' ) );
		$this->assertTrue( PostTypeCaps::clashes( 'plugin' ) );
		$this->assertTrue( PostTypeCaps::clashes( 'site' ), 'site would give delete_sites, a multisite network capability.' );
		$this->assertFalse( PostTypeCaps::clashes( 'book' ) );
		$def = PostTypeValidator::validate(
			array(
				'key'            => 'user',
				'singular'       => 'User',
				'capability_own' => true,
			)
		);
		$this->assertArrayHasKey( 'capability_type', $def->get_error_data()['errors'] );
		$this->assertSame( array(), PostTypeCaps::wanted( array( 'x' => array( 'capability_type' => 'plugin' ) ) ) );
	}

	/**
	 * Uninstall takes back exactly what was granted and leaves hand-given capabilities alone.
	 *
	 * @return void
	 */
	public function test_revoke_all_on_uninstall(): void {
		$editor = get_role( 'editor' );
		$editor->add_cap( 'edit_hand_given' );
		update_option(
			PostTypeCaps::OPTION,
			array(
				'administrator' => array( 'edit_nfrv_books' ),
				'editor'        => array( 'edit_nfrv_books' ),
				'no_such_role'  => array( 'edit_nfrv_books' ),
			)
		);
		get_role( 'administrator' )->add_cap( 'edit_nfrv_books' );
		$editor->add_cap( 'edit_nfrv_books' );
		PostTypeCaps::revokeAll();
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'edit_nfrv_books' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'edit_nfrv_books' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'edit_hand_given' ) );
		$this->assertFalse( get_option( PostTypeCaps::OPTION ) );
		$editor->remove_cap( 'edit_hand_given' );
	}

	/**
	 * The uninstall script loads the class on its own and revokes the grants.
	 *
	 * @return void
	 */
	public function test_uninstall_script_revokes(): void {
		get_role( 'editor' )->add_cap( 'edit_nfun_books' );
		update_option( PostTypeCaps::OPTION, array( 'editor' => array( 'edit_nfun_books' ) ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'normalized-fields/normalized-fields.php' );
		}
		$gone = array( 'nfields_ai_log', 'nfields_job_x', 'nfields_ai_undo_x_b0', 'nfields_ai_bulk_x' );
		foreach ( array_merge( $gone, array( 'nfields_mirror_fields' ) ) as $name ) {
			update_option( $name, array( 'x' ), false );
		}
		wp_schedule_single_event( time() + 60, 'nfields_run_job', array( 'x' ) );
		include dirname( __DIR__, 3 ) . '/uninstall.php';
		foreach ( $gone as $name ) {
			$this->assertFalse( get_option( $name ), $name );
		}
		$this->assertFalse( wp_next_scheduled( 'nfields_run_job', array( 'x' ) ) );
		$this->assertSame( array( 'x' ), get_option( 'nfields_mirror_fields' ), 'Settings that belong to the data stay.' );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'edit_nfun_books' ) );
		$this->assertFalse( get_option( PostTypeCaps::OPTION ) );
	}

	/**
	 * Own capabilities chosen in the editor reach the validator over REST, and the chosen role gets them.
	 *
	 * @return void
	 */
	public function test_own_capabilities_over_rest(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/nfields/v1/admin/post-types' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'key'              => 'nfrest_book',
					'singular'         => 'Book',
					'capability_own'   => true,
					'capability_roles' => array( 'editor' ),
				)
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'nfrest_book', $response->get_data()['capability_type'] );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'edit_nfrest_books' ) );
		( new PostTypeRegistry() )->delete( 'nfrest_book' );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'edit_nfrest_books' ) );
	}
}

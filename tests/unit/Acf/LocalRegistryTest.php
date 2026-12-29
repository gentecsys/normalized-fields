<?php
/**
 * LocalRegistry tests (WP 3.6a).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;

/**
 * Registry behaviour.
 */
class LocalRegistryTest extends WP_UnitTestCase {

	/**
	 * A registry with one group holding a text field and a Series with a sub-field.
	 *
	 * @return LocalRegistry
	 */
	private function sample(): LocalRegistry {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_a',
				'title'    => 'A',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'event' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_title', 'name' => 'subtitle', 'type' => 'text' ),
					array(
						'key'        => 'field_rep',
						'name'       => 'slots',
						'type'       => 'repeater',
						'sub_fields' => array( array( 'key' => 'field_time', 'name' => 'time', 'type' => 'text' ) ),
					),
				),
			)
		);
		return $r;
	}

	/**
	 * Groups register with ACF defaults and no inline fields.
	 */
	public function test_group_defaults() {
		$g = $this->sample()->group( 'group_a' );
		$this->assertSame( 'php', $g['local'] );
		$this->assertTrue( $g['active'] );
		$this->assertArrayNotHasKey( 'fields', $g );
		$this->assertFalse( $this->sample()->group( 'nope' ) );
		$this->assertFalse( ( new LocalRegistry() )->addGroup( array( 'title' => 'x' ) ) );
	}

	/**
	 * Fields link to their parent, keep order and fill sub_fields.
	 */
	public function test_fields_and_sub_fields() {
		$r      = $this->sample();
		$fields = $r->fields( 'group_a' );
		$this->assertSame( array( 'field_title', 'field_rep' ), array_column( $fields, 'key' ) );
		$this->assertSame( 'group_a', $fields[0]['parent'] );
		$this->assertSame( 'field_time', $fields[1]['sub_fields'][0]['key'] );
		$this->assertSame( 'field_rep', $r->field( 'field_time' )['parent'] );
		$this->assertSame( 'field_title', $r->field( 'subtitle' )['key'] );
		$this->assertFalse( $r->field( 'missing' ) );
	}

	/**
	 * Re-adding a group replaces its fields.
	 */
	public function test_readd_replaces_children() {
		$r = $this->sample();
		$r->addGroup( array( 'key' => 'group_a', 'title' => 'A', 'fields' => array( array( 'key' => 'field_new', 'name' => 'n', 'type' => 'text' ) ) ) );
		$this->assertSame( array( 'field_new' ), array_column( $r->fields( 'group_a' ), 'key' ) );
		$this->assertFalse( $r->field( 'field_time' ) );
	}

	/**
	 * Two fields sharing a name: the one added last is found by name, as in ACF's local store.
	 */
	public function test_same_name_last_added_wins() {
		$r = new LocalRegistry();
		$r->addField( array( 'key' => 'field_one', 'name' => 'dup', 'type' => 'text' ) );
		$r->addField( array( 'key' => 'field_two', 'name' => 'dup', 'type' => 'number' ) );
		$this->assertSame( 'field_two', $r->field( 'dup' )['key'] );
		$this->assertSame( 'field_one', $r->field( 'field_one' )['key'], 'Keys still find their own field.' );
	}

	/**
	 * A field added on its own attaches to a group by `parent`.
	 */
	public function test_add_field_standalone() {
		$r = $this->sample();
		$r->addField( array( 'key' => 'field_x', 'name' => 'x', 'type' => 'number', 'parent' => 'group_a', 'menu_order' => 5 ) );
		$this->assertSame( 'field_x', array_column( $r->fields( 'group_a' ), 'key' )[2] );
	}

	/**
	 * Children that were read already include a field added later, at any depth.
	 */
	public function test_fields_added_after_a_read() {
		$r = $this->sample();
		$this->assertCount( 1, $r->fields( 'group_a' )[1]['sub_fields'] );
		$this->assertCount( 1, $r->field( 'field_rep' )['sub_fields'] );
		$r->addField( array( 'key' => 'field_room', 'name' => 'room', 'type' => 'text', 'parent' => 'field_rep', 'menu_order' => 1 ) );
		$this->assertSame( array( 'field_time', 'field_room' ), array_column( $r->field( 'field_rep' )['sub_fields'], 'key' ) );
		$this->assertCount( 2, $r->fields( 'group_a' )[1]['sub_fields'] );
	}

	/**
	 * Location filter: == and != on screen params, no filter returns all.
	 */
	public function test_location_filter() {
		$r = $this->sample();
		$this->assertCount( 1, $r->groups() );
		$this->assertCount( 1, $r->groups( array( 'post_type' => 'event' ) ) );
		$this->assertCount( 0, $r->groups( array( 'post_type' => 'page' ) ) );
		$r->addGroup( array( 'key' => 'group_b', 'title' => 'B', 'location' => array( array( array( 'param' => 'post_type', 'operator' => '!=', 'value' => 'event' ) ) ) ) );
		$this->assertSame( array( 'group_b' ), array_column( $r->groups( array( 'post_type' => 'page' ) ), 'key' ) );
	}

	/**
	 * A registry with one group per location rule.
	 *
	 * @param array<string,array<int,string>> $rules Group key => array( param, operator, value ).
	 * @return LocalRegistry
	 */
	private function ruled( array $rules ): LocalRegistry {
		$r = new LocalRegistry();
		foreach ( $rules as $key => $rule ) {
			$r->addGroup(
				array(
					'key'      => $key,
					'title'    => $key,
					'location' => array( array( array( 'param' => $rule[0], 'operator' => $rule[1], 'value' => $rule[2] ) ) ),
				)
			);
		}
		return $r;
	}

	/**
	 * Keys of the groups matching a screen.
	 *
	 * @param LocalRegistry       $r      Registry.
	 * @param array<string,mixed> $screen Screen params.
	 * @return string[]
	 */
	private function keys( LocalRegistry $r, array $screen ): array {
		$keys = array_column( $r->groups( $screen ), 'key' );
		sort( $keys );
		return $keys;
	}

	/**
	 * A rule about another kind of object never matches, even with "is not equal to".
	 */
	public function test_rules_only_match_their_kind_of_screen() {
		$r = $this->ruled(
			array(
				'g_not_page' => array( 'post_type', '!=', 'page' ),
				'g_not_cat'  => array( 'taxonomy', '!=', 'category' ),
				'g_not_tag'  => array( 'taxonomy', '!=', 'post_tag' ),
				'g_comment'  => array( 'comment', '==', 'comment' ),
				'g_options'  => array( 'options_page', '==', 'acf-options' ),
				'g_all_user' => array( 'user_form', '==', 'all' ),
				'g_editor'   => array( 'user_role', '==', 'editor' ),
			)
		);
		$this->assertSame( array( 'g_not_page' ), $this->keys( $r, array( 'post_type' => 'post' ) ) );
		$this->assertSame( array(), $this->keys( $r, array( 'post_type' => 'page' ) ) );
		$this->assertSame( array( 'g_not_tag' ), $this->keys( $r, array( 'taxonomy' => 'category' ) ) );
		$this->assertSame( array( 'g_comment' ), $this->keys( $r, array( 'comment' => 'comment' ) ) );
		$this->assertSame( array( 'g_options' ), $this->keys( $r, array( 'options_page' => 'acf-options' ) ) );
		$this->assertSame( array(), $this->keys( $r, array( 'options_page' => 'other' ) ) );
		$this->assertSame(
			array( 'g_all_user', 'g_editor' ),
			$this->keys( $r, array( 'user_form' => 'edit', 'user_role' => 'editor' ) )
		);
		$this->assertSame( array( 'g_all_user' ), $this->keys( $r, array( 'user_form' => 'edit', 'user_role' => 'author' ) ) );
	}

	/**
	 * Menu and menu item rules match by menu id, theme location or `all`.
	 */
	public function test_menu_and_menu_item_rules() {
		$r = $this->ruled(
			array(
				'g_all_menus' => array( 'nav_menu', '==', 'all' ),
				'g_menu_7'    => array( 'nav_menu', '==', '7' ),
				'g_not_7'     => array( 'nav_menu_item', '!=', '7' ),
				'g_item_loc'  => array( 'nav_menu_item', '==', 'location/primary' ),
				'g_item_all'  => array( 'nav_menu_item', '==', 'all' ),
				'g_post'      => array( 'post_type', '==', 'post' ),
			)
		);
		$this->assertSame( array( 'g_all_menus', 'g_menu_7' ), $this->keys( $r, array( 'nav_menu' => '7' ) ) );
		$this->assertSame( array( 'g_all_menus' ), $this->keys( $r, array( 'nav_menu' => '8' ) ) );
		$this->assertSame(
			array( 'g_item_all', 'g_item_loc', 'g_not_7' ),
			$this->keys( $r, array( 'nav_menu_item' => array( '9', 'location/primary' ) ) )
		);
		$this->assertSame( array( 'g_item_all' ), $this->keys( $r, array( 'nav_menu_item' => array( '7' ) ) ) );
		$this->assertSame( array( 'g_post' ), $this->keys( $r, array( 'post_type' => 'post' ) ) );
	}

	/**
	 * `all` matches any taxonomy, role or comment, on that kind of screen only; `!=` with `all` never matches.
	 */
	public function test_all_matches_any_value() {
		$r = $this->ruled(
			array(
				'g_tax'     => array( 'taxonomy', '==', 'all' ),
				'g_tax_not' => array( 'taxonomy', '!=', 'all' ),
				'g_role'    => array( 'user_role', '==', 'all' ),
				'g_comment' => array( 'comment', '==', 'all' ),
			)
		);
		$this->assertSame( array( 'g_tax' ), $this->keys( $r, array( 'taxonomy' => 'category' ) ) );
		$this->assertSame( array( 'g_role' ), $this->keys( $r, array( 'user_form' => 'edit', 'user_role' => 'editor' ) ) );
		$this->assertSame( array( 'g_comment' ), $this->keys( $r, array( 'comment' => 'comment' ) ) );
		$this->assertSame( array(), $this->keys( $r, array( 'post_type' => 'post' ) ) );
	}

	/**
	 * The logged-in user's role is checked on every screen, and a post's page template on post screens.
	 */
	public function test_current_user_role_and_page_template() {
		$r = $this->ruled(
			array(
				'g_admin'     => array( 'current_user_role', '==', 'administrator' ),
				'g_not_admin' => array( 'current_user_role', '!=', 'administrator' ),
				'g_wide'      => array( 'page_template', '==', 'templates/wide.php' ),
				'g_default'   => array( 'page_template', '==', 'default' ),
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'g_admin' ), $this->keys( $r, array( 'taxonomy' => 'category' ) ) );
		$this->assertSame( array( 'g_admin' ), $this->keys( $r, array( 'comment' => 'comment' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array( 'g_not_admin' ), $this->keys( $r, array( 'options_page' => 'acf-options' ) ) );

		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( array( 'g_default', 'g_not_admin' ), $this->keys( $r, array( 'post_type' => 'page', 'post' => (string) $page ) ) );
		update_post_meta( $page, '_wp_page_template', 'templates/wide.php' );
		$this->assertSame( array( 'g_not_admin', 'g_wide' ), $this->keys( $r, array( 'post_type' => 'page', 'post' => (string) $page ) ) );
		// Without a post there is no template to check.
		$this->assertSame( array( 'g_not_admin' ), $this->keys( $r, array( 'post_type' => 'page' ) ) );
		wp_set_current_user( 0 );
	}

	/**
	 * The global functions delegate to the shared registry.
	 */
	public function test_global_functions() {
		if ( class_exists( 'ACF', false ) ) {
			$this->markTestSkipped( 'ACF owns these functions.' );
		}
		acf_add_local_field_group( array( 'key' => 'group_fn', 'title' => 'Fn', 'fields' => array( array( 'key' => 'field_fn', 'name' => 'fn', 'type' => 'text' ) ) ) );
		$this->assertSame( 'group_fn', acf_get_field_group( 'group_fn' )['key'] );
		$this->assertSame( 'field_fn', acf_get_fields( 'group_fn' )[0]['key'] );
		$this->assertSame( 'field_fn', acf_get_field( 'fn' )['key'] );
		$this->assertFalse( acf_get_fields( '' ) );
		$this->assertContains( 'group_fn', array_column( acf_get_field_groups(), 'key' ) );
	}

	/**
	 * Stored groups load when ACF is absent: active ones only, and never over a key already registered.
	 */
	public function test_load_stored_groups() {
		$field  = array(
			'key'  => 'field_st',
			'name' => 'stored_name',
			'type' => 'text',
		);
		$stored = array(
			array(
				'key'    => 'group_st',
				'title'  => 'Stored',
				'active' => true,
				'fields' => array( $field ),
			),
			array(
				'key'    => 'group_off',
				'title'  => 'Off',
				'active' => false,
				'fields' => array(),
			),
			array(
				'key'    => 'group_php',
				'title'  => 'From the database',
				'active' => true,
				'fields' => array(),
			),
		);
		$r      = new LocalRegistry( static fn(): array => $stored );
		$r->addGroup(
			array(
				'key'   => 'group_php',
				'title' => 'From PHP',
			)
		);
		$r->loadStored();
		$this->assertSame( 'Stored', $r->group( 'group_st' )['title'] );
		$this->assertSame( 'stored_name', $r->field( 'field_st' )['name'] );
		$this->assertSame( 'field_st', $r->field( 'stored_name' )['key'] );
		$this->assertFalse( $r->group( 'group_off' ) );
		$this->assertSame( 'From PHP', $r->group( 'group_php' )['title'] );
	}
}

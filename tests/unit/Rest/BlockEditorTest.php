<?php
/**
 * Block editor support for ACF-style blocks: the form route.
 *
 * @package NF
 */

/**
 * `GET nfields/v1/admin/blocks/{name}/form` and the block location param.
 */
class BlockEditorTest extends WP_UnitTestCase {

	/**
	 * Local registry state before the test, by property name.
	 *
	 * @var array<string,mixed>
	 */
	private array $registry = array();

	/**
	 * Skip when real ACF is loaded. Register a block and a collection placed on it.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		$local = NFields\Plugin::localRegistry();
		foreach ( array( 'groups', 'fields', 'aliases', 'children' ) as $name ) {
			$this->registry[ $name ] = ( new ReflectionProperty( $local, $name ) )->getValue( $local );
		}
		acf_add_local_field_group(
			array(
				'key'      => 'group_nfields_blockform',
				'title'    => 'Block form',
				'fields'   => array(
					array(
						'key'  => 'field_nfields_blockform_headline',
						'name' => 'nfields_blockform_headline',
						'type' => 'text',
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'block',
							'operator' => '==',
							'value'    => 'acf/nfields-blockform',
						),
					),
				),
			)
		);
		acf_register_block_type(
			array(
				'name'            => 'nfields-blockform',
				'title'           => 'Block form',
				'render_callback' => static function (): void {},
			)
		);
		rest_get_server();
	}

	/**
	 * Restore the registry and unregister the block.
	 */
	public function tear_down() {
		acf_unregister_block_type( 'nfields-blockform' );
		$local = NFields\Plugin::localRegistry();
		foreach ( $this->registry as $name => $value ) {
			( new ReflectionProperty( $local, $name ) )->setValue( $local, $value );
		}
		$this->registry = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * An editor gets the collection placed on the block, with its fields.
	 */
	public function test_form_lists_the_block_fields(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/blocks/acf/nfields-blockform/form' ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'acf/nfields-blockform', $data['name'] );
		$this->assertCount( 1, $data['collections'] );
		$this->assertSame( 'nfields_blockform_headline', $data['collections'][0]['fields'][0]['name'] );
	}

	/**
	 * A collection on a post type does not show up on the block, and a block is not a post screen.
	 */
	public function test_block_rule_matches_only_blocks(): void {
		$local = NFields\Plugin::localRegistry();
		$this->assertCount( 1, $local->groups( array( 'block' => 'acf/nfields-blockform' ) ) );
		$this->assertCount( 0, $local->groups( array( 'block' => 'acf/other' ) ) );
		$this->assertNotContains( 'group_nfields_blockform', array_column( $local->groups( array( 'post_type' => 'post' ) ), 'key' ) );
	}

	/**
	 * Unknown blocks answer 404 and visitors are refused.
	 */
	public function test_unknown_block_and_visitor(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$missing = rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/blocks/acf/none/form' ) );
		$this->assertSame( 404, $missing->get_status() );
		wp_set_current_user( 0 );
		$visitor = rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/blocks/acf/nfields-blockform/form' ) );
		$this->assertContains( $visitor->get_status(), array( 401, 403 ) );
	}

	/**
	 * Blocks rendered by NF are listed by name.
	 */
	public function test_names_lists_registered_blocks(): void {
		$this->assertContains( 'acf/nfields-blockform', NFields\Plugin::blocks()->names() );
	}
}

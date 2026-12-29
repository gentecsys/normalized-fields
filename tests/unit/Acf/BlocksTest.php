<?php
/**
 * ACF Blocks: registration and server rendering.
 *
 * @package NF
 */

/**
 * `acf_register_block_type()`, the render arguments and the block data `get_field()` reads.
 */
class BlocksTest extends WP_UnitTestCase {

	/**
	 * Block names registered by a test.
	 *
	 * @var string[]
	 */
	private array $names = array();

	/**
	 * Local registry state before the test, by property name.
	 *
	 * @var array<string,mixed>
	 */
	private array $registry = array();

	/**
	 * Skip when real ACF is loaded: it has its own blocks. Register the headline field in memory only.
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
				'key'      => 'group_nfields_blocks',
				'title'    => 'Blocks',
				'fields'   => array(
					array(
						'key'  => 'field_nfields_blocks_headline',
						'name' => 'nfields_blocks_headline',
						'type' => 'text',
					),
				),
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'nfields_blocks_none',
						),
					),
				),
			)
		);
	}

	/**
	 * Unregister the test blocks.
	 */
	public function tear_down() {
		foreach ( $this->names as $name ) {
			acf_unregister_block_type( $name );
		}
		if ( array() !== $this->registry ) {
			$local = NFields\Plugin::localRegistry();
			foreach ( $this->registry as $name => $value ) {
				( new ReflectionProperty( $local, $name ) )->setValue( $local, $value );
			}
			$this->registry = array();
		}
		parent::tear_down();
	}

	/**
	 * Register a block and keep its name for clean-up.
	 *
	 * @param array<string,mixed> $block Block type.
	 * @return array<string,mixed>
	 */
	private function block( array $block ): array {
		$this->names[] = $block['name'];
		$out           = acf_register_block_type( $block );
		$this->assertIsArray( $out );
		return $out;
	}

	/**
	 * Saved block data for the headline field.
	 *
	 * @param string $value Headline.
	 * @return array<string,string>
	 */
	private function data( string $value ): array {
		return array(
			'nfields_blocks_headline'  => $value,
			'_nfields_blocks_headline' => 'field_nfields_blocks_headline',
		);
	}

	/**
	 * Markup of one saved block.
	 *
	 * @param string              $name Block name.
	 * @param array<string,mixed> $data Block data.
	 * @return string
	 */
	private function markup( string $name, array $data ): string {
		return '<!-- wp:acf/' . $name . ' ' . wp_json_encode(
			array(
				'name' => 'acf/' . $name,
				'id'   => 'block_nfields_test',
				'data' => $data,
			)
		) . ' /-->';
	}

	/**
	 * Saved block content never picks the template or the callback: both come from the registration only.
	 */
	public function test_saved_block_cannot_choose_its_template(): void {
		$this->block(
			array(
				'name'            => 'nfields-test-fixed',
				'title'           => 'Fixed',
				'render_callback' => static function (): void {
					echo 'registered';
				},
			)
		);
		$saved = array(
			'name'            => 'acf/nfields-test-fixed',
			'data'            => array( 'render_template' => __FILE__ ),
			'render_template' => __FILE__,
			'render_callback' => 'phpinfo',
		);
		$this->assertSame( 'registered', trim( do_blocks( '<!-- wp:acf/nfields-test-fixed ' . wp_json_encode( $saved ) . ' /-->' ) ) );
	}

	/**
	 * Registration gives ACF's defaults and a WordPress block named `acf/<name>`.
	 */
	public function test_registration_defaults_and_wp_block(): void {
		$block = $this->block(
			array(
				'name'     => 'nfields-test-hero',
				'title'    => 'Hero',
				'keywords' => 'one two',
			)
		);
		$this->assertSame( 'acf/nfields-test-hero', $block['name'] );
		$this->assertSame( 'preview', $block['mode'] );
		$this->assertSame( array( 'one', 'two' ), $block['keywords'] );
		$this->assertTrue( $block['supports']['align'] );
		$this->assertTrue( acf_has_block_type( 'nfields-test-hero' ) );
		$this->assertSame( 'Hero', acf_get_block_type( 'acf/nfields-test-hero' )['title'] );
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'acf/nfields-test-hero' ) );
		$this->assertFalse( acf_register_block_type( array( 'title' => 'No name' ) ) );
	}

	/**
	 * The render callback gets ACF's arguments, and `get_field()` reads the block's data, not the post's.
	 */
	public function test_render_callback_reads_block_data(): void {
		$post_id = self::factory()->post->create();
		$seen    = array();
		$this->block(
			array(
				'name'            => 'nfields-test-cb',
				'title'           => 'Callback',
				'render_callback' => static function ( $block, $content, $is_preview, $pid ) use ( &$seen ) {
					$seen = array( $block['id'], $block['data'], $is_preview, $pid );
					echo '<p>' . esc_html( (string) get_field( 'nfields_blocks_headline' ) ) . '|' . esc_html( (string) get_field( 'nfields_blocks_headline', $pid ) ) . '</p>';
				},
			)
		);
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		$html = do_blocks( $this->markup( 'nfields-test-cb', $this->data( 'From the block' ) ) );
		$this->assertSame( '<p>From the block|</p>', $html );
		$this->assertSame( 'block_nfields_test', $seen[0] );
		$this->assertSame( 'From the block', $seen[1]['nfields_blocks_headline'] );
		$this->assertFalse( $seen[2] );
		$this->assertSame( $post_id, $seen[3] );
		$this->assertEmpty( get_field( 'nfields_blocks_headline' ) );
	}

	/**
	 * A block that saved no id gets an ACF-shaped one, so `get_field()` reads its data even for a field no group defines.
	 */
	public function test_block_without_id_serves_its_data(): void {
		$seen = array();
		$this->block(
			array(
				'name'            => 'nfields-test-noid',
				'title'           => 'No id',
				'render_callback' => static function ( $block ) use ( &$seen ) {
					$seen = array( $block['id'], \NFields\Acf\PostId::decode( $block['id'] )['type'] );
					echo esc_html( (string) get_field( 'nfields_blocks_free' ) );
				},
			)
		);
		$markup = '<!-- wp:acf/nfields-test-noid ' . wp_json_encode(
			array(
				'name' => 'acf/nfields-test-noid',
				'data' => array( 'nfields_blocks_free' => 'Free text' ),
			)
		) . ' /-->';
		$this->assertSame( 'Free text', do_blocks( $markup ) );
		$this->assertMatchesRegularExpression( '/^block_[a-f0-9]{32}$/', $seen[0] );
		$this->assertSame( 'block', $seen[1] );
	}

	/**
	 * A render template is included with the same variables.
	 */
	public function test_render_template(): void {
		$file = get_temp_dir() . 'nfields-block-template-' . wp_generate_password( 6, false ) . '.php';
		file_put_contents( $file, '<?php echo "T:" . esc_html( $block["name"] ) . ":" . esc_html( (string) get_field( "nfields_blocks_headline" ) ) . ":" . ( $is_preview ? "P" : "F" );' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->block(
			array(
				'name'            => 'nfields-test-tpl',
				'title'           => 'Template',
				'render_template' => $file,
			)
		);
		$html = do_blocks( $this->markup( 'nfields-test-tpl', $this->data( 'H' ) ) );
		wp_delete_file( $file );
		$this->assertSame( 'T:acf/nfields-test-tpl:H:F', $html );
	}

	/**
	 * A missing template prints nothing for a visitor; unregistering removes the WordPress block.
	 */
	public function test_missing_template_and_unregister(): void {
		$this->block(
			array(
				'name'            => 'nfields-test-missing',
				'title'           => 'Missing',
				'render_template' => 'no/such/template.php',
			)
		);
		$this->assertSame( '', do_blocks( $this->markup( 'nfields-test-missing', array() ) ) );
		acf_unregister_block_type( 'nfields-test-missing' );
		$this->assertFalse( acf_has_block_type( 'nfields-test-missing' ) );
		$this->assertFalse( WP_Block_Type_Registry::get_instance()->is_registered( 'acf/nfields-test-missing' ) );
	}

	/**
	 * The block.json `acf` key renders through the same path, with the template next to the block.json.
	 */
	public function test_block_json_acf_key(): void {
		$settings = NFields\Plugin::blocks()->metadataSettings(
			array(),
			array(
				'name'  => 'acf/nfields-test-json',
				'title' => 'Json',
				'file'  => '/theme/blocks/json/block.json',
				'acf'   => array(
					'mode'           => 'edit',
					'renderTemplate' => 'file:render.php',
				),
			)
		);

		$this->names[] = 'acf/nfields-test-json';
		$this->assertIsCallable( $settings['render_callback'] );
		$this->assertArrayHasKey( 'data', $settings['attributes'] );
		$type = acf_get_block_type( 'acf/nfields-test-json' );
		$this->assertSame( 'edit', $type['mode'] );
		$this->assertSame( '/theme/blocks/json/render.php', $type['render_template'] );
	}
}

<?php
/**
 * Block Bindings sources and attribute registry (WP 4.11a).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Generic.Formatting.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NFields\Acf\LocalRegistry;
use NFields\Bindings\Registry;
use NFields\Bindings\Source;
use NFields\Rest\Exposure;
use NFields\Rest\Headers;
use NFields\Rest\ObjectFieldsController;

/**
 * Bound blocks read what REST would show, no more.
 */
class BindingsTest extends WP_UnitTestCase {

	/**
	 * Values by "<acf id>|<field key>".
	 *
	 * @var array<string,mixed>
	 */
	private array $values = array();

	/**
	 * Reads made: field key, ACF ID, formatted.
	 *
	 * @var array<int,array{0:string,1:mixed,2:bool}>
	 */
	private array $reads = array();

	/**
	 * Reset state.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A source over a private registry and in-memory values.
	 */
	private function source(): Source {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_page',
				'title'    => 'Page',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_a', 'name' => 'a', 'type' => 'text', 'show_in_rest' => 1 ),
					array( 'key' => 'field_h', 'name' => 'h', 'type' => 'text' ),
					array(
						'key' => 'field_g', 'name' => 'g', 'type' => 'group', 'show_in_rest' => 1,
						'sub_fields' => array(
							array( 'key' => 'field_gu', 'name' => 'url', 'type' => 'text' ),
							array( 'key' => 'field_gt', 'name' => 'title', 'type' => 'text', 'show_in_rest' => 1 ),
						),
					),
					array(
						'key' => 'field_s', 'name' => 's', 'type' => 'repeater', 'show_in_rest' => 1,
						'sub_fields' => array(
							array( 'key' => 'field_t', 'name' => 't', 'type' => 'text', 'show_in_rest' => 1 ),
							array( 'key' => 'field_p', 'name' => 'p', 'type' => 'text' ),
						),
					),
				),
			)
		);
		$others = array(
			'group_term'    => array( 'taxonomy', 'category', 'field_ta', 'ta' ),
			'group_user'    => array( 'user_form', 'all', 'field_ua', 'ua' ),
			'group_comment' => array( 'comment', 'all', 'field_ca', 'ca' ),
			'group_option'  => array( 'options_page', 'acf-options', 'field_oa', 'oa' ),
		);
		foreach ( $others as $group => $o ) {
			$r->addGroup(
				array(
					'key'      => $group,
					'title'    => $group,
					'location' => array( array( array( 'param' => $o[0], 'operator' => '==', 'value' => $o[1] ) ) ),
					'fields'   => array( array( 'key' => $o[2], 'name' => $o[3], 'type' => 'text', 'show_in_rest' => 1 ) ),
				)
			);
		}
		$exposure = new Exposure();
		$objects  = new ObjectFieldsController( $r, $exposure, new Headers() );
		return new Source(
			$objects,
			$exposure,
			function ( string $key, mixed $id, bool $formatted ): mixed {
				$this->reads[] = array( $key, $id, $formatted );
				return $this->values[ $id . '|' . $key ] ?? $this->values[ '*|' . $key ] ?? null;
			}
		);
	}

	/**
	 * A block-like object with a context post.
	 *
	 * @param int $post_id Post ID.
	 */
	private function block( int $post_id ): object {
		return (object) array( 'context' => array( 'postId' => $post_id ) );
	}

	/**
	 * An exposed field reads by name and by key, on the context post.
	 */
	public function test_exposed_field_reads(): void {
		$id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_a' ] = 'hello';
		$source                            = $this->source();
		$this->assertSame( 'hello', $source->nfieldsValue( array( 'key' => 'a' ), $this->block( $id ), 'content' ) );
		$this->assertSame( 'hello', $source->nfieldsValue( array( 'key' => 'field_a', 'object' => 'post:' . $id ), null, 'content' ) );
		$this->assertSame( 'hello', $source->acfValue( array( 'key' => 'a', 'post' => $id ), null, 'content' ) );
	}

	/**
	 * A field without show_in_rest resolves to null.
	 */
	public function test_hidden_field_is_null(): void {
		$id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_h' ] = 'secret';
		$this->assertNull( $this->source()->nfieldsValue( array( 'key' => 'h' ), $this->block( $id ), 'content' ) );
	}

	/**
	 * Drafts and password-protected posts give nothing to a visitor.
	 */
	public function test_unreadable_objects_are_null(): void {
		$draft                             = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$locked                            = self::factory()->post->create( array( 'post_type' => 'page', 'post_password' => 'pw' ) );
		$this->values[ $draft . '|field_a' ]  = 'd';
		$this->values[ $locked . '|field_a' ] = 'l';
		$source                            = $this->source();
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'a' ), $this->block( $draft ), 'content' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'a' ), $this->block( $locked ), 'content' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'd', $source->nfieldsValue( array( 'key' => 'a' ), $this->block( $draft ), 'content' ) );
	}

	/**
	 * A Series sub-field reads by row; a hidden sub-field and a missing row give null.
	 */
	public function test_series_row_and_sub(): void {
		$id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_s' ] = array( array( 't' => 'one', 'p' => 'x' ), array( 't' => 'two', 'p' => 'y' ) );
		$source                            = $this->source();
		$this->assertSame( 'two', $source->nfieldsValue( array( 'key' => 's', 'row' => 1, 'sub' => 't' ), $this->block( $id ), 'content' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 's', 'row' => 0, 'sub' => 'p' ), $this->block( $id ), 'content' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 's', 'row' => 5, 'sub' => 't' ), $this->block( $id ), 'content' ) );
	}

	/**
	 * Image arrays give the part the attribute names.
	 */
	public function test_array_value_picks_attribute_part(): void {
		$id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_a' ] = array( 'ID' => 7, 'url' => 'https://example.test/a.jpg', 'alt' => 'An A' );
		$source                            = $this->source();
		$this->assertSame( 'https://example.test/a.jpg', $source->nfieldsValue( array( 'key' => 'a' ), $this->block( $id ), 'url' ) );
		$this->assertSame( '7', $source->nfieldsValue( array( 'key' => 'a' ), $this->block( $id ), 'id' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'a' ), $this->block( $id ), 'content' ) );
	}

	/**
	 * A hidden sub-field of an exposed group never reaches a bound attribute.
	 */
	public function test_hidden_group_subfield_does_not_leak(): void {
		$id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_g' ] = array( 'url' => 'https://secret.test', 'title' => 'ok' );
		$source                            = $this->source();
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'g' ), $this->block( $id ), 'url' ) );
		$this->assertSame( 'ok', $source->nfieldsValue( array( 'key' => 'g' ), $this->block( $id ), 'text' ) );
	}

	/**
	 * Both sources are registered with core.
	 */
	public function test_sources_registered(): void {
		$this->source()->registerSources();
		$this->assertNotNull( get_block_bindings_source( 'nfields/field' ) );
		$this->assertNotNull( get_block_bindings_source( 'acf/field' ) );
	}

	/**
	 * Attributes join core's supported list; unknown ones are refused.
	 */
	public function test_registry_adds_attributes(): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			$this->markTestSkipped( 'Needs WP_DEBUG for _doing_it_wrong().' );
		}
		register_block_type(
			'nfields-test/card',
			array( 'attributes' => array( 'title' => array( 'type' => 'string' ), 'price' => array( 'type' => 'string' ) ) )
		);
		$registry = new Registry();
		$this->assertTrue( $registry->bindable( 'nfields-test/card', array( 'title', 'price' ) ) );
		$this->assertSame( array( 'title', 'price' ), get_block_bindings_supported_attributes( 'nfields-test/card' ) );
		$this->setExpectedIncorrectUsage( 'nfields_register_bindable_attributes' );
		$this->assertFalse( $registry->bindable( 'nfields-test/card', array( 'nope' ) ) );
		$this->assertFalse( $registry->bindable( 'nfields-test/missing', array( 'title' ) ) );
		unregister_block_type( 'nfields-test/card' );
	}

	/**
	 * The block.json `nfields.bindable` key and the per-field filter.
	 */
	public function test_metadata_and_field_filter(): void {
		$registry = new Registry();
		$registry->fromMetadata( array( 'name' => 'nfields-test/meta', 'attributes' => array( 'img' => array( 'type' => 'string' ), 'url' => array( 'type' => 'string' ) ), 'nfields' => array( 'bindable' => array( 'img', 'url' ) ) ) );
		$this->assertSame( array( 'url' ), $registry->attributesFor( 'nfields-test/meta', array( 'type' => 'image' ) ) );
		add_filter( 'nfields/bindings/attributes', static fn( array $a ): array => array_merge( $a, array( 'extra' ) ) );
		$this->assertSame( array( 'img', 'url', 'extra' ), $registry->attributesFor( 'nfields-test/meta', array( 'type' => 'text' ) ) );
	}

	/**
	 * Terms, users, comments and options, through both sources and their ID conventions.
	 */
	public function test_other_targets(): void {
		$term    = self::factory()->category->create();
		$page    = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$author  = self::factory()->user->create();
		$nobody  = self::factory()->user->create();
		self::factory()->post->create( array( 'post_author' => $author ) );
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $page, 'comment_approved' => '1' ) );
		$hidden  = self::factory()->comment->create( array( 'comment_post_ID' => $page, 'comment_approved' => '0' ) );
		$this->values[ 'term_' . $term . '|field_ta' ]       = 'T';
		$this->values[ 'user_' . $author . '|field_ua' ]     = 'U';
		$this->values[ 'user_' . $nobody . '|field_ua' ]     = 'N';
		$this->values[ 'comment_' . $comment . '|field_ca' ] = 'C';
		$this->values[ 'comment_' . $hidden . '|field_ca' ]  = 'H';
		$this->values['*|field_oa']                          = 'O';
		$source = $this->source();

		$this->assertSame( 'T', $source->nfieldsValue( array( 'key' => 'ta', 'object' => 'term:' . $term ), null, 'content' ) );
		$this->assertSame( 'T', $source->acfValue( array( 'key' => 'ta', 'post' => 'term_' . $term ), null, 'content' ) );
		$this->assertSame( 'U', $source->nfieldsValue( array( 'key' => 'ua', 'object' => 'user:' . $author ), null, 'content' ) );
		$this->assertSame( 'U', $source->acfValue( array( 'key' => 'ua', 'post' => 'user_' . $author ), null, 'content' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'ua', 'object' => 'user:' . $nobody ), null, 'content' ), 'A user with no public posts is not listed to visitors.' );
		$this->assertSame( 'C', $source->nfieldsValue( array( 'key' => 'ca', 'object' => 'comment:' . $comment ), null, 'content' ) );
		$this->assertSame( 'C', $source->acfValue( array( 'key' => 'ca', 'post' => 'comment_' . $comment ), null, 'content' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'ca', 'object' => 'comment:' . $hidden ), null, 'content' ), 'An unapproved comment stays private.' );
		$this->assertSame( 'O', $source->nfieldsValue( array( 'key' => 'oa', 'object' => 'option' ), null, 'content' ) );
		$this->assertSame( 'O', $source->acfValue( array( 'key' => 'oa', 'post' => 'option' ), null, 'content' ) );
		$this->assertSame( 'O', $source->acfValue( array( 'key' => 'oa', 'post' => 'options' ), null, 'content' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'ta', 'object' => 'term:' . ( $term + 999 ) ), null, 'content' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'ta', 'object' => 'nonsense' ), null, 'content' ) );
	}

	/**
	 * `format: raw` reads unformatted; the default is formatted.
	 */
	public function test_raw_format(): void {
		$id                               = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_a' ] = 'v';
		$source                           = $this->source();
		$source->nfieldsValue( array( 'key' => 'a', 'format' => 'raw' ), $this->block( $id ), 'content' );
		$source->nfieldsValue( array( 'key' => 'a' ), $this->block( $id ), 'content' );
		$this->assertSame( array( false, true ), array_column( $this->reads, 2 ) );
	}

	/**
	 * Without a context post, `current` is the post being shown.
	 */
	public function test_current_falls_back_to_the_global_post(): void {
		$id                               = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_a' ] = 'here';
		$source                           = $this->source();
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'a' ), null, 'content' ) );
		$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertSame( 'here', $source->nfieldsValue( array( 'key' => 'a' ), null, 'content' ) );
		unset( $GLOBALS['post'] );
	}

	/**
	 * An image or file returned as an ID or URL gives the attachment's parts.
	 */
	public function test_image_id_and_url_give_parts(): void {
		$r = new LocalRegistry();
		$r->addGroup(
			array(
				'key'      => 'group_img',
				'title'    => 'Img',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ) ) ),
				'fields'   => array( array( 'key' => 'field_i', 'name' => 'i', 'type' => 'image', 'show_in_rest' => 1 ) ),
			)
		);
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$image = self::factory()->attachment->create_object( 'photo.jpg', $page, array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Photo' ) );
		update_post_meta( $image, '_wp_attachment_image_alt', 'A photo' );
		$value  = (string) $image;
		$source = new Source(
			new ObjectFieldsController( $r, new Exposure(), new Headers() ),
			new Exposure(),
			function () use ( &$value ) {
				return $value;
			}
		);
		$block = $this->block( $page );
		$this->assertSame( wp_get_attachment_url( $image ), $source->nfieldsValue( array( 'key' => 'i' ), $block, 'url' ) );
		$this->assertSame( 'A photo', $source->nfieldsValue( array( 'key' => 'i' ), $block, 'alt' ) );
		$this->assertSame( (string) $image, $source->nfieldsValue( array( 'key' => 'i' ), $block, 'id' ) );
		$value = (string) wp_get_attachment_url( $image );
		$this->assertSame( (string) $image, $source->nfieldsValue( array( 'key' => 'i' ), $block, 'id' ) );
		$this->assertSame( 'Photo', $source->nfieldsValue( array( 'key' => 'i' ), $block, 'title' ) );
		$value = 'https://elsewhere.test/x.jpg';
		$this->assertSame( 'https://elsewhere.test/x.jpg', $source->nfieldsValue( array( 'key' => 'i' ), $block, 'url' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'i' ), $block, 'alt' ) );
	}

	/**
	 * Visibility is worked out once per viewer and object in a request.
	 */
	public function test_visibility_is_cached_per_viewer(): void {
		$id                               = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$this->values[ $id . '|field_a' ] = 'd';
		$source                           = $this->source();
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'a' ), $this->block( $id ), 'content' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'd', $source->nfieldsValue( array( 'key' => 'a' ), $this->block( $id ), 'content' ) );
		wp_set_current_user( 0 );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		$this->assertNull( $source->nfieldsValue( array( 'key' => 'field_a' ), $this->block( $id ), 'content' ), 'The visitor\'s answer was kept for this request.' );
	}

	/**
	 * A core paragraph bound to a saved field renders what get_field() returns, through the plugin's own source.
	 */
	public function test_bound_paragraph_renders_the_saved_value(): void {
		$this->assertTrue( NFields\Plugin::standalone() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		NFields\Plugin::fields()->flush();
		acf_add_local_field_group(
			array(
				'key'      => 'group_nfb_render',
				'title'    => 'Bindings render',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_nfb_text', 'name' => 'nfb_text', 'type' => 'text', 'show_in_rest' => 1 ),
					array( 'key' => 'field_nfb_secret', 'name' => 'nfb_secret', 'type' => 'text' ),
				),
			)
		);
		if ( null === get_block_bindings_source( 'nfields/field' ) ) {
			$exposure = new Exposure();
			( new Source( new ObjectFieldsController( NFields\Plugin::localRegistry(), $exposure, new Headers() ), $exposure ) )->registerSources();
		}
		$id = self::factory()->post->create();
		$this->assertTrue( update_field( 'field_nfb_text', 'Bound & saved', $id ) );
		update_field( 'field_nfb_secret', 'not for visitors', $id );
		wp_set_current_user( 0 );

		$render = static function ( string $source, array $args ) use ( $id ): string {
			$attrs  = array( 'metadata' => array( 'bindings' => array( 'content' => array( 'source' => $source, 'args' => $args ) ) ) );
			$parsed = parse_blocks( '<!-- wp:paragraph ' . wp_json_encode( $attrs ) . ' --><p>fallback</p><!-- /wp:paragraph -->' )[0];
			return ( new WP_Block( $parsed, array( 'postId' => $id, 'postType' => 'post' ) ) )->render();
		};
		$expected = get_field( 'nfb_text', $id );
		$this->assertSame( 'Bound & saved', $expected );
		$this->assertStringContainsString( esc_html( $expected ), $render( 'nfields/field', array( 'key' => 'nfb_text' ) ) );
		$this->assertStringContainsString( esc_html( $expected ), $render( 'acf/field', array( 'key' => 'nfb_text' ) ) );
		$hidden = $render( 'nfields/field', array( 'key' => 'nfb_secret' ) );
		$this->assertStringNotContainsString( 'not for visitors', $hidden );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_field( 'field_nfb_text', 'A<script>alert(1)</script><img src=x onerror=alert(2)>', $id );
		wp_set_current_user( 0 );
		$html = $render( 'nfields/field', array( 'key' => 'nfb_text' ) );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'onerror', $html );
	}

	/**
	 * The editor script is hooked, and loads nothing without a build or a post (WP 4.11b).
	 */
	public function test_editor_script_hooked_and_quiet_without_build(): void {
		$source = $this->source();
		$source->register();
		$this->assertNotFalse( has_action( 'enqueue_block_editor_assets', array( $source, 'enqueueEditor' ) ) );
		$source->enqueueEditor();
		$this->assertFalse( wp_script_is( 'nfields-bindings-editor', 'enqueued' ) );
	}
}

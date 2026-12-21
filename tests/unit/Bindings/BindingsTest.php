<?php
/**
 * Block Bindings sources and attribute registry (WP 4.11a).
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, Generic.Formatting.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.Arrays.ArrayDeclarationSpacing

use NF\Acf\LocalRegistry;
use NF\Bindings\Registry;
use NF\Bindings\Source;
use NF\Rest\Exposure;
use NF\Rest\Headers;
use NF\Rest\ObjectFieldsController;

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
		$exposure = new Exposure();
		$objects  = new ObjectFieldsController( $r, $exposure, new Headers() );
		return new Source(
			$objects,
			$exposure,
			fn( string $key, mixed $id, bool $formatted ): mixed => $this->values[ $id . '|' . $key ] ?? null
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
		$this->assertSame( 'hello', $source->nfValue( array( 'key' => 'a' ), $this->block( $id ), 'content' ) );
		$this->assertSame( 'hello', $source->nfValue( array( 'key' => 'field_a', 'object' => 'post:' . $id ), null, 'content' ) );
		$this->assertSame( 'hello', $source->acfValue( array( 'key' => 'a', 'post' => $id ), null, 'content' ) );
	}

	/**
	 * A field without show_in_rest resolves to null.
	 */
	public function test_hidden_field_is_null(): void {
		$id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_h' ] = 'secret';
		$this->assertNull( $this->source()->nfValue( array( 'key' => 'h' ), $this->block( $id ), 'content' ) );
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
		$this->assertNull( $source->nfValue( array( 'key' => 'a' ), $this->block( $draft ), 'content' ) );
		$this->assertNull( $source->nfValue( array( 'key' => 'a' ), $this->block( $locked ), 'content' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'd', $source->nfValue( array( 'key' => 'a' ), $this->block( $draft ), 'content' ) );
	}

	/**
	 * A Series sub-field reads by row; a hidden sub-field and a missing row give null.
	 */
	public function test_series_row_and_sub(): void {
		$id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_s' ] = array( array( 't' => 'one', 'p' => 'x' ), array( 't' => 'two', 'p' => 'y' ) );
		$source                            = $this->source();
		$this->assertSame( 'two', $source->nfValue( array( 'key' => 's', 'row' => 1, 'sub' => 't' ), $this->block( $id ), 'content' ) );
		$this->assertNull( $source->nfValue( array( 'key' => 's', 'row' => 0, 'sub' => 'p' ), $this->block( $id ), 'content' ) );
		$this->assertNull( $source->nfValue( array( 'key' => 's', 'row' => 5, 'sub' => 't' ), $this->block( $id ), 'content' ) );
	}

	/**
	 * Image arrays give the part the attribute names.
	 */
	public function test_array_value_picks_attribute_part(): void {
		$id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_a' ] = array( 'ID' => 7, 'url' => 'https://example.test/a.jpg', 'alt' => 'An A' );
		$source                            = $this->source();
		$this->assertSame( 'https://example.test/a.jpg', $source->nfValue( array( 'key' => 'a' ), $this->block( $id ), 'url' ) );
		$this->assertSame( '7', $source->nfValue( array( 'key' => 'a' ), $this->block( $id ), 'id' ) );
		$this->assertNull( $source->nfValue( array( 'key' => 'a' ), $this->block( $id ), 'content' ) );
	}

	/**
	 * A hidden sub-field of an exposed group never reaches a bound attribute.
	 */
	public function test_hidden_group_subfield_does_not_leak(): void {
		$id                                = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->values[ $id . '|field_g' ] = array( 'url' => 'https://secret.test', 'title' => 'ok' );
		$source                            = $this->source();
		$this->assertNull( $source->nfValue( array( 'key' => 'g' ), $this->block( $id ), 'url' ) );
		$this->assertSame( 'ok', $source->nfValue( array( 'key' => 'g' ), $this->block( $id ), 'text' ) );
	}

	/**
	 * Both sources are registered with core.
	 */
	public function test_sources_registered(): void {
		$this->source()->registerSources();
		$this->assertNotNull( get_block_bindings_source( 'nf/field' ) );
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
			'nf-test/card',
			array( 'attributes' => array( 'title' => array( 'type' => 'string' ), 'price' => array( 'type' => 'string' ) ) )
		);
		$registry = new Registry();
		$this->assertTrue( $registry->bindable( 'nf-test/card', array( 'title', 'price' ) ) );
		$this->assertSame( array( 'title', 'price' ), get_block_bindings_supported_attributes( 'nf-test/card' ) );
		$this->setExpectedIncorrectUsage( 'nf_register_bindable_attributes' );
		$this->assertFalse( $registry->bindable( 'nf-test/card', array( 'nope' ) ) );
		$this->assertFalse( $registry->bindable( 'nf-test/missing', array( 'title' ) ) );
		unregister_block_type( 'nf-test/card' );
	}

	/**
	 * block.json `nf.bindable` and the per-field filter.
	 */
	public function test_metadata_and_field_filter(): void {
		$registry = new Registry();
		$registry->fromMetadata( array( 'name' => 'nf-test/meta', 'attributes' => array( 'img' => array( 'type' => 'string' ), 'url' => array( 'type' => 'string' ) ), 'nf' => array( 'bindable' => array( 'img', 'url' ) ) ) );
		$this->assertSame( array( 'url' ), $registry->attributesFor( 'nf-test/meta', array( 'type' => 'image' ) ) );
		add_filter( 'nf/bindings/attributes', static fn( array $a ): array => array_merge( $a, array( 'extra' ) ) );
		$this->assertSame( array( 'img', 'url', 'extra' ), $registry->attributesFor( 'nf-test/meta', array( 'type' => 'text' ) ) );
	}
}

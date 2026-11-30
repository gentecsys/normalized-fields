<?php
/**
 * Timber meta provider tests (WP 3.7a). Timber itself is not installed: the filters are driven directly.
 *
 * @package NF
 */

use NF\Timber\MetaProvider;
use NF\Timber\Registrar;
use NF\Timber\Transformer;

/**
 * Timber hooks answer from NF's ACF-compatible functions.
 */
class MetaProviderTest extends WP_UnitTestCase {

	/**
	 * Hooks are registered by the provider and removed again.
	 */
	public function tear_down() {
		foreach ( array( 'post', 'term', 'user', 'comment' ) as $kind ) {
			remove_all_filters( 'timber/' . $kind . '/pre_meta' );
		}
		foreach ( array( 'post', 'term', 'user' ) as $kind ) {
			remove_all_filters( 'timber_' . $kind . '_get_meta_field' );
			remove_all_filters( 'timber_' . $kind . '_get_meta' );
		}
		parent::tear_down();
	}

	/**
	 * The Timber 2 filters are hooked for all four object kinds, the 1.x ones only when asked.
	 */
	public function test_register_hooks_filters(): void {
		( new MetaProvider() )->register();
		foreach ( array( 'post', 'term', 'user', 'comment' ) as $kind ) {
			$this->assertNotFalse( has_filter( 'timber/' . $kind . '/pre_meta' ) );
		}
		$this->assertFalse( has_filter( 'timber_post_get_meta_field' ) );

		( new MetaProvider() )->register( true );
		$this->assertNotFalse( has_filter( 'timber_post_get_meta_field' ) );
		$this->assertNotFalse( has_filter( 'timber_user_get_meta' ) );
	}

	/**
	 * A named field returns what get_field() returns; the format_value argument is honoured.
	 */
	public function test_pre_meta_matches_get_field(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'nf_timber_plain', 'hello' );
		$provider = new MetaProvider();

		$this->assertSame(
			get_field( 'nf_timber_plain', $post_id ),
			$provider->preMeta( null, $post_id, 'nf_timber_plain', null, array( 'format_value' => true ) )
		);
		$this->assertSame(
			get_field( 'nf_timber_plain', $post_id, false ),
			$provider->preMeta( null, $post_id, 'nf_timber_plain', null, array( 'format_value' => false ) )
		);
	}

	/**
	 * No field name returns an array, as get_fields() would.
	 */
	public function test_pre_meta_without_name_returns_array(): void {
		$post_id = self::factory()->post->create();
		$this->assertIsArray( ( new MetaProvider() )->preMeta( null, $post_id, '', null, array() ) );
	}

	/**
	 * Terms, users and comments use ACF's `{taxonomy}_{id}`, `user_{id}` and `comment_{id}` IDs.
	 */
	public function test_non_post_ids_are_mapped(): void {
		$term     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$provider = new MetaProvider();
		update_term_meta( $term->term_id, 'nf_timber_term', 'x' );

		$this->assertSame(
			get_field( 'nf_timber_term', 'category_' . $term->term_id ),
			$provider->preMeta( null, $term->term_id, 'nf_timber_term', $term, array() )
		);
		$this->assertSame(
			get_field( 'nf_timber_user', 'user_1' ),
			$provider->preMeta( null, 1, 'nf_timber_user', new \WP_User( 1 ), array() )
		);
	}

	/**
	 * Without Timber's interface the registrar leaves the list alone; without Timber loaded values are not transformed.
	 */
	public function test_registrar_and_transformer_without_timber(): void {
		$this->assertSame( array( 'a' ), ( new Registrar() )->integrations( array( 'a' ) ) );
		$this->assertSame( 12, Transformer::transform( 12, 'image' ) );
	}
}

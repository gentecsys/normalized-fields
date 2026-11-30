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
	 * No field name returns what get_fields() would: its array, or null (Timber's raw meta) when the object has no fields.
	 */
	public function test_pre_meta_without_name_returns_array(): void {
		$post_id = self::factory()->post->create();
		$all     = get_fields( $post_id );
		$this->assertSame( is_array( $all ) ? $all : null, ( new MetaProvider() )->preMeta( null, $post_id, '', null, array() ) );
	}

	/**
	 * Terms, users and comments map to ACF's `{taxonomy}_{id}`, `user_{id}` and `comment_{id}` IDs.
	 */
	public function test_non_post_ids_are_mapped(): void {
		$map  = new ReflectionMethod( MetaProvider::class, 'acfId' );
		$prov = new MetaProvider();
		$term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );

		$this->assertSame( 'category_' . $term->term_id, $map->invoke( $prov, $term->term_id, $term ) );
		$this->assertSame( 'user_7', $map->invoke( $prov, 7, new \WP_User( 0 ) ) );
		$this->assertSame( 'comment_9', $map->invoke( $prov, 9, new \WP_Comment( (object) array( 'comment_ID' => 9 ) ) ) );
		$this->assertSame( 5, $map->invoke( $prov, 5, null ) );
		$this->assertSame( 'options', $map->invoke( $prov, 'options', null ) );
	}

	/**
	 * Legacy callbacks return the get_field() value; Timber 1.x hooks come from the Registrar when Timber 2 is absent.
	 */
	public function test_legacy_filters_and_registrar(): void {
		$post_id = self::factory()->post->create();
		$prov    = new MetaProvider();
		$this->assertSame( get_field( 'nf_timber_none', $post_id ), $prov->legacyField( null, $post_id, 'nf_timber_none' ) );
		$this->assertIsArray( $prov->legacyAll( array( 'a' => 1 ), $post_id ) );

		add_filter( 'nf/timber/legacy_filters', '__return_true' );
		( new Registrar() )->register();
		remove_filter( 'nf/timber/legacy_filters', '__return_true' );
		$this->assertNotFalse( has_filter( 'timber_post_get_meta_field' ) );
	}

	/**
	 * Dates convert from ACF's unformatted value, not the display string.
	 */
	public function test_date_from_raw_value(): void {
		$date = Transformer::date( '20260403' );
		$this->assertSame( '2026-04-03', $date->format( 'Y-m-d' ) );
		$this->assertSame( '2026-04-03 10:30:00', Transformer::date( '2026-04-03 10:30:00' )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( 'nope', Transformer::date( 'nope' ) );
	}

	/**
	 * Without Timber's interface the registrar leaves the list alone; without Timber loaded values are not transformed.
	 */
	public function test_registrar_and_transformer_without_timber(): void {
		$this->assertSame( array( 'a' ), ( new Registrar() )->integrations( array( 'a' ) ) );
		$this->assertSame( 12, Transformer::transform( 12, 'image' ) );
	}
}

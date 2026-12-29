<?php
/**
 * Timber meta provider tests that need no Timber install (WP 3.7a).
 *
 * @package NF
 */

use NFields\Timber\MetaProvider;
use NFields\Timber\Registrar;
use NFields\Timber\Transformer;

/**
 * Hooks and conversions that run without Timber.
 */
class MetaProviderTest extends WP_UnitTestCase {

	/**
	 * The filters Timber's own ACF integration hooks are hooked; comment meta and the Timber 1.x filters are not.
	 */
	public function test_register_hooks_timber_2_filters(): void {
		$provider = new MetaProvider();
		$provider->register();
		foreach ( array( 'timber/post/pre_meta', 'timber/term/pre_meta', 'timber/user/pre_meta', 'timber/post/meta_object_field', 'timber/term/meta/set' ) as $hook ) {
			$this->assertNotFalse( has_filter( $hook ), $hook );
		}
		$this->assertFalse( has_filter( 'timber/comment/pre_meta' ) );
		$this->assertFalse( has_filter( 'timber_post_get_meta_field' ) );
	}

	/**
	 * A plain lookup is get_field() with the object's ACF ID and the format_value argument.
	 */
	public function test_meta_is_get_field(): void {
		$post_id  = self::factory()->post->create();
		$term     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$user_id  = self::factory()->user->create();
		$provider = new MetaProvider();
		update_post_meta( $post_id, 'nfields_timber_plain', 'hello' );

		$this->assertSame( get_field( 'nfields_timber_plain', $post_id ), $provider->postMeta( null, $post_id, 'nfields_timber_plain' ) );
		$this->assertSame( get_field( 'nfields_timber_plain', $post_id, false ), $provider->postMeta( null, $post_id, 'nfields_timber_plain', null, array( 'format_value' => false ) ) );
		$this->assertSame( get_field( 'x', 'category_' . $term->term_id ), $provider->termMeta( null, $term->term_id, 'x', $term ) );
		$this->assertSame( get_field( 'x', 'user_' . $user_id ), $provider->userMeta( null, $user_id, 'x' ) );
		$this->assertSame( get_field_object( 'nfields_timber_plain', $post_id ), $provider->metaObject( null, $post_id, 'nfields_timber_plain' ) );
	}

	/**
	 * Dates convert from the unformatted value, as acf_format_date() reads it.
	 */
	public function test_date_conversion(): void {
		$this->assertSame( '2026-04-03 00:00:00', Transformer::date( '20260403', 0, array() )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2026-04-03 10:30:00', Transformer::date( '2026-04-03 10:30:00', 0, array() )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( wp_timezone()->getName(), Transformer::date( '20260403', 0, array() )->getTimezone()->getName() );
		$this->assertSame( '', Transformer::date( '', 0, array() ) );
	}

	/**
	 * Without Timber 2 the registrar leaves the integration list alone.
	 */
	public function test_registrar_without_timber(): void {
		if ( interface_exists( Registrar::INTERFACE_NAME ) ) {
			$this->markTestSkipped( 'Timber is installed; TimberIntegrationTest covers it.' );
		}
		$this->assertSame( array( 'a' ), ( new Registrar() )->integrations( array( 'a' ) ) );
	}
}

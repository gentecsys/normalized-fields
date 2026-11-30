<?php
/**
 * NF's Timber integration against the real Timber 2 (WP 3.7a). Skipped unless Timber is loaded through
 * NF_TIMBER_AUTOLOAD; with NF_TIMBER_REQUIRE=1 a missing Timber fails instead.
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.MultipleStatementAlignment, WordPress.Arrays.ArrayDeclarationSpacing

use NF\Timber\Integration;
use NF\Timber\Registrar;
use Timber\Timber;

/**
 * Timber templates read NF fields as Timber's ACF integration reads ACF fields.
 */
class TimberIntegrationTest extends WP_UnitTestCase {

	/**
	 * Skip (or fail when required) without Timber, then register the fields.
	 */
	public function set_up() {
		parent::set_up();
		if ( ! class_exists( Timber::class ) ) {
			if ( getenv( 'NF_TIMBER_REQUIRE' ) ) {
				$this->fail( 'NF_TIMBER_REQUIRE is set but Timber is not loaded (NF_TIMBER_AUTOLOAD).' );
			}
			$this->markTestSkipped( 'Timber 2 is not installed.' );
		}
		// Timber starts its integrations on `init`, as for a theme. The suite resets hooks after each test, so per test.
		Timber::init();
		Timber::init_integrations();
		// NF's tables, as after the upgrade; the suite would otherwise turn CREATE TABLE into temporary tables.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NF\Install\Schema::install();
		update_option( NF\Install\Upgrader::OPTION, NF\Install\Upgrader::SCHEMA_VERSION );
		acf_add_local_field_group(
			array(
				'key'      => 'group_nf_timber',
				'title'    => 'Timber',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
				'fields'   => array(
					array( 'key' => 'field_nft_title', 'name' => 'nft_title', 'type' => 'text' ),
					array( 'key' => 'field_nft_hero', 'name' => 'nft_hero', 'type' => 'image', 'return_format' => 'array' ),
					array( 'key' => 'field_nft_doc', 'name' => 'nft_doc', 'type' => 'file', 'return_format' => 'array' ),
					array( 'key' => 'field_nft_photos', 'name' => 'nft_photos', 'type' => 'gallery', 'return_format' => 'array' ),
					array( 'key' => 'field_nft_day', 'name' => 'nft_day', 'type' => 'date_picker', 'return_format' => 'd/m/Y' ),
					array( 'key' => 'field_nft_at', 'name' => 'nft_at', 'type' => 'date_time_picker', 'return_format' => 'd/m/Y g:i a' ),
					array( 'key' => 'field_nft_one', 'name' => 'nft_one', 'type' => 'post_object', 'return_format' => 'object', 'multiple' => 0 ),
					array( 'key' => 'field_nft_many', 'name' => 'nft_many', 'type' => 'post_object', 'return_format' => 'object', 'multiple' => 1 ),
					array( 'key' => 'field_nft_rel', 'name' => 'nft_rel', 'type' => 'relationship', 'return_format' => 'object' ),
					array( 'key' => 'field_nft_cats', 'name' => 'nft_cats', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'checkbox', 'return_format' => 'object' ),
					array( 'key' => 'field_nft_cat', 'name' => 'nft_cat', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'select', 'return_format' => 'object' ),
					array( 'key' => 'field_nft_owner', 'name' => 'nft_owner', 'type' => 'user', 'return_format' => 'array', 'multiple' => 0 ),
					array( 'key' => 'field_nft_team', 'name' => 'nft_team', 'type' => 'user', 'return_format' => 'array', 'multiple' => 1 ),
					array(
						'key'        => 'field_nft_slides',
						'name'       => 'nft_slides',
						'type'       => 'repeater',
						'sub_fields' => array(
							array( 'key' => 'field_nft_slide_img', 'name' => 'img', 'type' => 'image', 'return_format' => 'url' ),
							array( 'key' => 'field_nft_slide_cap', 'name' => 'cap', 'type' => 'text' ),
						),
					),
				),
			)
		);
		acf_add_local_field_group(
			array(
				'key'      => 'group_nf_timber_term',
				'title'    => 'Timber term',
				'location' => array( array( array( 'param' => 'taxonomy', 'operator' => '==', 'value' => 'category' ) ) ),
				'fields'   => array( array( 'key' => 'field_nft_colour', 'name' => 'nft_colour', 'type' => 'text' ) ),
			)
		);
		acf_add_local_field_group(
			array(
				'key'      => 'group_nf_timber_user',
				'title'    => 'Timber user',
				'location' => array( array( array( 'param' => 'user_form', 'operator' => '==', 'value' => 'all' ) ) ),
				'fields'   => array( array( 'key' => 'field_nft_bio', 'name' => 'nft_bio', 'type' => 'text' ) ),
			)
		);
	}

	/**
	 * Timber loads NF's integration through `timber/integrations` and inits it without ACF.
	 */
	public function test_integration_is_loaded(): void {
		$found = array_filter( apply_filters( 'timber/integrations', array() ), static fn( $i ) => $i instanceof Integration ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$this->assertCount( 1, $found );
		$this->assertInstanceOf( Registrar::INTERFACE_NAME, reset( $found ) );
		$this->assertTrue( reset( $found )->should_init() );
		$this->assertNotFalse( has_filter( 'timber/post/pre_meta' ) );
		// NF's ACF shim makes Timber start its ACF integration as well; NF removes its hooks.
		$this->assertFalse( has_filter( 'timber/post/pre_meta', array( \Timber\Integration\AcfIntegration::class, 'post_get_meta_field' ) ) );
		$this->assertFalse( has_filter( 'timber/term/meta/set', array( \Timber\Integration\AcfIntegration::class, 'term_set_meta' ) ) );
	}

	/**
	 * `post.meta()` returns get_field() values; `format_value` false returns the raw value.
	 */
	public function test_post_meta_matches_get_field(): void {
		$post_id = self::factory()->post->create();
		$att     = $this->attachment( 'photo.jpg', 'image/jpeg' );
		update_field( 'field_nft_title', 'Hello', $post_id );
		update_field( 'field_nft_hero', $att, $post_id );
		$post = Timber::get_post( $post_id );

		$this->assertSame( 'Hello', $post->meta( 'nft_title' ) );
		$this->assertSame( get_field( 'nft_hero', $post_id ), $post->meta( 'nft_hero' ) );
		$this->assertSame( $att, $post->meta( 'nft_hero' )['ID'] );
		$this->assertEquals( $att, $post->meta( 'nft_hero', array( 'format_value' => false ) ) );
		$this->assertSame( 'field_nft_hero', $post->field_object( 'nft_hero' )['key'] );
	}

	/**
	 * `transform_value` gives Timber objects for every type Timber's ACF integration converts, also inside a
	 * repeater, and leaves the normal return formats in place afterwards.
	 */
	public function test_transform_value(): void {
		$post_id = self::factory()->post->create();
		$img     = $this->attachment( 'photo.jpg', 'image/jpeg' );
		$doc     = $this->attachment( 'doc.pdf', 'application/pdf' );
		$a       = self::factory()->post->create();
		$b       = self::factory()->post->create();
		$cat1    = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$cat2    = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$u1      = self::factory()->user->create();
		$u2      = self::factory()->user->create();
		update_field( 'field_nft_hero', $img, $post_id );
		update_field( 'field_nft_doc', $doc, $post_id );
		update_field( 'field_nft_photos', array( $img ), $post_id );
		update_field( 'field_nft_day', '20260403', $post_id );
		update_field( 'field_nft_at', '2026-04-03 10:30:00', $post_id );
		update_field( 'field_nft_one', $a, $post_id );
		update_field( 'field_nft_many', array( $a, $b ), $post_id );
		update_field( 'field_nft_rel', array( $b, $a ), $post_id );
		update_field( 'field_nft_cats', array( $cat1, $cat2 ), $post_id );
		update_field( 'field_nft_cat', $cat1, $post_id );
		update_field( 'field_nft_owner', $u1, $post_id );
		update_field( 'field_nft_team', array( $u1, $u2 ), $post_id );
		update_field( 'field_nft_slides', array( array( 'field_nft_slide_img' => $img, 'field_nft_slide_cap' => 'One' ) ), $post_id );
		$post = Timber::get_post( $post_id );
		$t    = array( 'transform_value' => true );
		$this->assertSame( $img, get_field( 'nft_hero', $post_id )['ID'] ); // Formatted first: the transform must not reuse it.

		$this->assertInstanceOf( \Timber\Image::class, $post->meta( 'nft_hero', $t ) );
		$this->assertSame( $img, $post->meta( 'nft_hero', $t )->ID );
		$this->assertInstanceOf( \Timber\Attachment::class, $post->meta( 'nft_doc', $t ) );
		$this->assertSame( array( $img ), $this->ids( $post->meta( 'nft_photos', $t ) ) );
		$this->assertSame( '2026-04-03', $post->meta( 'nft_day', $t )->format( 'Y-m-d' ) );
		$this->assertSame( '2026-04-03 10:30', $post->meta( 'nft_at', $t )->format( 'Y-m-d H:i' ) );
		$this->assertInstanceOf( \Timber\Post::class, $post->meta( 'nft_one', $t ) );
		$this->assertSame( $a, $post->meta( 'nft_one', $t )->ID );
		$this->assertSame( array( $a, $b ), $this->ids( $post->meta( 'nft_many', $t ) ) );
		$this->assertSame( array( $b, $a ), $this->ids( $post->meta( 'nft_rel', $t ) ) );
		$this->assertEqualsCanonicalizing( array( $cat1, $cat2 ), $this->ids( $post->meta( 'nft_cats', $t ) ) );
		$this->assertInstanceOf( \Timber\Term::class, $post->meta( 'nft_cat', $t ) );
		$this->assertSame( $cat1, $post->meta( 'nft_cat', $t )->ID );
		$this->assertInstanceOf( \Timber\User::class, $post->meta( 'nft_owner', $t ) );
		$this->assertSame( $u1, $post->meta( 'nft_owner', $t )->ID );
		$this->assertEqualsCanonicalizing( array( $u1, $u2 ), $this->ids( $post->meta( 'nft_team', $t ) ) );
		$slides = $post->meta( 'nft_slides', $t );
		$this->assertInstanceOf( \Timber\Image::class, $slides[0]['img'] );
		$this->assertSame( 'One', $slides[0]['cap'] );

		// The normal return formats are back once the lookup is done, and neither result is held for the other.
		$this->assertInstanceOf( \Timber\Image::class, $post->meta( 'nft_hero', $t ) );
		$this->assertSame( $img, get_field( 'nft_hero', $post_id )['ID'] );
		$this->assertSame( '03/04/2026', get_field( 'nft_day', $post_id ) );
		$this->assertSame( wp_get_attachment_url( $img ), get_field( 'nft_slides', $post_id )[0]['img'] );
	}

	/**
	 * Global `timber/meta/transform_value` applies too; empty values are false, as with Timber's ACF integration.
	 */
	public function test_global_transform_and_empty_values(): void {
		$post_id = self::factory()->post->create();
		$img     = $this->attachment( 'photo.jpg', 'image/jpeg' );
		update_field( 'field_nft_hero', $img, $post_id );
		update_field( 'field_nft_rel', array(), $post_id );
		add_filter( 'timber/meta/transform_value', '__return_true' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$post = Timber::get_post( $post_id );
		$this->assertInstanceOf( \Timber\Image::class, $post->meta( 'nft_hero' ) );
		$this->assertFalse( $post->meta( 'nft_rel' ) );
	}

	/**
	 * Term and user meta use ACF's `{taxonomy}_{id}` and `user_{id}` IDs.
	 */
	public function test_term_and_user_meta(): void {
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$user_id = self::factory()->user->create();
		update_field( 'field_nft_colour', 'red', 'category_' . $term_id );
		update_field( 'field_nft_bio', 'Writer', 'user_' . $user_id );

		$this->assertSame( 'red', Timber::get_term( $term_id )->meta( 'nft_colour' ) );
		$this->assertSame( 'Writer', Timber::get_user( $user_id )->meta( 'nft_bio' ) );

		$provider = new \NF\Timber\MetaProvider();
		$this->assertSame( 'blue', $provider->termSet( 'blue', 'nft_colour', $term_id, Timber::get_term( $term_id ) ) );
		$this->assertSame( 'blue', get_field( 'nft_colour', 'category_' . $term_id ) );
	}

	/**
	 * An attachment with a file name, so Timber can tell an image from another file.
	 *
	 * @param string $file File name.
	 * @param string $mime MIME type.
	 * @return int
	 */
	private function attachment( string $file, string $mime ): int {
		return self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => $mime,
			)
		);
	}

	/**
	 * IDs of a list of Timber objects.
	 *
	 * @param iterable $items Items (Timber objects).
	 * @return int[]
	 */
	private function ids( iterable $items ): array {
		$ids = array();
		foreach ( $items as $item ) {
			$ids[] = (int) $item->ID;
		}
		return $ids;
	}
}

<?php
/**
 * Tests for taking over existing post type and taxonomy registrations.
 *
 * @package NF
 */

declare(strict_types=1);

require_once __DIR__ . '/ResetsDefinitions.php';

use NFields\Admin\OptionsPageRegistry;
use NFields\Definitions\Bundle;
use NFields\Definitions\TakeOver;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Taxonomies\TaxonomyRegistry;

/**
 * TakeOver tests.
 */
class TakeOverTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Post types.
	 *
	 * @var PostTypeRegistry
	 */
	private PostTypeRegistry $types;

	/**
	 * Taxonomies.
	 *
	 * @var TaxonomyRegistry
	 */
	private TaxonomyRegistry $taxes;

	/**
	 * Service under test.
	 *
	 * @var TakeOver
	 */
	private TakeOver $take;

	/**
	 * Bundle service.
	 *
	 * @var Bundle
	 */
	private Bundle $bundle;

	/**
	 * Empty definitions.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_definitions();
		delete_option( TakeOver::CPTUI_TYPES );
		delete_option( TakeOver::CPTUI_TAXONOMIES );
		$this->types  = new PostTypeRegistry();
		$this->taxes  = new TaxonomyRegistry();
		$this->take   = new TakeOver( $this->types, $this->taxes );
		$this->bundle = new Bundle( $this->types, $this->taxes, new OptionsPageRegistry() );
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		foreach ( array( 'to_code', 'to_acf', 'to_cpt' ) as $key ) {
			unregister_post_type( $key );
		}
		unregister_taxonomy( 'to_codetax' );
		delete_option( TakeOver::CPTUI_TYPES );
		delete_option( TakeOver::CPTUI_TAXONOMIES );
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * Candidate for a key.
	 *
	 * @param array<string,mixed> $found Result of candidates().
	 * @param string              $kind  Kind.
	 * @param string              $key   Key.
	 * @return array<string,mixed>|null
	 */
	private function item( array $found, string $kind, string $key ): ?array {
		foreach ( $found['items'] as $item ) {
			if ( $kind === $item['kind'] && $key === $item['key'] ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Store an ACF post type post.
	 *
	 * @param string              $post_type `acf-post-type` or `acf-taxonomy`.
	 * @param array<string,mixed> $config    ACF settings.
	 * @param string              $status    Post status.
	 */
	private function acf_post( string $post_type, array $config, string $status = 'publish' ): void {
		wp_insert_post(
			array(
				'post_type'    => $post_type,
				'post_status'  => $status,
				'post_title'   => 'ACF item',
				'post_content' => wp_slash( serialize( $config ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test fixture in ACF's format.
			)
		);
	}

	/**
	 * An ACF post type becomes an NF definition with its settings.
	 */
	public function test_acf_post_type_is_taken_over(): void {
		$this->acf_post(
			'acf-post-type',
			array(
				'post_type'       => 'to_acf',
				'labels'          => array(
					'name'          => 'Cars',
					'singular_name' => 'Car',
				),
				'public'          => 1,
				'has_archive'     => 1,
				'supports'        => array( 'title', 'thumbnail', 'bogus' ),
				'show_in_rest'    => 1,
				'menu_icon'       => array(
					'type'  => 'dashicons',
					'value' => 'dashicons-car',
				),
				'rewrite'         => array(
					'permalink_rewrite' => 'custom_permalink',
					'slug'              => 'vehicles',
					'with_front'        => 0,
				),
				'query_var'       => 'post_type_key',
				'capability_type' => 'post',
				'active'          => 1,
			)
		);
		$found = $this->take->candidates();
		$item  = $this->item( $found, 'post_types', 'to_acf' );
		$this->assertNotNull( $item );
		$this->assertSame( TakeOver::SOURCE_ACF, $item['source'] );
		$this->assertSame( array( 'unsupported_features:bogus' ), $item['notes'] );

		$chosen = $this->take->select( array( 'post_types' => array( 'to_acf' ) ) );
		$result = $this->bundle->apply( $chosen['bundle'], array(), $chosen['take_over'] );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( array( 'post_types:to_acf' ), $result['saved'] );
		$def = $this->types->all()['to_acf'];
		$this->assertSame( 'Car', $def['singular'] );
		$this->assertSame( 'Cars', $def['plural'] );
		$this->assertTrue( $def['has_archive'] );
		$this->assertSame( array( 'title', 'thumbnail' ), $def['supports'] );
		$this->assertSame( 'vehicles', $def['rewrite_slug'] );
		$this->assertFalse( $def['rewrite_with_front'] );
		$this->assertSame( 'dashicons-car', $def['menu_icon'] );
	}

	/**
	 * A disabled ACF taxonomy is taken over inactive, and NF items are not offered again.
	 */
	public function test_acf_taxonomy_inactive_and_known_keys_skipped(): void {
		$this->acf_post(
			'acf-taxonomy',
			array(
				'taxonomy'     => 'to_codetax',
				'object_type'  => array( 'post' ),
				'labels'       => array(
					'name'          => 'Makes',
					'singular_name' => 'Make',
				),
				'hierarchical' => 1,
			),
			'acf-disabled'
		);
		$chosen = $this->take->select( array() );
		$result = $this->bundle->apply( $chosen['bundle'], array(), $chosen['take_over'] );
		$this->assertSame( array(), $result['errors'] );
		$tax = $this->taxes->all()['to_codetax'];
		$this->assertFalse( $tax['active'] );
		$this->assertTrue( $tax['hierarchical'] );
		$this->assertNull( $this->item( $this->take->candidates(), 'taxonomies', 'to_codetax' ) );
	}

	/**
	 * CPT UI settings, with its string booleans, are read.
	 */
	public function test_cptui_post_type_is_taken_over(): void {
		update_option(
			TakeOver::CPTUI_TYPES,
			array(
				'to_cpt' => array(
					'name'           => 'to_cpt',
					'label'          => 'Books',
					'singular_label' => 'Book',
					'public'         => 'true',
					'hierarchical'   => 'false',
					'has_archive'    => 'true',
					'supports'       => array( 'title', 'editor' ),
					'rewrite'        => 'true',
					'rewrite_slug'   => 'library',
					'show_in_rest'   => 'false',
				),
			)
		);
		$item = $this->item( $this->take->candidates(), 'post_types', 'to_cpt' );
		$this->assertSame( TakeOver::SOURCE_CPTUI, $item['source'] );
		$chosen = $this->take->select( array( 'post_types' => array( 'to_cpt' ) ) );
		$result = $this->bundle->apply( $chosen['bundle'], array(), $chosen['take_over'] );
		$this->assertSame( array(), $result['errors'] );
		$def = $this->types->all()['to_cpt'];
		$this->assertSame( 'Book', $def['singular'] );
		$this->assertTrue( $def['has_archive'] );
		$this->assertFalse( $def['show_in_rest'] );
		$this->assertSame( 'library', $def['rewrite_slug'] );
	}

	/**
	 * A type registered in code is read from its object, and NF takes it over only when told to.
	 */
	public function test_code_registered_types_are_read_from_their_objects(): void {
		register_post_type(
			'to_code',
			array(
				'labels'       => array(
					'name'          => 'Gadgets',
					'singular_name' => 'Gadget',
				),
				'public'       => true,
				'has_archive'  => true,
				'supports'     => array( 'title', 'editor', 'excerpt' ),
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'gear' ),
			)
		);
		register_taxonomy(
			'to_codetax',
			array( 'to_code' ),
			array(
				'labels'       => array(
					'name'          => 'Brands',
					'singular_name' => 'Brand',
				),
				'hierarchical' => true,
			)
		);
		$found = $this->take->candidates();
		$this->assertSame( TakeOver::SOURCE_CODE, $this->item( $found, 'post_types', 'to_code' )['source'] );
		$this->assertSame( TakeOver::SOURCE_CODE, $this->item( $found, 'taxonomies', 'to_codetax' )['source'] );
		// WordPress adds autosave to a type with the editor; that is no unsupported feature.
		$this->assertSame( array(), $this->item( $found, 'post_types', 'to_code' )['notes'] );

		// Without the take-over list the existing registration is a clash.
		$plain = $this->bundle->preview( $found['bundle'] );
		$this->assertFalse( $plain['valid'] );

		$chosen = $this->take->select( array() );
		$this->assertContains( 'post_types:to_code', $chosen['take_over'] );
		$result = $this->bundle->apply( $chosen['bundle'], array(), $chosen['take_over'] );
		$this->assertSame( array(), $result['errors'] );
		$def = $this->types->all()['to_code'];
		$this->assertSame( 'Gadget', $def['singular'] );
		$this->assertSame( 'gear', $def['rewrite_slug'] );
		$this->assertSame( array( 'title', 'editor', 'excerpt' ), $def['supports'] );
		$this->assertTrue( $this->taxes->all()['to_codetax']['hierarchical'] );
		$this->assertSame( array( 'to_code' ), $this->taxes->all()['to_codetax']['object_types'] );
	}

	/**
	 * Built-in types and ACF's own types are never offered.
	 */
	public function test_built_in_and_acf_internal_types_not_offered(): void {
		register_post_type( 'acf-field-group', array( 'public' => false ) );
		$keys = array_column( $this->take->candidates()['items'], 'key' );
		unregister_post_type( 'acf-field-group' );
		$this->assertSame( array(), array_values( array_intersect( $keys, array( 'post', 'page', 'category', 'post_tag', 'acf-field-group' ) ) ) );
	}

	/**
	 * Selection narrows the bundle.
	 */
	public function test_selection_narrows_the_bundle(): void {
		update_option(
			TakeOver::CPTUI_TYPES,
			array(
				'to_cpt' => array(
					'name'  => 'to_cpt',
					'label' => 'Books',
				),
				'to_two' => array(
					'name'  => 'to_two',
					'label' => 'Pens',
				),
			)
		);
		$chosen = $this->take->select( array( 'post_types' => array( 'to_two' ) ) );
		$this->assertSame( array( 'post_types:to_two' ), $chosen['take_over'] );
		$this->assertCount( 1, $chosen['bundle']['post_types'] );
		$this->assertArrayNotHasKey( 'taxonomies', $chosen['bundle'] );
	}

	/**
	 * The routes need an administrator and take over from what is registered, not from the request.
	 */
	public function test_routes(): void {
		update_option(
			TakeOver::CPTUI_TYPES,
			array(
				'to_cpt' => array(
					'name'  => 'to_cpt',
					'label' => 'Books',
				),
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		do_action( 'rest_api_init' );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/definitions/take-over' ) )->get_status() );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/take-over' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/nfields/v1/admin/definitions/take-over' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'to_cpt', $response->get_data()['items'][0]['key'] );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );

		$request = new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/take-over/preview' );
		$request->set_body_params( array( 'selection' => array( 'post_types' => array( 'to_cpt' ) ) ) );
		$preview = rest_do_request( $request )->get_data();
		$this->assertTrue( $preview['valid'] );
		$this->assertSame( TakeOver::SOURCE_CPTUI, $preview['items'][0]['source'] );
		$this->assertArrayNotHasKey( 'to_cpt', $this->types->all() );

		$request = new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/take-over' );
		$request->set_body_params( array( 'selection' => array( 'post_types' => array( 'to_cpt' ) ) ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertArrayHasKey( 'to_cpt', $this->types->all() );
	}

	/**
	 * A renamed item gets no pass for the new key, and a write needs an explicit selection.
	 */
	public function test_new_key_is_checked_and_selection_required(): void {
		register_post_type( 'to_code', array( 'public' => true ) );
		register_post_type( 'to_acf', array( 'public' => true ) );
		update_option(
			TakeOver::CPTUI_TYPES,
			array(
				'to_cpt' => array(
					'name'  => 'to_cpt',
					'label' => 'Books',
				),
			)
		);
		$chosen  = $this->take->select( array( 'post_types' => array( 'to_cpt' ) ) );
		$choices = array(
			'post_types:to_cpt' => array(
				'action' => 'new_key',
				'key'    => 'to_acf',
			),
		);
		$result  = $this->bundle->apply( $chosen['bundle'], $choices, $chosen['take_over'] );
		$this->assertArrayHasKey( 'post_types:to_cpt', $result['errors'] );
		$this->assertSame( array(), $result['saved'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		do_action( 'rest_api_init' );
		$this->assertSame( 400, rest_do_request( new WP_REST_Request( 'POST', '/nfields/v1/admin/definitions/take-over' ) )->get_status() );
		$this->assertSame( array(), $this->types->all() );
	}
}

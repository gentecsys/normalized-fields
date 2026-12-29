<?php
/**
 * Tests for attaching and creating collections for a post type.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

use NFields\Collections\CollectionRepository;
use NFields\PostTypes\LocationRules;
use NFields\PostTypes\PostTypeCollections;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Rest\AdminPostTypesController;

/**
 * Collection links of a post type.
 */
class PostTypeCollectionsTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Empty the definitions table.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		parent::tear_down();
	}

	/**
	 * Clean the options and log in.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( array( PostTypeRegistry::OPTION, PostTypeRegistry::COMPILED, PostTypeRegistry::FLUSH, CollectionRepository::OPTION ) as $option ) {
			delete_option( $option );
		}
		$this->reset_definitions();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Create from a template: stored, located on the type and listed for it.
	 */
	public function test_create_from_template(): void {
		$repo  = new CollectionRepository();
		$links = new PostTypeCollections( $repo );
		$group = $links->create( 'nfields_event', 'details', 'Event details' );
		$this->assertIsArray( $group );
		$this->assertCount( 3, $group['fields'] );
		$this->assertSame( 'post_type', $group['location'][0][0]['param'] );
		$this->assertSame( 'nfields_event', $group['location'][0][0]['value'] );
		$this->assertSame( array( $group['key'] ), array_column( $links->forType( 'nfields_event' ), 'key' ) );
		$this->assertSame( array(), $links->forType( 'page' ) );
	}

	/**
	 * An unknown template is refused.
	 */
	public function test_unknown_template(): void {
		$result = ( new PostTypeCollections( new CollectionRepository() ) )->create( 'nfields_event', 'nope' );
		$this->assertInstanceOf( WP_Error::class, $result );
	}

	/**
	 * Attach adds one OR group, once, and keeps the existing rules.
	 */
	public function test_attach_is_idempotent(): void {
		$repo  = new CollectionRepository();
		$links = new PostTypeCollections( $repo );
		$group = $links->create( 'page', 'blank', 'Page fields' );
		$this->assertTrue( $links->attach( $group['key'], 'nfields_event' ) );
		$this->assertTrue( $links->attach( $group['key'], 'nfields_event' ) );
		$stored = $repo->get( $group['key'] );
		$this->assertCount( 2, $stored['location'] );
		$this->assertSame( 'page', $stored['location'][0][0]['value'] );
		$this->assertSame( 'nfields_event', $stored['location'][1][0]['value'] );
		$this->assertInstanceOf( WP_Error::class, $links->attach( 'group_missing', 'nfields_event' ) );
	}

	/**
	 * Create over REST with a collection, and the editor's read lists it.
	 */
	public function test_rest_create_with_collection_and_read(): void {
		$repo       = new CollectionRepository();
		$controller = new AdminPostTypesController( new PostTypeRegistry(), null, new LocationRules( $repo ), new PostTypeCollections( $repo ) );
		$request    = new WP_REST_Request( 'POST', '/nfields/v1/admin/post-types' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'key'        => 'nfields_event',
					'singular'   => 'Event',
					'collection' => array(
						'action'   => 'create',
						'template' => 'link',
					),
				)
			)
		);
		$data = $controller->create( $request )->get_data();
		$this->assertSame( 'Event fields', $data['collection']['title'], 'Named after the singular label, not the key.' );
		$read = new WP_REST_Request( 'GET', '/nfields/v1/admin/post-types/nfields_event' );
		$read->set_param( 'key', 'nfields_event' );
		$this->assertSame( array( $data['collection']['key'] ), array_column( $controller->read( $read )->get_data()['collections'], 'key' ) );
	}

	/**
	 * A failed link never fails the create.
	 */
	public function test_failed_link_keeps_type(): void {
		$repo       = new CollectionRepository();
		$controller = new AdminPostTypesController( new PostTypeRegistry(), null, new LocationRules( $repo ), new PostTypeCollections( $repo ) );
		$request    = new WP_REST_Request( 'POST', '/nfields/v1/admin/post-types' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'key'        => 'nfields_show',
					'singular'   => 'Show',
					'collection' => array(
						'action'     => 'attach',
						'collection' => 'group_missing',
					),
				)
			)
		);
		$response = $controller->create( $request );
		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayHasKey( 'collection_error', $response->get_data() );
		$this->assertNotNull( ( new PostTypeRegistry() )->find( 'nfields_show' ) );
	}
}

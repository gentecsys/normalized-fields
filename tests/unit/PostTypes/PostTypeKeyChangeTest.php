<?php
/**
 * Tests for post type key changes, the post move and trash job, and delete choices.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

use NFields\Collections\CollectionRepository;
use NFields\PostTypes\LocationRules;
use NFields\PostTypes\PostTypePostsJob;
use NFields\PostTypes\PostTypeRegistrar;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Rest\AdminPostTypesController;

/**
 * Key change, move job and delete choices.
 */
class PostTypeKeyChangeTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Clean the options and register the first type.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( array( PostTypeRegistry::OPTION, PostTypeRegistry::COMPILED, PostTypeRegistry::FLUSH, CollectionRepository::OPTION ) as $option ) {
			delete_option( $option );
		}
		$this->reset_definitions();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$def = array(
			'key'      => 'nfields_event',
			'singular' => 'Event',
		);
		( new PostTypeRegistry() )->save( $def );
		( new PostTypeRegistrar() )->registerTypes();
	}

	/**
	 * Remove types registered by a test.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		unregister_post_type( 'nfields_event' );
		unregister_post_type( 'nfields_show' );
		parent::tear_down();
	}

	/**
	 * Run a job until it reports done.
	 *
	 * @param PostTypePostsJob    $job  Job.
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	private function run_job( PostTypePostsJob $job, array $args ): array {
		$state = $job->init( $args );
		for ( $i = 0; $i < 20 && empty( $state['done'] ); $i++ ) {
			$state = $job->step( $state );
		}
		return $state;
	}

	/**
	 * A key change keeps the settings under the new key and refuses taken keys.
	 */
	public function test_rekey(): void {
		$registry = new PostTypeRegistry();
		$def      = $registry->rekey( 'nfields_event', array( 'key' => 'nfields_show' ) );
		$this->assertSame( 'nfields_show', $def['key'] );
		$this->assertSame( array( 'nfields_show' ), array_keys( $registry->all() ) );
		$this->assertArrayHasKey( 'nfields_show', PostTypeRegistry::compiled() );
		$this->assertSame( 1, (int) get_option( PostTypeRegistry::FLUSH ) );
		$this->assertSame( 'nfields_post_type_invalid', $registry->rekey( 'nfields_show', array( 'key' => 'page' ) )->get_error_code() );
		$this->assertSame( 'nfields_post_type_not_found', $registry->rekey( 'missing', array( 'key' => 'other' ) )->get_error_code() );
	}

	/**
	 * Location rules naming the old key follow the rename; others are untouched.
	 */
	public function test_location_rules_follow_rename(): void {
		$repo = new CollectionRepository();
		$repo->save(
			array(
				'key'      => 'group_a',
				'title'    => 'A',
				'fields'   => array(),
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'nfields_event',
						),
					),
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'page',
						),
					),
				),
			)
		);
		$repo->save(
			array(
				'key'      => 'group_b',
				'title'    => 'B',
				'fields'   => array(),
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'page',
						),
					),
				),
			)
		);
		$changed = ( new LocationRules( $repo ) )->rename( 'nfields_event', 'nfields_show' );
		$this->assertSame( array( 'group_a' ), $changed );
		$location = $repo->get( 'group_a' )['location'];
		$this->assertSame( 'nfields_show', $location[0][0]['value'] );
		$this->assertSame( 'page', $location[1][0]['value'] );
		$this->assertSame( 'page', $repo->get( 'group_b' )['location'][0][0]['value'] );
	}

	/**
	 * The job moves posts of every status, in several steps, and fires the moved action.
	 */
	public function test_job_moves_every_status(): void {
		$ids   = self::factory()->post->create_many( 3, array( 'post_type' => 'nfields_event' ) );
		$ids[] = self::factory()->post->create(
			array(
				'post_type'   => 'nfields_event',
				'post_status' => 'draft',
			)
		);
		$ids[] = self::factory()->post->create(
			array(
				'post_type'   => 'nfields_event',
				'post_status' => 'trash',
			)
		);
		$seen  = array();
		add_action(
			'nfields/post_types/posts_moved',
			static function ( array $moved ) use ( &$seen ): void {
				$seen = array_merge( $seen, $moved );
			}
		);
		$state = $this->run_job(
			new PostTypePostsJob(),
			array(
				'action' => 'move',
				'from'   => 'nfields_event',
				'to'     => 'page',
			)
		);
		$this->assertTrue( $state['done'] );
		$this->assertSame( 5, $state['count'] );
		foreach ( $ids as $id ) {
			$this->assertSame( 'page', get_post_type( $id ) );
		}
		sort( $seen );
		sort( $ids );
		$this->assertSame( $ids, $seen );
	}

	/**
	 * The trash action trashes posts and leaves other types alone.
	 */
	public function test_job_trashes(): void {
		$mine  = self::factory()->post->create( array( 'post_type' => 'nfields_event' ) );
		$other = self::factory()->post->create();
		$this->run_job(
			new PostTypePostsJob(),
			array(
				'action' => 'trash',
				'from'   => 'nfields_event',
			)
		);
		$this->assertSame( 'trash', get_post_status( $mine ) );
		$this->assertSame( 'publish', get_post_status( $other ) );
	}

	/**
	 * A post a plugin refuses to trash is skipped and counted; the job still finishes.
	 */
	public function test_job_trash_skips_blocked_posts(): void {
		$stuck = self::factory()->post->create( array( 'post_type' => 'nfields_event' ) );
		$free  = self::factory()->post->create( array( 'post_type' => 'nfields_event' ) );
		add_filter(
			'pre_trash_post',
			static fn( $pre, $post ) => $post->ID === $stuck ? false : $pre,
			10,
			2
		);
		$state = $this->run_job(
			new PostTypePostsJob(),
			array(
				'action' => 'trash',
				'from'   => 'nfields_event',
			)
		);
		$this->assertTrue( $state['done'] );
		$this->assertSame( 1, $state['failed'] );
		$this->assertSame( 'publish', get_post_status( $stuck ) );
		$this->assertSame( 'trash', get_post_status( $free ) );
	}

	/**
	 * A job without a target or with the same type ends without touching anything.
	 */
	public function test_job_without_target_does_nothing(): void {
		$id    = self::factory()->post->create( array( 'post_type' => 'nfields_event' ) );
		$state = $this->run_job(
			new PostTypePostsJob(),
			array(
				'action' => 'move',
				'from'   => 'nfields_event',
				'to'     => 'nfields_event',
			)
		);
		$this->assertTrue( $state['done'] );
		$this->assertSame( 'nfields_event', get_post_type( $id ) );
	}

	/**
	 * Without a job runner a key change lists the orphaned posts, and the update route no longer refuses it.
	 */
	public function test_rest_key_change_lists_orphans(): void {
		self::factory()->post->create_many( 2, array( 'post_type' => 'nfields_event' ) );
		$controller = new AdminPostTypesController( new PostTypeRegistry(), null, new LocationRules( new CollectionRepository() ) );
		$request    = new WP_REST_Request( 'PUT', '/nfields/v1/admin/post-types/nfields_event' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'key' => 'nfields_show' ) ) );
		$request->set_url_params( array( 'key' => 'nfields_event' ) );
		$data = $controller->update( $request )->get_data();
		$this->assertSame( 'nfields_show', $data['key'] );
		$this->assertSame( 'nfields_event', $data['renamed_from'] );
		$this->assertSame( '', $data['job'] );
		$this->assertSame( array( 'publish' => 2 ), $data['orphaned'] );
	}

	/**
	 * Delete refuses unknown choices, a missing move target and the trash when it is off.
	 */
	public function test_delete_choices_validated(): void {
		$controller = new AdminPostTypesController( new PostTypeRegistry() );
		$delete     = new WP_REST_Request( 'DELETE', '/nfields/v1/admin/post-types/nfields_event' );
		$delete->set_param( 'key', 'nfields_event' );
		$delete->set_param( 'posts', 'burn' );
		$this->assertSame( 'nfields_post_type_invalid', $controller->delete( $delete )->get_error_code() );
		$delete->set_param( 'posts', 'move' );
		$this->assertSame( 'nfields_post_type_invalid', $controller->delete( $delete )->get_error_code() );
		$delete->set_param( 'move_to', 'nfields_event' );
		$this->assertSame( 'nfields_post_type_invalid', $controller->delete( $delete )->get_error_code() );
		$this->assertNotEmpty( ( new PostTypeRegistry() )->all(), 'A refused delete keeps the definition.' );
		$delete->set_param( 'move_to', 'page' );
		$data = $controller->delete( $delete )->get_data();
		$this->assertSame( 'move', $data['posts'] );
		$this->assertSame( array(), ( new PostTypeRegistry() )->all() );
	}

	/**
	 * Posts move only into content types: media, patterns, menu items and other WordPress internals are refused.
	 */
	public function test_delete_move_refuses_internal_types(): void {
		$controller = new AdminPostTypesController( new PostTypeRegistry() );
		$delete     = new WP_REST_Request( 'DELETE', '/nfields/v1/admin/post-types/nfields_event' );
		$delete->set_param( 'key', 'nfields_event' );
		$delete->set_param( 'posts', 'move' );
		foreach ( array( 'attachment', 'wp_block', 'nav_menu_item', 'revision', 'wp_template' ) as $target ) {
			$delete->set_param( 'move_to', $target );
			$result = $controller->delete( $delete );
			$this->assertWPError( $result, $target );
			$this->assertSame( 'nfields_post_type_invalid', $result->get_error_code(), $target );
		}
		$this->assertNotEmpty( ( new PostTypeRegistry() )->all(), 'A refused delete keeps the definition.' );
	}
}

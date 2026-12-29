<?php
/**
 * `nfields/v1/admin/post-types`: list, read, create, update, duplicate and delete post type definitions.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Core\Jobs\JobRunner;
use NFields\PostTypes\LocationRules;
use NFields\PostTypes\PostTypeCaps;
use NFields\PostTypes\PostTypeCollections;
use NFields\PostTypes\PostTypePostsJob;
use NFields\PostTypes\PostTypeRegistrar;
use NFields\PostTypes\PostTypeRegistry;
use NFields\PostTypes\PostTypeValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators only. Every write goes through the registry's one validator. Deleting a definition never deletes posts.
 */
final class AdminPostTypesController {

	/**
	 * Constructor.
	 *
	 * @param PostTypeRegistry         $types Definitions.
	 * @param JobRunner|null           $jobs  Runner for the post move and trash jobs; without one, posts are only reported.
	 * @param LocationRules|null       $rules Location rule rewriter for key changes.
	 * @param PostTypeCollections|null $links Collections attached to a type; without it the collection routes are off.
	 */
	public function __construct(
		private readonly PostTypeRegistry $types,
		private readonly ?JobRunner $jobs = null,
		private readonly ?LocationRules $rules = null,
		private readonly ?PostTypeCollections $links = null
	) {}

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'registerRoutes' ) );
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		$ns  = CollectionsController::NAMESPACE;
		$key = '(?P<key>[a-z0-9_-]+)';
		$can = array( $this, 'canManage' );
		register_rest_route(
			$ns,
			'/admin/post-types',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/post-types/' . $key,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'read' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'PUT,PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/post-types/' . $key . '/collections',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'link' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			$ns,
			'/admin/post-types/' . $key . '/duplicate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'duplicate' ),
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * Whether the caller may manage post types.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * Every stored definition, and the choices for the form.
	 *
	 * @return \WP_REST_Response
	 */
	public function index(): \WP_REST_Response {
		return $this->respond(
			array(
				'post_types'         => array_values( array_map( array( $this, 'shape' ), $this->types->all() ) ),
				'code_types'         => $this->codeTypes(),
				'move_to'            => $this->moveChoices(),
				'supports'           => PostTypeValidator::SUPPORTS,
				'collection_choices' => null === $this->links ? array() : $this->links->choices(),
				'templates'          => self::templateChoices(),
			)
		);
	}

	/**
	 * One definition.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function read( \WP_REST_Request $request ) {
		$def = $this->types->find( (string) $request['key'] );
		return null === $def ? $this->notFound() : $this->respond( $this->shape( $def ) + array( 'roles' => PostTypeCaps::choices() ) + $this->linked( $def ) );
	}

	/**
	 * Create a definition.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$def = $this->types->save( $this->input( $request ) );
		if ( is_wp_error( $def ) ) {
			return $def;
		}
		$linked = array();
		$body   = $request->get_json_params();
		$wanted = is_array( $body ) ? ( $body['collection'] ?? null ) : null;
		if ( is_array( $wanted ) && 'none' !== ( $wanted['action'] ?? 'none' ) ) {
			// The type is stored already; a failed link is reported next to it, never as a failed create.
			$result = $this->applyLink( (string) $def['key'], $wanted );
			$linked = is_wp_error( $result ) ? array( 'collection_error' => $result->get_error_message() ) : array( 'collection' => $result );
		}
		return $this->respond( $this->shape( $def ) + $linked, 201 );
	}

	/**
	 * Attach a stored collection to the type, or create one from a starter template.
	 *
	 * @param \WP_REST_Request $request Request: `action` (`attach` or `create`), `collection` or `template`, optional `title`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function link( \WP_REST_Request $request ) {
		$key = (string) $request['key'];
		if ( null === $this->types->find( $key ) ) {
			return $this->notFound();
		}
		$body   = $request->get_json_params();
		$result = $this->applyLink( $key, is_array( $body ) ? $body : array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->respond( array( 'collection' => $result ) + $this->linked( array( 'key' => $key ) ), 201 );
	}

	/**
	 * Run an attach or create request.
	 *
	 * @param string              $type Post type key.
	 * @param array<string,mixed> $body `action`, and `collection` or `template` and `title`.
	 * @return array<string,string>|\WP_Error The collection's key and title.
	 */
	private function applyLink( string $type, array $body ) {
		if ( null === $this->links ) {
			return new \WP_Error( 'nfields_collection_read_only', __( 'Collections cannot be edited here.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$action = (string) ( $body['action'] ?? '' );
		if ( 'attach' === $action ) {
			$ckey   = sanitize_key( (string) ( $body['collection'] ?? '' ) );
			$result = $this->links->attach( $ckey, $type );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			foreach ( $this->links->forType( $type ) as $row ) {
				if ( $row['key'] === $ckey ) {
					return array(
						'key'   => $row['key'],
						'title' => $row['title'],
					);
				}
			}
			return array(
				'key'   => $ckey,
				'title' => $ckey,
			);
		}
		if ( 'create' === $action ) {
			$title = trim( (string) ( $body['title'] ?? '' ) );
			if ( '' === $title ) {
				// Named after what people see (the singular label), not the key.
				$def = $this->types->find( $type );
				/* translators: %s: post type singular label. */
				$title = sprintf( __( '%s fields', 'normalized-fields' ), (string) ( $def['singular'] ?? $type ) );
			}
			$group = $this->links->create( $type, sanitize_key( (string) ( $body['template'] ?? 'blank' ) ), $title );
			return is_wp_error( $group ) ? $group : array(
				'key'   => (string) $group['key'],
				'title' => (string) $group['title'],
			);
		}
		return new \WP_Error( 'nfields_post_type_invalid', __( 'Choose attach or create.', 'normalized-fields' ), array( 'status' => 400 ) );
	}

	/**
	 * The collections that target a type.
	 *
	 * @param array<string,mixed> $def Definition.
	 * @return array<string,mixed>
	 */
	private function linked( array $def ): array {
		return array(
			'collections'        => null === $this->links ? array() : $this->links->forType( (string) $def['key'] ),
			'collection_choices' => null === $this->links ? array() : $this->links->choices(),
			'templates'          => self::templateChoices(),
		);
	}

	/**
	 * Starter templates as key and label.
	 *
	 * @return array<int,array{key:string,label:string}>
	 */
	private static function templateChoices(): array {
		$out = array();
		foreach ( PostTypeCollections::templates() as $key => $template ) {
			$out[] = array(
				'key'   => $key,
				'label' => $template['label'],
			);
		}
		return $out;
	}

	/**
	 * Update a definition; settings that are not sent keep their value.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		// The URL key, not `$request['key']`: a JSON body that carries a new `key` would shadow it.
		$old   = (string) ( $request->get_url_params()['key'] ?? $request['key'] );
		$input = $this->input( $request );
		if ( isset( $input['key'] ) && (string) $input['key'] !== $old ) {
			return $this->changeKey( $old, $input );
		}
		$def = $this->types->save( $input, $old );
		return is_wp_error( $def ) ? $def : $this->respond( $this->shape( $def ) );
	}

	/**
	 * Rename a post type: store the new key, point collection location rules at it and queue the job that moves the
	 * posts. When no job can run (schema behind), the answer lists the posts left under the old key.
	 *
	 * @param string              $old   Current key.
	 * @param array<string,mixed> $input New settings with the new `key`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function changeKey( string $old, array $input ) {
		$def = $this->types->rekey( $old, $input );
		if ( is_wp_error( $def ) ) {
			return $def;
		}
		$new     = (string) $def['key'];
		$changed = null === $this->rules ? array() : $this->rules->rename( $old, $new );
		$job     = '';
		if ( null !== $this->jobs && array() !== $this->counts( $old ) ) {
			$job = $this->jobs->start(
				'post_type_posts',
				array(
					'action' => PostTypePostsJob::MOVE,
					'from'   => $old,
					'to'     => $new,
				)
			);
		}
		return $this->respond(
			$this->shape( $def ) + array(
				'renamed_from' => $old,
				'collections'  => $changed,
				'job'          => $job,
				'orphaned'     => '' === $job ? $this->counts( $old ) : array(),
			)
		);
	}

	/**
	 * Copy a definition; the copy is inactive until turned on.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function duplicate( \WP_REST_Request $request ) {
		$def = $this->types->duplicate( (string) $request['key'] );
		return is_wp_error( $def ) ? $def : $this->respond( $this->shape( $def ), 201 );
	}

	/**
	 * Delete a definition. The posts stay in the database; the answer says how many there are, by status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ) {
		$key    = (string) $request['key'];
		$counts = $this->counts( $key );
		$choice = (string) ( $request['posts'] ?? 'keep' );
		$target = sanitize_key( (string) ( $request['move_to'] ?? '' ) );
		if ( ! in_array( $choice, array( 'keep', 'move', 'trash' ), true ) ) {
			return new \WP_Error( 'nfields_post_type_invalid', __( 'Choose keep, move or trash for the posts.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( 'move' === $choice && ( '' === $target || $target === $key || ! self::moveTarget( $target ) ) ) {
			return new \WP_Error( 'nfields_post_type_invalid', __( 'Choose a content post type, such as Posts or Pages, to move the posts to.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( 'trash' === $choice && ( ! defined( 'EMPTY_TRASH_DAYS' ) || (int) EMPTY_TRASH_DAYS <= 0 ) ) {
			return new \WP_Error( 'nfields_trash_disabled', __( 'The trash is turned off on this site, so the posts cannot be trashed.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( ! $this->types->delete( $key ) ) {
			return $this->notFound();
		}
		$job = '';
		if ( 'keep' !== $choice && null !== $this->jobs && array() !== $counts ) {
			$job = $this->jobs->start(
				'post_type_posts',
				array(
					'action' => 'move' === $choice ? PostTypePostsJob::MOVE : PostTypePostsJob::TRASH,
					'from'   => $key,
					'to'     => $target,
				)
			);
		}
		return $this->respond(
			array(
				'deleted' => $key,
				'kept'    => '' === $job ? $counts : array(),
				'posts'   => $choice,
				'job'     => $job,
			)
		);
	}

	/**
	 * Posts of a type by status, every status counted.
	 *
	 * @param string $key Post type.
	 * @return array<string,int>
	 */
	private function counts( string $key ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_status, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = %s GROUP BY post_status ORDER BY post_status", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row->post_status ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * The settings the request carries.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private function input( \WP_REST_Request $request ): array {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : $request->get_params();
		// `capability_own` is a request flag, not a stored setting: the validator turns it into the capability type.
		return array_intersect_key( $body, PostTypeValidator::defaults() + array( 'capability_own' => false ) );
	}

	/**
	 * A definition as the admin gets it, with the post count and whether the type is registered now.
	 *
	 * @param array<string,mixed> $def Definition.
	 * @return array<string,mixed>
	 */
	private function shape( array $def ): array {
		return $def + array(
			'source'     => 'nfields',
			'registered' => post_type_exists( (string) $def['key'] ),
			'runtime'    => PostTypeRegistrar::state( $def ),
			'counts'     => $this->counts( (string) $def['key'] ),
		);
	}

	/**
	 * Post types a theme or plugin registered (not WordPress, not stored here), read-only, with an admin screen.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function codeTypes(): array {
		$stored = array_keys( $this->types->all() );
		$out    = array();
		foreach ( get_post_types( array( '_builtin' => false ), 'objects' ) as $key => $object ) {
			if ( in_array( $key, $stored, true ) || ! $object->show_ui ) {
				continue;
			}
			$counts = array();
			foreach ( (array) wp_count_posts( (string) $key ) as $status => $n ) {
				if ( (int) $n > 0 ) {
					$counts[ (string) $status ] = (int) $n;
				}
			}
			$out[] = array(
				'key'      => (string) $key,
				'plural'   => (string) $object->label,
				'singular' => (string) ( $object->labels->singular_name ?? $object->label ),
				'public'   => (bool) $object->public,
				'source'   => 'code',
				'active'   => true,
				'counts'   => $counts,
			);
		}
		return $out;
	}

	/**
	 * Content post types posts can be moved to when a type is deleted.
	 *
	 * @return array<int,array{key:string,label:string}>
	 */
	private function moveChoices(): array {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $key => $object ) {
			if ( self::moveTarget( (string) $key ) ) {
				$out[] = array(
					'key'   => (string) $key,
					'label' => (string) $object->label,
				);
			}
		}
		return $out;
	}

	/**
	 * Not found error.
	 *
	 * @return \WP_Error
	 */
	private function notFound(): \WP_Error {
		return new \WP_Error( 'nfields_post_type_not_found', __( 'Post type not found.', 'normalized-fields' ), array( 'status' => 404 ) );
	}

	/**
	 * Response with the no-store header.
	 *
	 * @param array<string,mixed> $data   Body.
	 * @param int                 $status Status.
	 * @return \WP_REST_Response
	 */
	private function respond( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Whether posts may be moved into a post type: a registered content type with an admin screen. Media, patterns,
	 * navigation menus, templates, global styles and fonts are WordPress internals and are never targets.
	 *
	 * @param string $type Post type key.
	 * @return bool
	 */
	private static function moveTarget( string $type ): bool {
		$internal = array( 'attachment', 'revision', 'nav_menu_item', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'customize_changeset', 'custom_css', 'oembed_cache', 'user_request' );
		$object   = get_post_type_object( $type );
		return $object instanceof \WP_Post_Type && $object->show_ui && ! in_array( $type, $internal, true );
	}
}

<?php
/**
 * `GET` and `PATCH /nfields/v1/{type}/{id}/fields` (contracts/rest.md).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Acf\LocalRegistry;
use NFields\Acf\PostId;
use NFields\Admin\ObjectFormScreens;
use NFields\Admin\OptionsPageRegistry;
use NFields\Admin\OptionsPages;
use NFields\Install\Upgrader;

/**
 * Reads and writes the exposed field values of one post, term, user, comment or options page.
 * Reads and writes go through the ACF-compatible API, so the storage layer, hooks and validation are the normal ones.
 */
final class ObjectFieldsController {

	/**
	 * Route namespace.
	 */
	public const NAMESPACE = 'nfields/v1';

	/**
	 * Resolved object of the current request: type, id, ACF `$post_id`, and the type's own screen params.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $target = null;

	/**
	 * Value reader: (field key, ACF post ID) => raw value.
	 *
	 * @var \Closure
	 */
	private \Closure $read;

	/**
	 * Value writer: (field key, value, ACF post ID) => bool.
	 *
	 * @var \Closure
	 */
	private \Closure $write;

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry $registry Collection registry.
	 * @param Exposure      $exposure Exposure rules.
	 * @param Headers       $headers  Cache headers.
	 * @param \Closure|null $read     Value reader override (tests).
	 * @param \Closure|null $write    Value writer override (tests).
	 */
	public function __construct(
		private readonly LocalRegistry $registry,
		private readonly Exposure $exposure,
		private readonly Headers $headers,
		?\Closure $read = null,
		?\Closure $write = null
	) {
		$this->read = $read ?? static fn( string $key, mixed $id ): mixed => get_field( $key, $id, false );
		// update_field() removes slashes, as ACF does; add them so a typed backslash is kept.
		$this->write = $write ?? static fn( string $key, mixed $value, mixed $id ): bool => (bool) update_field( $key, wp_slash( $value ), $id );
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/(?P<type>post|term|user|comment|options)/(?P<id>[A-Za-z0-9_\-]+)/fields',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'read' ),
					'permission_callback' => array( $this, 'canRead' ),
					'allow_batch'         => array( 'v1' => true ),
					'args'                => array(
						'fields' => array( 'type' => 'string' ),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'canEdit' ),
					'allow_batch'         => array( 'v1' => true ),
				),
			)
		);
	}

	/**
	 * Read permission, as in core for the object's type.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function canRead( \WP_REST_Request $request ): bool|\WP_Error {
		$target = $this->resolve( $request );
		if ( $target instanceof \WP_Error ) {
			return $target;
		}
		return $this->allowed( $this->mayRead( $target ) );
	}

	/**
	 * Edit permission: a logged-in user (cookie requests carry the REST nonce, application passwords authenticate in core) with the edit capability.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function canEdit( \WP_REST_Request $request ): bool|\WP_Error {
		$target = $this->resolve( $request );
		if ( $target instanceof \WP_Error ) {
			return $target;
		}
		return $this->allowed( is_user_logged_in() && $this->mayEdit( $target ) );
	}

	/**
	 * GET handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function read( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$target = $this->resolve( $request );
		if ( $target instanceof \WP_Error ) {
			return $target;
		}
		$exposed = $this->exposedFields( $target );
		$wanted  = $this->projection( (string) $request->get_param( 'fields' ), $exposed );
		if ( $wanted instanceof \WP_Error ) {
			return $wanted;
		}
		$values = array();
		if ( $this->valuesVisible( $target ) ) {
			foreach ( $wanted as $name => $sub_names ) {
				$values[ $name ] = $this->project( $exposed[ $name ], ( $this->read )( (string) $exposed[ $name ]['key'], $target['acf_id'] ), $sub_names );
			}
		}
		$protected = 'post' === $target['type'] && ! empty( $target['post']->post_password );
		return $this->headers->respond( $this->body( $target, $values ), $this->surrogate( $target ), $protected );
	}

	/**
	 * PATCH handler: validate everything, then write; nothing is saved when any value fails.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$target = $this->resolve( $request );
		if ( $target instanceof \WP_Error ) {
			return $target;
		}
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : $request->get_body_params();
		$in   = $body['fields'] ?? null;
		if ( ! is_array( $in ) || array() === $in || array_is_list( $in ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'Send a non-empty "fields" object.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$values = $this->apply( $target, $in );
		if ( $values instanceof \WP_Error ) {
			return $values;
		}
		return $this->headers->respond( $this->body( $target, $values ) );
	}

	/**
	 * Validate every submitted value, then write; nothing is saved when any value fails.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @param array<string,mixed> $in     Submitted values by field name.
	 * @return array<string,mixed>|\WP_Error Saved values by name.
	 */
	private function apply( array $target, array $in ): array|\WP_Error {
		$exposed = $this->exposedFields( $target );
		foreach ( array_keys( $in ) as $name ) {
			if ( ! isset( $exposed[ (string) $name ] ) ) {
				return $this->notExposed();
			}
		}
		$errors = array();
		foreach ( $in as $name => $value ) {
			if ( ! $this->validateTree( $exposed[ (string) $name ], $value, (string) $name, $errors ) ) {
				return $this->notExposed();
			}
		}
		if ( array() !== $errors ) {
			return new \WP_Error(
				'nfields_rest_validation_failed',
				__( 'Validation failed.', 'normalized-fields' ),
				array(
					'status' => 422,
					'errors' => $errors,
				)
			);
		}
		if ( ! Upgrader::isCurrent() ) {
			return new \WP_Error( 'nfields_rest_schema_outdated', __( 'The NF database needs updating before values can be saved.', 'normalized-fields' ), array( 'status' => 503 ) );
		}
		$values = array();
		\NFields\Plugin::writer()->together(
			$target['acf_id'],
			function () use ( $in, $exposed, $target, &$values ): void {
				foreach ( $in as $name => $value ) {
					$field = $exposed[ (string) $name ];
					$value = $this->filterHtml( $value );
					// The writer returns false for an unchanged value, so its result is not an error.
					( $this->write )( (string) $field['key'], $value, $target['acf_id'] );
					$values[ (string) $name ] = $this->project( $field, ( $this->read )( (string) $field['key'], $target['acf_id'] ), array() );
				}
			}
		);
		return $values;
	}

	/**
	 * Strip markup a user without `unfiltered_html` may not save, as core does for post content.
	 *
	 * @param mixed $value Submitted value (string, number or nested array).
	 * @return mixed
	 */
	private function filterHtml( mixed $value ): mixed {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return $value;
		}
		return map_deep( $value, static fn( $leaf ) => is_string( $leaf ) ? wp_kses_post( $leaf ) : $leaf );
	}

	/**
	 * Exposed field values of an object for the core `nfields` REST field. Empty when the visitor may not read it.
	 *
	 * @param string $type Object type: post, term, user or comment.
	 * @param int    $id   Object ID.
	 * @return array<string,mixed>
	 */
	public function valuesFor( string $type, int $id ): array {
		$target = $this->resolveTarget( $type, (string) $id );
		if ( $target instanceof \WP_Error || ! $this->mayRead( $target ) || ! $this->valuesVisible( $target ) ) {
			return array();
		}
		$exposed = $this->exposedFields( $target );
		$values  = array();
		foreach ( $exposed as $name => $field ) {
			$values[ $name ] = $this->project( $field, ( $this->read )( (string) $field['key'], $target['acf_id'] ), array() );
		}
		return $values;
	}

	/**
	 * The exposed fields of an object the visitor may read, with the ID the readers expect (Block Bindings use this).
	 * Null when the object is missing, private to this visitor, or a password-protected post.
	 *
	 * @param string $type Object type: post, term, user, comment or options.
	 * @param string $id   Object ID, or the options page slug.
	 * @return array{acf_id:mixed,fields:array<string,array<string,mixed>>}|null
	 */
	public function readable( string $type, string $id ): ?array {
		$target = $this->resolveTarget( $type, $id );
		if ( $target instanceof \WP_Error || ! $this->mayRead( $target ) || ! $this->valuesVisible( $target ) ) {
			return null;
		}
		return array(
			'acf_id' => $target['acf_id'],
			'fields' => $this->exposedFields( $target ),
		);
	}

	/**
	 * Save values from the core `nfields` REST field. Anonymous visitors save nothing.
	 *
	 * @param string              $type Object type: post, term, user or comment.
	 * @param int                 $id   Object ID.
	 * @param array<string,mixed> $in   Submitted values by field name.
	 * @return bool|\WP_Error
	 */
	public function saveFor( string $type, int $id, array $in ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return true;
		}
		$target = $this->resolveTarget( $type, (string) $id );
		if ( $target instanceof \WP_Error ) {
			return $target;
		}
		if ( ! $this->mayEdit( $target ) ) {
			return $this->allowed( false );
		}
		if ( array() === $in || array_is_list( $in ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'Send "nfields" as an object of field values.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$saved = $this->apply( $target, $in );
		return $saved instanceof \WP_Error ? $saved : true;
	}

	/**
	 * Response body.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @param array<string,mixed> $values Values by field name.
	 * @return array<string,mixed>
	 */
	private function body( array $target, array $values ): array {
		return array(
			'id'     => $target['id'],
			'type'   => $target['type'],
			'fields' => (object) $values,
		);
	}

	/**
	 * Validate a value and, for Series and groups, every sub-value (errors keyed by path such as `rows.0.s1`).
	 *
	 * @param array<string,mixed>  $field  Field definition.
	 * @param mixed                $value  Submitted value.
	 * @param string               $path   Error key.
	 * @param array<string,string> $errors Collected errors.
	 * @return bool False when the value names a sub-field that is not exposed.
	 */
	private function validateTree( array $field, mixed $value, string $path, array &$errors ): bool {
		$message = $this->validate( $field, $value );
		if ( null !== $message ) {
			$errors[ $path ] = $message;
		}
		if ( ! is_array( $field['sub_fields'] ?? null ) || ! is_array( $value ) ) {
			return true;
		}
		$rows = 'repeater' === ( $field['type'] ?? '' ) ? $value : array( $value );
		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$base = 'repeater' === ( $field['type'] ?? '' ) ? $path . '.' . $i : $path;
			foreach ( $row as $name => $sub_value ) {
				$sub = $this->subField( $field, (string) $name );
				if ( null === $sub || ! $this->validateTree( $sub, $sub_value, $base . '.' . $name, $errors ) ) {
					return false;
				}
			}
			foreach ( $field['sub_fields'] as $sub ) {
				if ( is_array( $sub ) && ! empty( $sub['required'] ) && $this->exposure->isExposed( $sub ) && ! array_key_exists( (string) $sub['name'], $row ) ) {
					$errors[ $base . '.' . $sub['name'] ] = $this->validate( $sub, null ) ?? __( 'Value is required', 'normalized-fields' );
				}
			}
		}
		return true;
	}

	/**
	 * Run `acf/validate_value` (and the required rule) on a top-level value.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Submitted value.
	 * @return string|null Error message, or null when valid.
	 */
	private function validate( array $field, mixed $value ): ?string {
		$input = 'nfields[' . (string) $field['name'] . ']';
		if ( ! empty( $field['required'] ) && ( null === $value || '' === $value || array() === $value ) ) {
			/* translators: %s: field label. */
			return sprintf( __( '%s value is required', 'normalized-fields' ), (string) ( $field['label'] ?? $field['name'] ) );
		}
		$number = NumberLimits::error( $field, $value );
		if ( null !== $number ) {
			return $number;
		}
		$media = ( new MediaLimits() )->check( $field, $value );
		if ( null !== $media ) {
			return $media;
		}
		$valid = true;
		foreach ( array( 'acf/validate_value', 'acf/validate_value/type=' . (string) $field['type'], 'acf/validate_value/key=' . (string) $field['key'], 'acf/validate_value/name=' . (string) $field['name'] ) as $hook ) {
			$valid = apply_filters( $hook, $valid, $value, $field, $input ); // phpcs:ignore WordPress.NamingConventions.ValidHookName
		}
		if ( true === $valid ) {
			return null;
		}
		return is_string( $valid ) && '' !== $valid ? wp_strip_all_tags( $valid ) : __( 'Invalid value.', 'normalized-fields' );
	}

	/**
	 * Resolve and remember the object of a request, or the error.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function resolve( \WP_REST_Request $request ): array|\WP_Error {
		return $this->resolveTarget( (string) $request['type'], (string) $request['id'] );
	}

	/**
	 * Resolve and remember an object by type and ID.
	 *
	 * @param string $type Object type.
	 * @param string $id   Object ID or options slug.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function resolveTarget( string $type, string $id ): array|\WP_Error {
		if ( null !== $this->target && $this->target['type'] === $type && (string) $this->target['id'] === $id ) {
			return $this->target;
		}
		$target = 'options' === $type ? $this->resolveOptions( sanitize_key( $id ) ) : $this->resolveObject( $type, absint( $id ), $id );
		if ( null === $target ) {
			return new \WP_Error( 'nfields_rest_object_not_found', __( 'Object not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$this->target = $target;
		return $target;
	}

	/**
	 * Resolve a post, term, user or comment.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object ID.
	 * @param string $raw  ID as sent (must be all digits).
	 * @return array<string,mixed>|null
	 */
	private function resolveObject( string $type, int $id, string $raw ): ?array {
		if ( $id < 1 || (string) $id !== $raw ) {
			return null;
		}
		switch ( $type ) {
			case 'post':
				$post = get_post( $id );
				if ( ! $post instanceof \WP_Post ) {
					return null;
				}
				return array(
					'type'   => 'post',
					'id'     => $id,
					'acf_id' => $id,
					'post'   => $post,
					'screen' => 'nav_menu_item' === $post->post_type ? ObjectFormScreens::menuItemScreens( ObjectFormScreens::menuOfItem( $id ) )[0] : array(
						'post_type'   => $post->post_type,
						'post'        => (string) $id,
						'post_status' => $post->post_status,
					),
				);
			case 'term':
				$term = get_term( $id );
				if ( ! $term instanceof \WP_Term ) {
					return null;
				}
				return array(
					'type'   => 'term',
					'id'     => $id,
					'acf_id' => 'term_' . $id,
					'term'   => $term,
					'screen' => 'nav_menu' === $term->taxonomy ? ObjectFormScreens::menuScreens( $id )[0] : array( 'taxonomy' => $term->taxonomy ),
				);
			case 'user':
				$user = get_userdata( $id );
				if ( ! $user instanceof \WP_User ) {
					return null;
				}
				return array(
					'type'   => 'user',
					'id'     => $id,
					'acf_id' => 'user_' . $id,
					'user'   => $user,
					'screen' => array(
						'user_form' => 'edit',
						'user_role' => (string) ( $user->roles[0] ?? '' ),
					),
				);
			default:
				$comment = get_comment( $id );
				if ( ! $comment instanceof \WP_Comment ) {
					return null;
				}
				return array(
					'type'    => 'comment',
					'id'      => $id,
					'acf_id'  => 'comment_' . $id,
					'comment' => $comment,
					'screen'  => array( 'comment' => 'comment' ),
				);
		}
	}

	/**
	 * Resolve an options page by slug (`option` is the default page).
	 *
	 * @param string $slug Options page slug.
	 * @return array<string,mixed>|null
	 */
	private function resolveOptions( string $slug ): ?array {
		if ( '' === $slug ) {
			return null;
		}
		$page = OptionsPages::definition( $slug );
		return array(
			'type'   => 'options',
			'id'     => $slug,
			'acf_id' => OptionsPageRegistry::storageId( $page ),
			'cap'    => $page['capability'],
			'screen' => array( 'options_page' => 'option' === $slug ? 'acf-options' : $slug ),
		);
	}

	/**
	 * Core-style permission result: true, 401 for visitors, 403 for users.
	 *
	 * @param bool $ok Whether access is allowed.
	 * @return bool|\WP_Error
	 */
	private function allowed( bool $ok ): bool|\WP_Error {
		if ( $ok ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'normalized-fields' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Whether the current visitor may read the object, as core decides.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @return bool
	 */
	private function mayRead( array $target ): bool {
		switch ( $target['type'] ) {
			case 'post':
				$post = $target['post'];
				$type = get_post_type_object( $post->post_type );
				if ( current_user_can( 'edit_post', $post->ID ) ) {
					return true;
				}
				return 'publish' === $post->post_status && null !== $type && ! empty( $type->public );
			case 'term':
				$tax = get_taxonomy( $target['term']->taxonomy );
				return current_user_can( 'edit_term', $target['id'] ) || ( false !== $tax && ! empty( $tax->public ) );
			case 'user':
				return get_current_user_id() === $target['id']
					|| current_user_can( 'list_users' )
					|| count_user_posts( $target['id'], get_post_types( array( 'public' => true ) ), true ) > 0;
			case 'comment':
				if ( current_user_can( 'edit_comment', $target['id'] ) ) {
					return true;
				}
				$comment = $target['comment'];
				$parent  = get_post( (int) $comment->comment_post_ID );
				$type    = (string) $comment->comment_type;
				if ( ! $parent instanceof \WP_Post || 'publish' !== $parent->post_status || ! empty( $parent->post_password ) ) {
					return false;
				}
				$post_type = get_post_type_object( $parent->post_type );
				// Only approved public comments on public post types; notes and other internal types stay private.
				return '1' === (string) $comment->comment_approved
					&& in_array( $type, array( '', 'comment', 'pingback', 'trackback' ), true )
					&& null !== $post_type && ! empty( $post_type->public );
			default:
				return $this->optionsAllowed( 'read', $target );
		}
	}

	/**
	 * Whether the current user may edit the object.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @return bool
	 */
	private function mayEdit( array $target ): bool {
		return match ( $target['type'] ) {
			'post'    => current_user_can( 'edit_post', $target['id'] ),
			'term'    => current_user_can( 'edit_term', $target['id'] ),
			'user'    => current_user_can( 'edit_user', $target['id'] ),
			'comment' => current_user_can( 'edit_comment', $target['id'] ),
			default   => $this->optionsAllowed( 'write', $target ),
		};
	}

	/**
	 * Options pages: anyone may read exposed fields, the page's capability writes; both filterable. A page that keeps its
	 * values on a post, term, user or comment needs the capability to read too, as that object may be private.
	 *
	 * @param string              $context `read` or `write`.
	 * @param array<string,mixed> $target  Resolved options page.
	 * @return bool
	 */
	private function optionsAllowed( string $context, array $target ): bool {
		$open       = 'read' === $context && 'option' === PostId::decode( $target['acf_id'] )['type'];
		$default    = $open ? '' : (string) $target['cap'];
		$capability = (string) apply_filters( 'nfields/rest/options_capability', $default, $context ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return '' === $capability || current_user_can( $capability );
	}

	/**
	 * Whether values may be returned: a password-protected post gives none to someone who cannot edit it and has not entered the password.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @return bool
	 */
	private function valuesVisible( array $target ): bool {
		if ( 'post' !== $target['type'] ) {
			return true;
		}
		$post = $target['post'];
		return current_user_can( 'edit_post', $post->ID ) || ! post_password_required( $post );
	}

	/**
	 * Surrogate keys for an anonymous GET.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @return string[]
	 */
	private function surrogate( array $target ): array {
		if ( 'post' === $target['type'] ) {
			return array( 'nfields-pt-' . $target['post']->post_type, 'nfields-obj-' . $target['id'] );
		}
		return array( 'nfields-obj-' . $target['type'] . '-' . $target['id'] );
	}

	/**
	 * Top-level exposed fields of every active collection matching the object, by name.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @return array<string,array<string,mixed>>
	 */
	private function exposedFields( array $target ): array {
		$screens = array( $target['screen'] );
		if ( 'user' === $target['type'] ) {
			$screens[] = array(
				'user_form' => 'all',
				'user_role' => $target['screen']['user_role'],
			);
		}
		$out = array();
		foreach ( $screens as $screen ) {
			foreach ( $this->registry->groups( $screen ) as $group ) {
				if ( isset( $group['active'] ) && ! $group['active'] ) {
					continue;
				}
				foreach ( $this->registry->loadedFields( (string) $group['key'] ) as $field ) {
					$name = (string) ( $field['name'] ?? '' );
					if ( '' !== $name && $this->exposure->isExposed( $field ) && ! isset( $out[ $name ] ) ) {
						$out[ $name ] = $field;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Parse `fields=a,b,sub.name` into `name => [sub names]` (empty list: every exposed sub-field).
	 *
	 * @param string                            $param   Raw parameter.
	 * @param array<string,array<string,mixed>> $exposed Exposed fields by name.
	 * @return array<string,string[]>|\WP_Error
	 */
	private function projection( string $param, array $exposed ): array|\WP_Error {
		if ( '' === trim( $param ) ) {
			return array_map( static fn(): array => array(), $exposed );
		}
		$wanted = array();
		foreach ( explode( ',', $param ) as $part ) {
			$bits = explode( '.', trim( $part ), 2 );
			$name = $bits[0];
			if ( ! isset( $exposed[ $name ] ) ) {
				return $this->notExposed();
			}
			$wanted[ $name ] = $wanted[ $name ] ?? array();
			if ( isset( $bits[1] ) ) {
				if ( null === $this->subField( $exposed[ $name ], $bits[1] ) ) {
					return $this->notExposed();
				}
				$wanted[ $name ][] = $bits[1];
			}
		}
		return $wanted;
	}

	/**
	 * An exposed direct sub-field by name, or null.
	 *
	 * @param array<string,mixed> $field Container field.
	 * @param string              $name  Sub-field name.
	 * @return array<string,mixed>|null
	 */
	private function subField( array $field, string $name ): ?array {
		foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
			if ( is_array( $sub ) && ( $sub['name'] ?? '' ) === $name && $this->exposure->isExposed( $sub ) ) {
				return $sub;
			}
		}
		return null;
	}

	/**
	 * Strip hidden sub-fields from a container's value (shared with `/query`).
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Raw value.
	 * @param string[]            $only  Sub-field names to keep; empty keeps every exposed one.
	 * @return mixed
	 */
	private function project( array $field, mixed $value, array $only ): mixed {
		return $this->exposure->project( $field, $value, $only );
	}

	/**
	 * The 400 for an unknown or hidden field; the message never says which.
	 *
	 * @return \WP_Error
	 */
	private function notExposed(): \WP_Error {
		return new \WP_Error( 'nfields_rest_field_not_exposed', __( 'Unknown field.', 'normalized-fields' ), array( 'status' => 400 ) );
	}
}

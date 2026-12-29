<?php
/**
 * `GET /nfields/v1/admin/objects/{type}/{id}/form` and `PUT .../values`: the data behind the React edit form.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

use NFields\Collections\CollectionSanitizer;
use NFields\Acf\FieldHooks;
use NFields\Acf\LinkValue;
use NFields\Acf\LocalRegistry;
use NFields\Admin\HistoryText;
use NFields\Admin\ObjectFormScreens;
use NFields\Admin\OptionsHistory;
use NFields\Admin\OptionsPageRegistry;
use NFields\Admin\OptionsPages;
use NFields\Core\PluginSettings;
use NFields\Install\Upgrader;

/**
 * Serves the collections that apply to one object, with their field definitions and raw values, and saves
 * submitted values by field key. Logged-in editors only; not limited to `show_in_rest` fields.
 */
final class AdminObjectFormController {

	/**
	 * Saves in one answer of the history route.
	 */
	private const HISTORY_PAGE = 10;

	/**
	 * Value reader: (field key, ACF post ID) => raw value.
	 *
	 * @var \Closure
	 */
	private \Closure $read;

	/**
	 * Value writer: (field key, value, ACF post ID) => mixed.
	 *
	 * @var \Closure
	 */
	private \Closure $write;

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry       $registry Collection registry.
	 * @param Headers             $headers  Cache headers.
	 * @param \Closure|null       $read     Value reader override (tests).
	 * @param \Closure|null       $write    Value writer override (tests).
	 * @param OptionsHistory|null $history Options page history; none when null.
	 */
	public function __construct(
		private readonly LocalRegistry $registry,
		private readonly Headers $headers,
		?\Closure $read = null,
		?\Closure $write = null,
		private readonly ?OptionsHistory $history = null
	) {
		$this->read = $read ?? static fn( string $key, mixed $id ): mixed => get_field( $key, $id, false );
		// update_field() removes slashes, as ACF does; add them so a typed backslash is kept.
		$this->write = $write ?? static fn( string $key, mixed $value, mixed $id ): mixed => update_field( $key, wp_slash( $value ), $id );
	}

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
		$base = '/admin/objects/(?P<type>post|term|user|comment|options)/(?P<id>[A-Za-z0-9_\-]+)';
		register_rest_route(
			CollectionsController::NAMESPACE,
			$base . '/form',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'form' ),
				'args'                => self::menuArg(),
				'permission_callback' => array( $this, 'canEdit' ),
			)
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			$base . '/values',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'save' ),
				'args'                => self::menuArg(),
				'permission_callback' => array( $this, 'canEdit' ),
			)
		);
		$history = '/admin/objects/(?P<type>options)/(?P<id>[A-Za-z0-9_\-]+)/history';
		register_rest_route(
			CollectionsController::NAMESPACE,
			$history,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'history' ),
				'permission_callback' => array( $this, 'canEdit' ),
				'args'                => array(
					'before' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			$history . '/(?P<entry>\d+)/restore',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => array( $this, 'canEdit' ),
			)
		);
	}

	/**
	 * Route argument naming the menu a menu item is being added to.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function menuArg(): array {
		return array(
			'menu' => array(
				'type'              => 'integer',
				'required'          => false,
				'sanitize_callback' => 'absint',
			),
		);
	}

	/**
	 * Permission: a logged-in user who may edit the object.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function canEdit( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'normalized-fields' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$target = $this->resolve( (string) $request['type'], (string) $request['id'], absint( $request['menu'] ?? 0 ) );
		if ( null === $target ) {
			return new \WP_Error( 'nfields_rest_object_not_found', __( 'Object not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$ok = match ( $target['type'] ) {
			'post'    => current_user_can( 'edit_post', $target['id'] ),
			'term'    => 0 === $target['id'] ? current_user_can( get_taxonomy( (string) $target['screen']['taxonomy'] )->cap->edit_terms ) : current_user_can( 'edit_term', $target['id'] ),
			'user'    => 0 === $target['id'] ? current_user_can( 'create_users' ) : current_user_can( 'edit_user', $target['id'] ),
			'comment' => current_user_can( 'edit_comment', $target['id'] ),
			default   => current_user_can( (string) ( $target['cap'] ?? 'manage_options' ) ),
		};
		if ( $ok ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'normalized-fields' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * GET handler: matching collections, their fields and the raw values by field key. `stored` holds the saved value
	 * of fields an `acf/prepare_field` callback filled in.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function form( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$target = $this->resolve( (string) $request['type'], (string) $request['id'], absint( $request['menu'] ?? 0 ) );
		if ( null === $target ) {
			return new \WP_Error( 'nfields_rest_object_not_found', __( 'Object not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$collections = array();
		$values      = array();
		$stored      = array();
		foreach ( $this->collections( $target ) as $group ) {
			$fields = array();
			foreach ( $this->registry->loadedFields( (string) $group['key'] ) as $field ) {
				$key   = (string) $field['key'];
				$value = null === $target['acf_id'] ? null : ( $this->read )( $key, $target['acf_id'] );
				$field = FieldHooks::prepare( $field, $value );
				if ( false === $field ) {
					continue; // Hidden: the form neither shows nor sends it, so its value stays.
				}
				if ( $field['value'] !== $value ) {
					$stored[ $key ] = $value; // A callback filled the field in: the form saves what it shows.
				}
				$values[ $key ] = $field['value'];
				unset( $field['value'] );
				$fields[] = $field;
			}
			$collections[] = array(
				'key'    => (string) $group['key'],
				'title'  => (string) ( $group['title'] ?? '' ),
				'fields' => CollectionSanitizer::forDisplay( $fields ),
			);
		}
		return $this->headers->respond(
			array(
				'id'          => $target['id'],
				'type'        => $target['type'],
				'collections' => $collections,
				'values'      => (object) $values,
				'stored'      => (object) $stored,
			),
			array(),
			true
		);
	}

	/**
	 * PUT handler: validate every value, then write; nothing is saved when any value fails.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$target = $this->resolve( (string) $request['type'], (string) $request['id'], absint( $request['menu'] ?? 0 ) );
		if ( null === $target ) {
			return new \WP_Error( 'nfields_rest_object_not_found', __( 'Object not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		if ( 0 === $target['id'] ) {
			return new \WP_Error( 'rest_invalid_param', __( 'The object does not exist yet.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$body = $request->get_json_params();
		$in   = is_array( $body ) ? ( $body['values'] ?? null ) : null;
		if ( ! is_array( $in ) || array() === $in || array_is_list( $in ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'Send a non-empty "values" object.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( ! Upgrader::isCurrent() ) {
			return new \WP_Error( 'nfields_rest_schema_outdated', __( 'The NF database needs updating before values can be saved.', 'normalized-fields' ), array( 'status' => 503 ) );
		}
		$checked = $this->check( $target, $in );
		if ( $checked instanceof \WP_Error ) {
			return $checked;
		}
		return $this->headers->respond(
			array(
				'id'     => $target['id'],
				'type'   => $target['type'],
				'values' => (object) $this->persist( $target, $checked ),
			),
			array(),
			true
		);
	}

	/**
	 * Write checked values and read them back; an options page save is recorded in the history when that is on.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @param array<string,mixed> $in     Values from `check()`.
	 * @return array<string,mixed> The stored values by field key.
	 */
	private function persist( array $target, array $in ): array {
		$track = 'options' === $target['type'] && null !== $this->history && $this->history->enabled();
		$old   = array();
		if ( $track ) {
			foreach ( $in as $key => $value ) {
				$old[ (string) $key ] = ( $this->read )( (string) $key, $target['acf_id'] );
			}
		}
		$saved = array();
		\NFields\Plugin::writer()->together(
			$target['acf_id'],
			function () use ( $in, $target, &$saved ): void {
				foreach ( $in as $key => $value ) {
					// The writer returns false for an unchanged value, so its result is not an error.
					( $this->write )( (string) $key, $value, $target['acf_id'] );
					$saved[ (string) $key ] = ( $this->read )( (string) $key, $target['acf_id'] );
				}
			}
		);
		if ( $track ) {
			$known   = $this->knownFields( $target );
			$changes = array();
			foreach ( $saved as $key => $new ) {
				$field = $known[ $key ];
				// A password is never stored, not even as a change; a change of nothing else is no entry.
				$before = OptionsHistory::redact( array( $field ), array( $key => $old[ $key ] ) )[ $key ] ?? null;
				$after  = OptionsHistory::redact( array( $field ), array( $key => $new ) )[ $key ] ?? null;
				if ( HistoryText::same( $field, $before, $after ) ) {
					continue;
				}
				$changes[ $key ] = array(
					'label' => (string) ( '' !== (string) ( $field['label'] ?? '' ) ? $field['label'] : ( $field['name'] ?? $key ) ),
					'old'   => $before,
					'new'   => $after,
				);
			}
			$this->history->record( (string) $target['id'], get_current_user_id(), $changes );
		}
		return $saved;
	}

	/**
	 * GET handler: the saves recorded for an options page, newest first, ten at a time.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function history( \WP_REST_Request $request ): \WP_REST_Response {
		$target  = $this->resolve( 'options', (string) $request['id'] );
		$known   = null === $target ? array() : $this->knownFields( $target );
		$found   = null === $target || null === $this->history ? array() : $this->history->entries( (string) $target['id'], self::HISTORY_PAGE + 1, absint( $request['before'] ) );
		$text    = new HistoryText( new PluginSettings() );
		$entries = array();
		foreach ( array_slice( $found, 0, self::HISTORY_PAGE ) as $entry ) {
			$fields = array();
			foreach ( $entry['fields'] as $change ) {
				$field = $known[ $change['key'] ] ?? array();
				if ( 'password' === ( $field['type'] ?? '' ) ) {
					continue; // The field became a password after this save.
				}
				list( $old, $new ) = $text->pair( $field, $change['old'], $change['new'] );
				$fields[]          = array(
					'key'        => $change['key'],
					'label'      => $change['label'],
					'old'        => $old,
					'new'        => $new,
					'restorable' => self::canRestore( $field ),
				);
			}
			$entry['fields'] = $fields;
			$entries[]       = $entry;
		}
		return $this->headers->respond(
			array(
				'enabled' => null !== $this->history && $this->history->enabled(),
				'entries' => $entries,
				'more'    => count( $found ) > self::HISTORY_PAGE,
			),
			array(),
			true
		);
	}

	/**
	 * Whether a recorded value of a field can be put back: the field is still on the page, and holds no password. A Series
	 * with a password inside was stored without it, so putting it back would clear the password.
	 *
	 * @param array<string,mixed> $field Field definition; an empty one when the field is gone.
	 * @return bool
	 */
	private static function canRestore( array $field ): bool {
		return array() !== $field && ! OptionsHistory::holdsPassword( $field );
	}

	/**
	 * POST handler: put an options page back to the values it had before one recorded save. The values go through
	 * the normal save: checked first, written with `update_field()`, and recorded as a new save.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$target = $this->resolve( 'options', (string) $request['id'] );
		$entry  = null === $this->history ? null : $this->history->find( absint( $request['entry'] ) );
		if ( null === $target || null === $entry || OptionsHistory::page( (string) $target['id'] ) !== $entry['page'] ) {
			return new \WP_Error( 'nfields_rest_history_not_found', __( 'This save is not in the history.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		if ( ! Upgrader::isCurrent() ) {
			return new \WP_Error( 'nfields_rest_schema_outdated', __( 'The NF database needs updating before values can be saved.', 'normalized-fields' ), array( 'status' => 503 ) );
		}
		$known = $this->knownFields( $target );
		$in    = array();
		foreach ( $entry['fields'] as $change ) {
			if ( self::canRestore( $known[ $change['key'] ] ?? array() ) ) {
				// A field that had no value yet goes back to empty.
				$in[ $change['key'] ] = $change['old'] ?? '';
			}
		}
		if ( array() === $in ) {
			return new \WP_Error( 'rest_invalid_param', __( 'Nothing in this save can be restored.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$checked = $this->check( $target, $in );
		if ( $checked instanceof \WP_Error ) {
			return $checked;
		}
		return $this->headers->respond(
			array(
				'id'     => $target['id'],
				'type'   => $target['type'],
				'values' => (object) $this->persist( $target, $checked ),
			),
			array(),
			true
		);
	}

	/**
	 * Fields of the collections that apply to an object, by field key.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @return array<string,array<string,mixed>>
	 */
	private function knownFields( array $target ): array {
		$known = array();
		foreach ( $this->collections( $target ) as $group ) {
			foreach ( $this->registry->loadedFields( (string) $group['key'] ) as $field ) {
				$known[ (string) $field['key'] ] = $field;
			}
		}
		return $known;
	}

	/**
	 * Filter and validate submitted values for an object; nothing is written.
	 *
	 * @param array<string,mixed> $target Resolved object (`resolve()` shape).
	 * @param array<string,mixed> $in     Submitted values by field key.
	 * @return array<string,mixed>|\WP_Error Values to write, or the 400 / 422 error.
	 */
	public function check( array $target, array $in ): array|\WP_Error {
		$known  = $this->knownFields( $target );
		$errors = array();
		foreach ( $in as $key => $value ) {
			if ( ! isset( $known[ (string) $key ] ) ) {
				return new \WP_Error( 'nfields_rest_field_not_exposed', __( 'Unknown field.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			$in[ $key ] = $this->filterHtml( $value );
		}
		foreach ( $in as $key => $value ) {
			$this->validateTree( FieldHooks::withoutHiddenRules( $known[ (string) $key ] ), $value, (string) $key, $errors );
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
		return $in;
	}

	/**
	 * Write checked values to an object.
	 *
	 * @param array<string,mixed> $in     Values from `check()`.
	 * @param mixed               $acf_id ACF object ID (`user_12`).
	 * @return void
	 */
	public function write( array $in, mixed $acf_id ): void {
		\NFields\Plugin::writer()->together(
			$acf_id,
			function () use ( $in, $acf_id ): void {
				foreach ( $in as $key => $value ) {
					( $this->write )( (string) $key, $value, $acf_id );
				}
			}
		);
	}

	/**
	 * Fields of the collections that apply to an object, by field key, for callers outside REST.
	 *
	 * @param array<string,mixed> $target Resolved object (`target()` shape).
	 * @return array<string,array<string,mixed>>
	 */
	public function fieldsOf( array $target ): array {
		return $this->knownFields( $target );
	}

	/**
	 * Resolve an object by type and ID for callers outside REST.
	 *
	 * @param string $type Object type.
	 * @param string $id   Object ID, `new` for a user being added, or `new-<taxonomy>` for a term being added.
	 * @return array<string,mixed>|null
	 */
	public function target( string $type, string $id ): ?array {
		return $this->resolve( $type, $id );
	}

	/**
	 * Active collections matching the object.
	 *
	 * @param array<string,mixed> $target Resolved object.
	 * @return array<int,array<string,mixed>>
	 */
	private function collections( array $target ): array {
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
				if ( ( isset( $group['active'] ) && ! $group['active'] ) || isset( $out[ (string) $group['key'] ] ) ) {
					continue;
				}
				$out[ (string) $group['key'] ] = $group;
			}
		}
		return array_values( $out );
	}

	/**
	 * Strip markup a user without `unfiltered_html` may not save.
	 *
	 * @param mixed $value Submitted value.
	 * @return mixed
	 */
	private function filterHtml( mixed $value ): mixed {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return $value;
		}
		return map_deep( $value, static fn( $leaf ) => is_string( $leaf ) ? wp_kses_post( $leaf ) : $leaf );
	}

	/**
	 * Validate a value and, for Series and groups, every sub-value; errors are keyed by path (`field_rows.0.field_s1`).
	 *
	 * @param array<string,mixed>  $field  Field definition.
	 * @param mixed                $value  Submitted value.
	 * @param string               $path   Error key.
	 * @param array<string,string> $errors Collected errors.
	 * @return void
	 */
	private function validateTree( array $field, mixed $value, string $path, array &$errors ): void {
		$message = $this->validate( $field, $value );
		if ( null !== $message ) {
			$errors[ $path ] = $message;
		}
		if ( ! is_array( $field['sub_fields'] ?? null ) || ! in_array( $field['type'] ?? '', array( 'repeater', 'group' ), true ) ) {
			return;
		}
		$series = 'repeater' === $field['type'];
		$rows   = is_array( $value ) ? ( $series ? $value : array( $value ) ) : array();
		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$base = $series ? $path . '.' . $i : $path;
			foreach ( $field['sub_fields'] as $sub ) {
				if ( ! is_array( $sub ) ) {
					continue;
				}
				$sub_key = (string) $sub['key'];
				$sub_val = $row[ $sub_key ] ?? ( $row[ (string) $sub['name'] ] ?? null );
				$this->validateTree( $sub, $sub_val, $base . '.' . $sub_key, $errors );
			}
		}
	}

	/**
	 * Required rule and `acf/validate_value` for one value.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Submitted value.
	 * @return string|null Error message, or null when valid.
	 */
	private function validate( array $field, mixed $value ): ?string {
		if ( ! empty( $field['required'] ) && ( null === $value || '' === $value || array() === $value ) ) {
			/* translators: %s: field label. */
			return sprintf( __( '%s value is required', 'normalized-fields' ), (string) ( $field['label'] ?? $field['name'] ) );
		}
		$number = NumberLimits::error( $field, $value );
		if ( null !== $number ) {
			return $number;
		}
		$rows = $this->rowLimit( $field, $value );
		if ( null !== $rows ) {
			return $rows;
		}
		if ( 'link' === ( $field['type'] ?? '' ) ) {
			$link = LinkValue::error( $field, $value );
			if ( null !== $link ) {
				return $link;
			}
		}
		$media = ( new MediaLimits() )->check( $field, $value );
		if ( null !== $media ) {
			return $media;
		}
		$input = 'nfields[' . (string) $field['key'] . ']';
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
	 * Minimum and maximum rows of a Series. The minimum applies once a row exists or the Series is required, so an
	 * empty optional Series never blocks saving a post.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Submitted value.
	 * @return string|null Error message, or null when within the limits (or not a Series).
	 */
	private function rowLimit( array $field, mixed $value ): ?string {
		if ( 'repeater' !== ( $field['type'] ?? '' ) ) {
			return null;
		}
		$count = is_array( $value ) ? count( $value ) : 0;
		$min   = max( 0, (int) ( $field['min'] ?? 0 ) );
		$max   = max( 0, (int) ( $field['max'] ?? 0 ) );
		$label = (string) ( $field['label'] ?? $field['name'] ?? '' );
		if ( $max > 0 && $count > $max ) {
			/* translators: 1: field label, 2: maximum rows. */
			return sprintf( _n( '%1$s allows at most %2$d row.', '%1$s allows at most %2$d rows.', $max, 'normalized-fields' ), $label, $max );
		}
		if ( $min > 0 && $count < $min && ( $count > 0 || ! empty( $field['required'] ) ) ) {
			/* translators: 1: field label, 2: minimum rows. */
			return sprintf( _n( '%1$s needs at least %2$d row.', '%1$s needs at least %2$d rows.', $min, 'normalized-fields' ), $label, $min );
		}
		return null;
	}

	/**
	 * Resolve an object by type and ID.
	 *
	 * @param string $type Object type.
	 * @param string $id   Object ID or options slug.
	 * @param int    $menu Menu a menu item is being added to (0 when none).
	 * @return array<string,mixed>|null
	 */
	private function resolve( string $type, string $id, int $menu = 0 ): ?array {
		if ( 'options' === $type ) {
			$slug = sanitize_key( $id );
			if ( '' === $slug || ! OptionsPages::isKnown( $this->registry, $slug ) ) {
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
		if ( 'user' === $type && 'new' === $id ) {
			return array(
				'type'   => 'user',
				'id'     => 0,
				'acf_id' => null,
				'screen' => array(
					'user_form' => 'add',
					'user_role' => '',
				),
			);
		}
		if ( 'term' === $type && str_starts_with( $id, 'new-' ) ) {
			$taxonomy = substr( $id, 4 );
			return taxonomy_exists( $taxonomy ) ? array(
				'type'   => 'term',
				'id'     => 0,
				'acf_id' => null,
				'screen' => array( 'taxonomy' => $taxonomy ),
			) : null;
		}
		$num = absint( $id );
		if ( $num < 1 || (string) $num !== $id ) {
			return null;
		}
		switch ( $type ) {
			case 'post':
				$post = get_post( $num );
				if ( $post instanceof \WP_Post && 'nav_menu_item' === $post->post_type ) {
					return array(
						'type'   => 'post',
						'id'     => $num,
						'acf_id' => $num,
						'screen' => ObjectFormScreens::menuItemScreens( ObjectFormScreens::menuOfItem( $num, $menu ) )[0],
					);
				}
				return $post instanceof \WP_Post ? array(
					'type'   => 'post',
					'id'     => $num,
					'acf_id' => $num,
					'screen' => array(
						'post_type'   => $post->post_type,
						'post'        => (string) $num,
						'post_status' => $post->post_status,
					),
				) : null;
			case 'term':
				$term = get_term( $num );
				return $term instanceof \WP_Term ? array(
					'type'   => 'term',
					'id'     => $num,
					'acf_id' => 'term_' . $num,
					'screen' => 'nav_menu' === $term->taxonomy ? ObjectFormScreens::menuScreens( $num )[0] : array( 'taxonomy' => $term->taxonomy ),
				) : null;
			case 'user':
				$user = get_userdata( $num );
				return $user instanceof \WP_User ? array(
					'type'   => 'user',
					'id'     => $num,
					'acf_id' => 'user_' . $num,
					'screen' => array(
						'user_form' => 'edit',
						'user_role' => (string) ( $user->roles[0] ?? '' ),
					),
				) : null;
			default:
				return get_comment( $num ) instanceof \WP_Comment ? array(
					'type'   => 'comment',
					'id'     => $num,
					'acf_id' => 'comment_' . $num,
					'screen' => array( 'comment' => 'comment' ),
				) : null;
		}
	}
}

<?php
/**
 * `GET /nf/v1/admin/collections`: admin-private list of every registered collection.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

use NF\Acf\FieldRegistrar;
use NF\Acf\LocalRegistry;
use NF\Collections\AcfAdopter;
use NF\Collections\CollectionRepository;
use NF\Collections\CollectionSanitizer;
use NF\Plugin;

/**
 * Lists collections for the admin screen. Administrators only.
 *
 * Registered in every site mode (owner 2026-12-12: NF shows what ACF holds, it never hides it). With ACF off the
 * list is NF's registry; with ACF active it is ACF's own field groups (database, JSON and PHP), each marked with
 * the plugin that owns its values.
 */
final class AdminCollectionsController {

	/**
	 * Capability required for the admin routes.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry             $registry       Collection registry (ACF off).
	 * @param \Closure|null             $acfGroups      With ACF active: returns ACF's field groups, each with `nf_field_count` and `nf_source`.
	 * @param \Closure|null             $ownsCollection With ACF active: whether NF owns a collection's values, by key.
	 * @param CollectionRepository|null $repository Database store for admin-built collections; null leaves the write routes off.
	 */
	public function __construct(
		private readonly LocalRegistry $registry,
		private readonly ?\Closure $acfGroups = null,
		private readonly ?\Closure $ownsCollection = null,
		private readonly ?CollectionRepository $repository = null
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
	 * Register the route.
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/collections',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		if ( null === $this->repository ) {
			return;
		}
		register_rest_route(
			CollectionsController::NAMESPACE,
			'/admin/collections',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		$item = '/admin/collections/(?P<key>group_[a-z0-9_]+)';
		register_rest_route(
			CollectionsController::NAMESPACE,
			$item,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'canManage' ),
				),
			)
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			$item . '/adopt',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'adopt' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
		register_rest_route(
			CollectionsController::NAMESPACE,
			$item . '/duplicate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'duplicate' ),
				'permission_callback' => array( $this, 'canManage' ),
			)
		);
	}

	/**
	 * Wrap a payload with the private cache header.
	 *
	 * @param mixed $data   Payload.
	 * @param int   $status HTTP status.
	 * @return \WP_REST_Response
	 */
	private function respond( mixed $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * The stored collection for a request, or an error. Only database-held collections are editable.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function stored( \WP_REST_Request $request ): array|\WP_Error {
		$group = null === $this->repository ? null : $this->repository->get( (string) $request['key'] );
		if ( null === $group ) {
			return new \WP_Error( 'nf_collection_not_found', __( 'No collection with that key is stored in the database.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		return $group;
	}

	/**
	 * Create a collection.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( null === $this->repository ) {
			return new \WP_Error( 'nf_collection_read_only', __( 'Collections cannot be edited here.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$group = ( new CollectionSanitizer() )->sanitize( (array) $request->get_json_params(), null, true );
		if ( $group instanceof \WP_Error ) {
			return $group;
		}
		if ( null !== $this->repository->get( (string) $group['key'] ) || false !== $this->registry->group( (string) $group['key'] ) ) {
			return new \WP_Error( 'nf_collection_exists', __( 'A collection with that key already exists.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$conflict = $this->keyConflict( $group ) ?? $this->typeChangeConfirm( $group, $request );
		if ( null !== $conflict ) {
			return $conflict;
		}
		$this->repository->save( $group );
		$this->applyTypeChanges( $group );
		$this->applyRenames( (array) ( $group['fields'] ?? array() ) );
		return $this->respond( $group, 201 );
	}

	/**
	 * One stored collection with its fields.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$group = $this->stored( $request );
		return $group instanceof \WP_Error ? $group : $this->respond( $group );
	}

	/**
	 * Replace a stored collection.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( null === $this->repository ) {
			return new \WP_Error( 'nf_collection_read_only', __( 'Collections cannot be edited here.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$existing = $this->stored( $request );
		if ( $existing instanceof \WP_Error ) {
			return $existing;
		}
		$group = ( new CollectionSanitizer() )->sanitize( (array) $request->get_json_params(), (string) $request['key'], true );
		if ( $group instanceof \WP_Error ) {
			return $group;
		}
		$conflict = $this->keyConflict( $group ) ?? $this->typeChangeConfirm( $group, $request, $existing );
		if ( null !== $conflict ) {
			return $conflict;
		}
		$this->repository->save( $group );
		$this->applyTypeChanges( $group, $existing );
		$this->applyRenames( (array) ( $group['fields'] ?? array() ) );
		return $this->respond( $group );
	}

	/**
	 * Delete a stored collection. Field values already saved stay in the NF tables.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( null === $this->repository ) {
			return new \WP_Error( 'nf_collection_read_only', __( 'Collections cannot be edited here.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$existing = $this->stored( $request );
		if ( $existing instanceof \WP_Error ) {
			return $existing;
		}
		$this->repository->delete( (string) $request['key'] );
		return $this->respond(
			array(
				'deleted' => true,
				'key'     => (string) $request['key'],
			)
		);
	}

	/**
	 * Copy a stored collection under a new key, with new field keys, inactive until the admin turns it on.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function duplicate( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( null === $this->repository ) {
			return new \WP_Error( 'nf_collection_read_only', __( 'Collections cannot be edited here.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$existing = $this->stored( $request );
		if ( $existing instanceof \WP_Error ) {
			return $existing;
		}
		$existing['key']   = '';
		$existing['title'] = sprintf(
			/* translators: %s: collection title. */
			__( '%s (copy)', 'normalized-fields' ),
			(string) ( $existing['title'] ?? '' )
		);
		$existing['active'] = false;
		$existing['fields'] = $this->rekey( (array) ( $existing['fields'] ?? array() ) );
		$group              = ( new CollectionSanitizer() )->sanitize( $existing );
		if ( $group instanceof \WP_Error ) {
			return $group;
		}
		$this->repository->save( $group );
		return $this->respond( $group, 201 );
	}

	/**
	 * Move a field group ACF keeps in the database into NF's storage (the ACF posts go to the trash).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function adopt( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( null === $this->repository ) {
			return new \WP_Error( 'nf_collection_read_only', __( 'Collections cannot be edited here.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$group = ( new AcfAdopter( $this->repository ) )->adopt( (string) $request['key'] );
		return $group instanceof \WP_Error ? $group : $this->respond( $group );
	}

	/**
	 * A 409 when a field key of the collection is already used by another stored collection.
	 *
	 * @param array<string,mixed> $group Sanitised collection.
	 * @return \WP_Error|null
	 */
	private function keyConflict( array $group ): ?\WP_Error {
		$mine = CollectionSanitizer::fieldKeys( $group );
		foreach ( $this->repository?->all() ?? array() as $key => $other ) {
			if ( $key !== $group['key'] && array() !== array_intersect( $mine, CollectionSanitizer::fieldKeys( $other ) ) ) {
				return new \WP_Error( 'nf_field_key_taken', __( 'A field key is already used by another collection.', 'normalized-fields' ), array( 'status' => 409 ) );
			}
		}
		return null;
	}

	/**
	 * Field types by key, through sub-fields.
	 *
	 * @param array<int,mixed> $fields Fields.
	 * @return array<string,array{type:string,label:string}>
	 */
	private static function typesByKey( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$label                         = (string) ( $field['label'] ?? '' );
			$out[ (string) $field['key'] ] = array(
				'type'  => (string) ( $field['type'] ?? '' ),
				'label' => '' !== $label ? $label : (string) ( $field['name'] ?? $field['key'] ),
			);
			$out                          += self::typesByKey( (array) ( $field['sub_fields'] ?? array() ) );
		}
		return $out;
	}

	/**
	 * Fields whose type changed: against the stored collection, and any whose registered storage no longer fits.
	 * Each comes with the values it holds now, which the save removes.
	 *
	 * @param array<string,mixed>      $group    Sanitised collection.
	 * @param array<string,mixed>|null $existing Stored collection before the save (null when new).
	 * @return array<string,array{label:string,values:int}> Field key => label and saved values.
	 */
	private function typeChanges( array $group, ?array $existing ): array {
		$registrar = new FieldRegistrar( Plugin::fields() );
		$retype    = Plugin::retype();
		$new       = self::typesByKey( (array) ( $group['fields'] ?? array() ) );
		$old       = null === $existing ? array() : self::typesByKey( (array) ( $existing['fields'] ?? array() ) );
		$labels    = array();
		foreach ( $new as $key => $f ) {
			if ( isset( $old[ $key ] ) && $old[ $key ]['type'] !== $f['type'] ) {
				$labels[ $key ] = $f['label'];
			}
		}
		foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
			if ( is_array( $field ) ) {
				$labels += $registrar->conflicts( $field );
			}
		}
		$out = array();
		foreach ( $labels as $key => $label ) {
			$def         = Plugin::fields()->byKey( (string) $key );
			$out[ $key ] = array(
				'label'  => $label,
				'values' => null === $def ? 0 : $retype->valueCount( $def ),
			);
		}
		return $out;
	}

	/**
	 * Changing a field's type is allowed and removes the values it holds; when there are any, the editor confirms
	 * first (`confirm_type_change`). A 409 lists the fields and how many values each holds.
	 *
	 * @param array<string,mixed>      $group    Sanitised collection.
	 * @param \WP_REST_Request         $request  Request.
	 * @param array<string,mixed>|null $existing Stored collection before the save.
	 * @return \WP_Error|null
	 */
	private function typeChangeConfirm( array $group, \WP_REST_Request $request, ?array $existing = null ): ?\WP_Error {
		if ( in_array( $request->get_param( 'confirm_type_change' ), array( true, 1, '1', 'true' ), true ) ) {
			return null;
		}
		$lossy = array_filter( $this->typeChanges( $group, $existing ), static fn( array $c ): bool => $c['values'] > 0 );
		if ( array() === $lossy ) {
			return null;
		}
		$fields = array();
		foreach ( $lossy as $key => $c ) {
			$fields[] = array(
				'key'    => $key,
				'label'  => $c['label'],
				'values' => $c['values'],
			);
		}
		return new \WP_Error(
			'nf_field_type_change',
			__( 'Changing a field type removes the values saved for that field.', 'normalized-fields' ),
			array(
				'status' => 409,
				'fields' => $fields,
			)
		);
	}

	/**
	 * Give registered fields their new names now (values stay: they belong to the field id).
	 *
	 * @param array<int,mixed> $fields Saved fields, through sub-fields.
	 * @return void
	 */
	private function applyRenames( array $fields ): void {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$name = (string) ( $field['name'] ?? '' );
			$def  = Plugin::fields()->byKey( (string) $field['key'] );
			if ( null !== $def && '' !== $name && $def->name !== $name ) {
				Plugin::fields()->rename( $def->key, $name );
			}
			$this->applyRenames( (array) ( $field['sub_fields'] ?? array() ) );
		}
	}

	/**
	 * Clear the values of fields whose type changed, and move fields whose storage changed, now.
	 *
	 * @param array<string,mixed>      $group    Saved collection.
	 * @param array<string,mixed>|null $existing Stored collection before the save.
	 * @return void
	 */
	private function applyTypeChanges( array $group, ?array $existing = null ): void {
		$changes = $this->typeChanges( $group, $existing );
		if ( array() === $changes ) {
			return;
		}
		$retype = Plugin::retype();
		foreach ( array_keys( $changes ) as $key ) {
			$def = Plugin::fields()->byKey( (string) $key );
			if ( null !== $def ) {
				$retype->clear( $def );
			}
		}
		$registrar = new FieldRegistrar( Plugin::fields() );
		foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
			if ( is_array( $field ) && array() !== $registrar->conflicts( $field ) ) {
				$registrar->ensure( $field );
			}
		}
	}

	/**
	 * Drop field keys so the sanitiser generates new ones, through `sub_fields`.
	 *
	 * @param array<int,mixed> $fields Fields.
	 * @return array<int,mixed>
	 */
	private function rekey( array $fields ): array {
		foreach ( $fields as $i => $field ) {
			if ( is_array( $field ) ) {
				unset( $field['key'] );
				if ( isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
					$field['sub_fields'] = $this->rekey( $field['sub_fields'] );
				}
				$fields[ $i ] = $field;
			}
		}
		return $fields;
	}

	/**
	 * Only users who can manage options, never anonymous.
	 *
	 * @return bool
	 */
	public function canManage(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * Every collection, active or not.
	 *
	 * @return \WP_REST_Response
	 */
	public function index(): \WP_REST_Response {
		$acf    = null !== $this->acfGroups;
		$groups = $acf ? (array) ( $this->acfGroups )() : $this->registry->groups();
		$out    = array();
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || ! isset( $group['key'] ) ) {
				continue;
			}
			$key   = (string) $group['key'];
			$owner = 'nf';
			if ( $acf ) {
				$owner = null !== $this->ownsCollection && ( $this->ownsCollection )( $key ) ? 'nf' : 'acf';
			}
			$out[] = array(
				'key'         => $key,
				'title'       => sanitize_text_field( (string) ( $group['title'] ?? '' ) ),
				'source'      => sanitize_key( (string) ( $group['nf_source'] ?? 'code' ) ),
				'owner'       => $owner,
				'active'      => ! isset( $group['active'] ) || (bool) $group['active'],
				'field_count' => isset( $group['nf_field_count'] ) ? (int) $group['nf_field_count'] : count( $this->registry->fields( $key ) ),
				'location'    => $this->locationSummary( $group['location'] ?? array() ),
			);
		}
		// The registry holds active collections only; list stored inactive ones too, so a copy or a switched-off collection stays reachable.
		if ( ! $acf && null !== $this->repository ) {
			$seen = array_column( $out, 'key' );
			foreach ( $this->repository->all() as $key => $group ) {
				if ( in_array( (string) $key, $seen, true ) || ! is_array( $group ) ) {
					continue;
				}
				$out[] = array(
					'key'         => (string) $key,
					'title'       => sanitize_text_field( (string) ( $group['title'] ?? '' ) ),
					'source'      => 'database',
					'owner'       => 'nf',
					'active'      => ! isset( $group['active'] ) || (bool) $group['active'],
					'field_count' => count( (array) ( $group['fields'] ?? array() ) ),
					'location'    => $this->locationSummary( $group['location'] ?? array() ),
				);
			}
		}
		$response = new \WP_REST_Response( array( 'collections' => $out ) );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * One short text per OR group, such as `post_type == page`.
	 *
	 * @param mixed $location Location rules: a list of AND groups of rules.
	 * @return string[]
	 */
	private function locationSummary( mixed $location ): array {
		$out = array();
		if ( ! is_array( $location ) ) {
			return $out;
		}
		foreach ( $location as $and ) {
			$parts = array();
			foreach ( is_array( $and ) ? $and : array() as $rule ) {
				if ( is_array( $rule ) && isset( $rule['param'] ) ) {
					$bits    = array( $rule['param'], $rule['operator'] ?? '==', $rule['value'] ?? '' );
					$parts[] = implode( ' ', array_map( static fn( $b ): string => is_scalar( $b ) ? sanitize_text_field( (string) $b ) : '', $bits ) );
				}
			}
			if ( array() !== $parts ) {
				$out[] = implode( ' && ', $parts );
			}
		}
		return $out;
	}
}

<?php
/**
 * Abilities for post type and taxonomy definitions.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Abilities;

use NFields\Core\PluginSettings;
use NFields\PostTypes\PostTypeRegistry;
use NFields\PostTypes\PostTypeValidator;
use NFields\Definitions\Bundle;
use NFields\Rest\AdminCollectionsController;
use NFields\Taxonomies\TaxonomyRegistry;
use NFields\Taxonomies\TaxonomyValidator;

/**
 * Reads, creates, changes and deletes the post types and taxonomies NF holds, through the admin REST routes, so the
 * validation and storage are the admin screens'. Every ability needs `manage_options`; the writes need the
 * `ai_schema_writes` setting too. Only NF-held definitions change; code-registered ones are read-only.
 */
final class DefinitionAbilities {

	/**
	 * Kinds handled here: ability noun, REST base, bundle kind.
	 */
	private const KINDS = array(
		'post-type' => array(
			'base'   => '/nfields/v1/admin/post-types',
			'bundle' => 'post_types',
		),
		'taxonomy'  => array(
			'base'   => '/nfields/v1/admin/taxonomies',
			'bundle' => 'taxonomies',
		),
	);

	/**
	 * Keys the get abilities return that are not settings; sent back in an update they are ignored.
	 */
	private const READ_ONLY = array( 'source', 'registered', 'runtime', 'counts', 'roles', 'collections', 'collection_choices', 'templates', 'terms' );

	/**
	 * Constructor.
	 *
	 * @param PostTypeRegistry $types      Post types.
	 * @param TaxonomyRegistry $taxonomies Taxonomies.
	 */
	public function __construct( private readonly PostTypeRegistry $types, private readonly TaxonomyRegistry $taxonomies ) {}

	/**
	 * Hook the registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'registerAbilities' ) );
	}

	/**
	 * Add the abilities.
	 *
	 * @return void
	 */
	public function registerAbilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$key_schema = static fn(): array => array(
			'type'                 => 'object',
			'properties'           => array( 'key' => array( 'type' => 'string' ) ),
			'required'             => array( 'key' ),
			'additionalProperties' => false,
		);
		$no_input   = array(
			'type'                 => 'object',
			'properties'           => new \stdClass(),
			'additionalProperties' => false,
			'default'              => array(),
		);
		foreach ( array_keys( self::KINDS ) as $noun ) {
			$plural = 'post-type' === $noun ? 'post-types' : 'taxonomies';
			$label  = 'post-type' === $noun ? __( 'post type', 'normalized-fields' ) : __( 'taxonomy', 'normalized-fields' );
			$labels = 'post-type' === $noun ? __( 'post types', 'normalized-fields' ) : __( 'taxonomies', 'normalized-fields' );
			$this->add( 'nfields/list-' . $plural, $labels, __( 'Lists the NF-held and code-registered definitions, each with a source flag.', 'normalized-fields' ), $no_input, 'list', $noun, true );
			$this->add( 'nfields/get-' . $noun, $label, __( 'Reads one definition with its settings.', 'normalized-fields' ), $key_schema(), 'get', $noun, true );
			$settings = array(
				'type'        => 'object',
				'description' => 'Definition settings, as the admin form saves them. The get ability shows the names; unknown names are refused.',
			);
			$dry      = array(
				'type'        => 'boolean',
				'description' => 'Validate only: return the resulting definition and change nothing.',
			);
			$this->add(
				'nfields/create-' . $noun,
				$label,
				__( 'Creates a definition. Off until an administrator allows AI changes to post types and taxonomies in the NF settings.', 'normalized-fields' ),
				array(
					'type'                 => 'object',
					'properties'           => array(
						'settings' => $settings,
						'dry_run'  => $dry,
					),
					'required'             => array( 'settings' ),
					'additionalProperties' => false,
				),
				'create',
				$noun,
				false
			);
			$this->add(
				'nfields/update-' . $noun,
				$label,
				__( 'Changes the settings of an NF-held definition; settings not sent stay. Off until an administrator allows AI changes to post types and taxonomies in the NF settings.', 'normalized-fields' ),
				array(
					'type'                 => 'object',
					'properties'           => array(
						'key'      => array( 'type' => 'string' ),
						'settings' => $settings,
						'dry_run'  => $dry,
					),
					'required'             => array( 'key', 'settings' ),
					'additionalProperties' => false,
				),
				'update',
				$noun,
				false
			);
			$this->add(
				'nfields/delete-' . $noun,
				$label,
				__( 'Deletes an NF-held definition. The posts or terms stay in the database; the answer says how many there are. Off until an administrator allows AI changes to post types and taxonomies in the NF settings.', 'normalized-fields' ),
				array(
					'type'                 => 'object',
					'properties'           => array(
						'key'     => array( 'type' => 'string' ),
						'dry_run' => $dry,
					),
					'required'             => array( 'key' ),
					'additionalProperties' => false,
				),
				'delete',
				$noun,
				false,
				true
			);
		}
		wp_register_ability(
			'nfields/export-registrations',
			array(
				'label'               => __( 'Export post type and taxonomy registrations', 'normalized-fields' ),
				'description'         => __( 'Exports NF-held post types and taxonomies as JSON or as PHP for a theme or plugin.', 'normalized-fields' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'format'     => array(
							'type' => 'string',
							'enum' => array( 'json', 'php' ),
						),
						'post_types' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'taxonomies' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'export' ),
				'permission_callback' => array( $this, 'canRead' ),
				'meta'                => self::meta( true ),
			)
		);
	}

	/**
	 * Register one ability for one kind.
	 *
	 * @param string              $name        Ability name.
	 * @param string              $label       Kind label.
	 * @param string              $description Description.
	 * @param array<string,mixed> $input       Input schema.
	 * @param string              $action      list, get, create, update or delete.
	 * @param string              $noun        post-type or taxonomy.
	 * @param bool                $read        True for a read-only ability.
	 * @param bool                $destructive True when the ability deletes.
	 * @return void
	 */
	private function add( string $name, string $label, string $description, array $input, string $action, string $noun, bool $read, bool $destructive = false ): void {
		$title = ucfirst( $action ) . ' ' . $label;
		wp_register_ability(
			$name,
			array(
				'label'               => 'list' === $action ? ucfirst( $label ) : $title,
				'description'         => $description,
				'category'            => Registrar::CATEGORY,
				'input_schema'        => $input,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => fn( mixed $in = null ) => $this->call( $action, $noun, is_array( $in ) ? $in : array() ),
				'permission_callback' => $read ? array( $this, 'canRead' ) : array( $this, 'canWrite' ),
				'meta'                => self::meta( $read, $destructive ),
			)
		);
	}

	/**
	 * Administrators only. Never true for a visitor.
	 *
	 * @return bool
	 */
	public function canRead(): bool {
		return is_user_logged_in() && current_user_can( AdminCollectionsController::CAPABILITY );
	}

	/**
	 * Administrators, and only while the setting for AI changes to post types and taxonomies is on.
	 *
	 * @return bool
	 */
	public function canWrite(): bool {
		return $this->canRead() && PluginSettings::aiSchemaWritesAllowed();
	}

	/**
	 * Run one action.
	 *
	 * @param string              $action list, get, create, update or delete.
	 * @param string              $noun   post-type or taxonomy.
	 * @param array<string,mixed> $in     Ability input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function call( string $action, string $noun, array $in ): array|\WP_Error {
		$read = in_array( $action, array( 'list', 'get' ), true );
		if ( ! $this->canRead() ) {
			return new \WP_Error( 'nfields_abilities_forbidden', __( 'You may not use definitions.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		if ( ! $read && ! PluginSettings::aiSchemaWritesAllowed() ) {
			return new \WP_Error( 'nfields_abilities_schema_writes_off', __( 'AI changes to post types and taxonomies are off.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		$base = self::KINDS[ $noun ]['base'];
		if ( 'list' === $action ) {
			return $this->list( $noun, $base );
		}
		$key = isset( $in['key'] ) && is_string( $in['key'] ) ? $in['key'] : '';
		if ( 'create' !== $action && 1 !== preg_match( '/^[a-z0-9_-]+$/', $key ) ) {
			return new \WP_Error( 'nfields_rest_invalid_param', __( 'key is required.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( 'get' === $action ) {
			return $this->get( $noun, $base, $key );
		}
		$settings = $in['settings'] ?? array();
		$dry      = ! empty( $in['dry_run'] );
		if ( 'delete' !== $action && ( ! is_array( $settings ) || ( array() !== $settings && array_is_list( $settings ) ) ) ) {
			return new \WP_Error( 'nfields_rest_invalid_param', __( 'settings must be an object.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( 'delete' !== $action ) {
			$unknown = array_values( array_diff( array_map( 'strval', array_keys( $settings ) ), self::editable( $noun ), self::READ_ONLY ) );
			if ( array() !== $unknown ) {
				return new \WP_Error(
					'nfields_rest_invalid_param',
					sprintf(
						/* translators: 1: unknown setting names, 2: allowed setting names. */
						__( 'Unknown settings: %1$s. Allowed settings: %2$s.', 'normalized-fields' ),
						implode( ', ', $unknown ),
						implode( ', ', self::editable( $noun ) )
					),
					array(
						'status'  => 400,
						'unknown' => $unknown,
					)
				);
			}
		}
		if ( 'create' !== $action && ! $this->stored( $noun, $key ) ) {
			return $this->notStored( $noun, $key );
		}
		if ( 'delete' === $action ) {
			return $this->delete( $noun, $base, $key, $dry );
		}
		if ( 'update' === $action && isset( $settings['key'] ) && $settings['key'] !== $key ) {
			return new \WP_Error( 'nfields_rest_invalid_param', __( 'The key of a definition cannot change here.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( $dry ) {
			return $this->preview( $noun, 'update' === $action ? $key : '', $settings );
		}
		$out = 'create' === $action ? $this->dispatch( 'POST', $base, $settings ) : $this->dispatch( 'PATCH', $base . '/' . $key, $settings );
		if ( is_array( $out ) ) {
			$saved = 'create' === $action && isset( $out['key'] ) && is_string( $out['key'] ) ? $out['key'] : $key;
			$this->fire( $noun, $saved, array_intersect_key( $out, $settings ) );
		}
		return $out;
	}

	/**
	 * One definition: the stored one, or the code-registered one the list shows, with a source flag.
	 *
	 * @param string $noun post-type or taxonomy.
	 * @param string $base REST base.
	 * @param string $key  Key.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function get( string $noun, string $base, string $key ): array|\WP_Error {
		if ( $this->stored( $noun, $key ) ) {
			$item = $this->dispatch( 'GET', $base . '/' . $key );
			return $item instanceof \WP_Error ? $item : $item + array( 'source' => 'nfields' );
		}
		$all = $this->list( $noun, $base );
		if ( $all instanceof \WP_Error ) {
			return $all;
		}
		foreach ( (array) $all['items'] as $item ) {
			if ( is_array( $item ) && ( $item['key'] ?? '' ) === $key ) {
				return $item;
			}
		}
		return $this->notStored( $noun, $key );
	}

	/**
	 * Stored definitions and the ones code registered, each with a source flag.
	 *
	 * @param string $noun post-type or taxonomy.
	 * @param string $base REST base.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function list( string $noun, string $base ): array|\WP_Error {
		$data = $this->dispatch( 'GET', $base );
		if ( $data instanceof \WP_Error ) {
			return $data;
		}
		$stored = $data[ 'post-type' === $noun ? 'post_types' : 'taxonomies' ] ?? array();
		$code   = $data[ 'post-type' === $noun ? 'code_types' : 'code' ] ?? array();
		$items  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $item ) {
			$items[] = (array) $item + array( 'source' => 'nfields' );
		}
		foreach ( is_array( $code ) ? $code : array() as $item ) {
			$items[] = (array) $item + array( 'source' => 'code' );
		}
		return array( 'items' => $items );
	}

	/**
	 * Delete, or say what a delete would do. The posts or terms are never touched.
	 *
	 * @param string $noun post-type or taxonomy.
	 * @param string $base REST base.
	 * @param string $key  Key.
	 * @param bool   $dry  Dry run.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function delete( string $noun, string $base, string $key, bool $dry ): array|\WP_Error {
		if ( $dry ) {
			$item = $this->dispatch( 'GET', $base . '/' . $key );
			if ( $item instanceof \WP_Error ) {
				return $item;
			}
			return array(
				'dry_run'      => true,
				'would_delete' => $key,
				'counts'       => $item['counts'] ?? ( $item['terms'] ?? null ),
				'definition'   => $item,
			);
		}
		$out = $this->dispatch( 'DELETE', $base . '/' . $key, array( 'posts' => 'keep' ) );
		if ( is_array( $out ) ) {
			$this->fire( $noun, $key, array( 'deleted' => true ) );
		}
		return $out;
	}

	/**
	 * Validate and return the resulting definition without storing it.
	 *
	 * @param string              $noun     post-type or taxonomy.
	 * @param string              $existing Key being changed, or '' to create.
	 * @param array<string,mixed> $settings Settings sent.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function preview( string $noun, string $existing, array $settings ): array|\WP_Error {
		$post_type = 'post-type' === $noun;
		$stored    = $post_type ? $this->types->all() : $this->taxonomies->all();
		$input     = array_intersect_key( $settings, array_flip( self::editable( $noun ) ) );
		$old       = '' !== $existing ? ( $stored[ $existing ] ?? null ) : null;
		if ( null !== $old ) {
			$input += $old;
		}
		$taken = array_map( 'strval', array_keys( array_diff_key( $stored, array( $existing => 1 ) ) ) );
		if ( $post_type ) {
			$def = PostTypeValidator::validate( $input, $taken, $this->types->lookups( $input, '' !== $existing ) );
		} else {
			$def = TaxonomyValidator::validate( $input, $taken, $this->taxonomies->lookups( '' !== $existing ) );
		}
		if ( is_wp_error( $def ) ) {
			return $def;
		}
		return array(
			'dry_run'    => true,
			'action'     => null === $old ? 'create' : 'update',
			'definition' => $def,
			'changed'    => null === $old ? array_keys( $def ) : Bundle::diff( $old, $def ),
		);
	}

	/**
	 * Export NF-held definitions.
	 *
	 * @param mixed $input Ability input: `format`, `post_types`, `taxonomies` (key lists; none means all of both).
	 * @return array<string,mixed>|\WP_Error
	 */
	public function export( mixed $input = null ): array|\WP_Error {
		if ( ! $this->canRead() ) {
			return new \WP_Error( 'nfields_abilities_forbidden', __( 'You may not read definitions.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		$in        = is_array( $input ) ? $input : array();
		$selection = array(
			'post_types' => array(),
			'taxonomies' => array(),
		);
		foreach ( array_keys( $selection ) as $kind ) {
			foreach ( is_array( $in[ $kind ] ?? null ) ? $in[ $kind ] : array() as $key ) {
				if ( is_string( $key ) ) {
					$selection[ $kind ][] = sanitize_key( $key );
				}
			}
		}
		$route = 'php' === ( $in['format'] ?? 'json' ) ? '/nfields/v1/admin/definitions/export/php' : '/nfields/v1/admin/definitions/export';
		return $this->dispatch( 'POST', $route, array( 'selection' => $selection ) );
	}

	/**
	 * The settings a create or update may send, as the admin routes keep them.
	 *
	 * @param string $noun post-type or taxonomy.
	 * @return string[]
	 */
	private static function editable( string $noun ): array {
		return array_map( 'strval', array_keys( 'post-type' === $noun ? PostTypeValidator::defaults() + array( 'capability_own' => false ) : TaxonomyValidator::defaults() ) );
	}

	/**
	 * Whether NF stores the definition.
	 *
	 * @param string $noun post-type or taxonomy.
	 * @param string $key  Key.
	 * @return bool
	 */
	private function stored( string $noun, string $key ): bool {
		return null !== ( 'post-type' === $noun ? $this->types->find( $key ) : $this->taxonomies->find( $key ) );
	}

	/**
	 * Error for a key NF does not hold: code-registered or unknown.
	 *
	 * @param string $noun post-type or taxonomy.
	 * @param string $key  Key.
	 * @return \WP_Error
	 */
	private function notStored( string $noun, string $key ): \WP_Error {
		$exists = 'post-type' === $noun ? post_type_exists( $key ) : taxonomy_exists( $key );
		if ( $exists ) {
			return new \WP_Error( 'nfields_definition_read_only', __( 'This definition is registered in code, so it is read-only here.', 'normalized-fields' ), array( 'status' => 403 ) );
		}
		return new \WP_Error( 'nfields_definition_not_found', __( 'Definition not found.', 'normalized-fields' ), array( 'status' => 404 ) );
	}

	/**
	 * Tell listeners an agent changed a definition.
	 *
	 * @param string              $noun post-type or taxonomy.
	 * @param string              $key  Key.
	 * @param array<string,mixed> $data Settings sent.
	 * @return void
	 */
	private function fire( string $noun, string $key, array $data ): void {
		// Same action as `nfields/update-fields`: user, object type, object id, submitted values.
		do_action( 'nfields/abilities/write', get_current_user_id(), str_replace( '-', '_', $noun ), $key, $data ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Run an internal request on an NF route as the current user.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $body   JSON body (query for GET and DELETE).
	 * @return array<string,mixed>|\WP_Error
	 */
	private function dispatch( string $method, string $route, array $body = array() ): array|\WP_Error {
		$request = new \WP_REST_Request( $method, $route );
		if ( in_array( $method, array( 'GET', 'DELETE' ), true ) ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		$data = $response->get_data();
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Ability meta, flagged for the MCP Adapter.
	 *
	 * @param bool $read        True for a read-only ability.
	 * @param bool $destructive True when the ability deletes.
	 * @return array<string,mixed>
	 */
	private static function meta( bool $read, bool $destructive = false ): array {
		return array(
			'annotations'        => array(
				'readonly'    => $read,
				'destructive' => $destructive,
				'idempotent'  => $read || $destructive,
			),
			'nfields_capability' => $read ? 'the NF admin capability (manage_options)' : 'the NF admin capability (manage_options), and AI changes to post types and taxonomies on',
			'show_in_rest'       => true,
			'mcp'                => array(
				'public' => true,
				'type'   => 'tool',
			),
		);
	}
}

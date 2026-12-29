<?php
/**
 * Stored post type definitions and their compiled registration arguments.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\PostTypes;

use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionReader;

defined( 'ABSPATH' ) || exit;

/**
 * Definitions live in `nfields_definitions` (kind `post_type`), keyed by post type. A request reads every active definition
 * through `DefinitionReader` (one query, or none with a persistent object cache) and builds the `register_post_type()`
 * arguments from them.
 */
final class PostTypeRegistry {

	/**
	 * Option that held the definitions before they moved to the table; read only until the first save.
	 */
	public const OPTION = 'nfields_post_types';

	/**
	 * Option that held the compiled arguments before the move; deleted on the first save.
	 */
	public const COMPILED = 'nfields_post_types_compiled';

	/**
	 * Option set when the rewrite rules are stale; the registrar flushes once and clears it.
	 */
	public const FLUSH = 'nfields_post_types_flush';

	/**
	 * Stored definitions.
	 *
	 * @return array<string,array<string,mixed>> By key.
	 */
	public function all(): array {
		$out = array();
		foreach ( DefinitionReader::all( DefinitionKind::PostType ) as $key => $def ) {
			$out[ (string) $key ] = $def + PostTypeValidator::defaults();
		}
		return $out;
	}

	/**
	 * One definition.
	 *
	 * @param string $key Post type.
	 * @return array<string,mixed>|null
	 */
	public function find( string $key ): ?array {
		return $this->all()[ $key ] ?? null;
	}

	/**
	 * Create a definition, or update the one named by `$existing`. The key of a stored definition cannot change.
	 *
	 * @param array<string,mixed> $input    Raw input.
	 * @param string              $existing Key being edited, or '' to create.
	 * @param bool                $takeOver Whether another registration holds the key and NF takes it over.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function save( array $input, string $existing = '', bool $takeOver = false ): array|\WP_Error {
		$stored = $this->all();
		if ( '' !== $existing ) {
			if ( ! isset( $stored[ $existing ] ) ) {
				return new \WP_Error( 'nfields_post_type_not_found', __( 'Post type not found.', 'normalized-fields' ), array( 'status' => 404 ) );
			}
			if ( isset( $input['key'] ) && $input['key'] !== $existing ) {
				return new \WP_Error( 'nfields_post_type_key_locked', __( 'Use a key change to rename a post type.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			$input = $input + $stored[ $existing ];
		}
		$taken = array_map( 'strval', array_keys( array_diff_key( $stored, array( $existing => 1 ) ) ) );
		$def   = PostTypeValidator::validate( $input, $taken, '' === $existing && ! $takeOver ? $this->lookups( $input ) : $this->lookups( $input, true ) );
		if ( is_wp_error( $def ) ) {
			return $def;
		}
		$old = $stored[ $existing ] ?? null;
		$ok  = DefinitionReader::put( DefinitionKind::PostType, $def['key'], $def );
		if ( ! $this->written( $ok, $this->urlChanged( $old, $def ) ) ) {
			return $this->unavailable();
		}
		return $def;
	}

	/**
	 * Change the key of a stored definition. The posts are moved by the caller (PostTypePostsJob); until then they
	 * keep the old key.
	 *
	 * @param string              $old   Current key.
	 * @param array<string,mixed> $input Raw input carrying the new `key`.
	 * @return array<string,mixed>|\WP_Error The stored definition under its new key.
	 */
	public function rekey( string $old, array $input ): array|\WP_Error {
		$stored = $this->all();
		if ( ! isset( $stored[ $old ] ) ) {
			return new \WP_Error( 'nfields_post_type_not_found', __( 'Post type not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$input = $input + $stored[ $old ];
		$taken = array_map( 'strval', array_keys( array_diff_key( $stored, array( $old => 1 ) ) ) );
		$def   = PostTypeValidator::validate( $input, $taken, $this->lookups( $input ) );
		if ( is_wp_error( $def ) ) {
			return $def;
		}
		if ( $def['key'] === $old ) {
			return $this->save( $input, $old );
		}
		if ( ! $this->written( DefinitionReader::change( DefinitionKind::PostType, array( $def['key'] => $def ), array( $old ) ), true ) ) {
			return $this->unavailable();
		}
		return $def;
	}

	/**
	 * Replace every stored definition, as when a JSON file is read back. When one definition fails validation nothing is
	 * stored, so a mistake in the file cannot remove post types.
	 *
	 * @param array<int,mixed> $defs Raw definitions.
	 * @return array{saved:string[],errors:string[]} Keys stored, or the keys (or positions) that are not valid.
	 */
	public function replaceAll( array $defs ): array {
		$before = $this->all();
		$out    = array();
		$errors = array();
		foreach ( $defs as $i => $raw ) {
			$raw = is_array( $raw ) ? $raw : array();
			$def = PostTypeValidator::validate( $raw, array_map( 'strval', array_keys( $out ) ), $this->lookups( $raw, true ) );
			if ( is_wp_error( $def ) ) {
				$key      = sanitize_key( (string) ( $raw['key'] ?? '' ) );
				$errors[] = '' === $key ? (string) $i : $key;
				continue;
			}
			$out[ $def['key'] ] = $def;
		}
		if ( array() !== $errors ) {
			return array(
				'saved'  => array(),
				'errors' => $errors,
			);
		}
		$stale = false;
		foreach ( $out + $before as $key => $_ ) {
			$old = $before[ $key ] ?? null;
			$new = $out[ $key ] ?? null;
			if ( null === $new ) {
				$stale = $stale || ! empty( $old['active'] );
			} else {
				$stale = $stale || $this->urlChanged( $old, $new );
			}
		}
		if ( ! $this->written( DefinitionReader::replace( DefinitionKind::PostType, $out ), $stale, false ) ) {
			return array(
				'saved'  => array(),
				'errors' => array( 'definitions' ),
			);
		}
		return array(
			'saved'  => array_map( 'strval', array_keys( $out ) ),
			'errors' => array(),
		);
	}

	/**
	 * Remove a definition. Posts stay in the database.
	 *
	 * @param string $key Post type.
	 * @return bool
	 */
	public function delete( string $key ): bool {
		$stored = $this->all();
		if ( ! isset( $stored[ $key ] ) ) {
			return false;
		}
		return $this->written( DefinitionReader::remove( DefinitionKind::PostType, $key ), ! empty( $stored[ $key ]['active'] ) );
	}

	/**
	 * Copy a definition under a new key, inactive until turned on.
	 *
	 * @param string $key Post type to copy.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function duplicate( string $key ): array|\WP_Error {
		$def = $this->find( $key );
		if ( null === $def ) {
			return new \WP_Error( 'nfields_post_type_not_found', __( 'Post type not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$stored = $this->all();
		$n      = 2;
		do {
			$suffix = '_' . ( $n++ );
			$next   = substr( $key, 0, PostTypeValidator::MAX_KEY - strlen( $suffix ) ) . $suffix;
		} while ( isset( $stored[ $next ] ) || post_type_exists( $next ) );
		return $this->save(
			array(
				'key'          => $next,
				'singular'     => sprintf(
					/* translators: %s: post type label. */
					__( '%s (copy)', 'normalized-fields' ),
					$def['singular']
				),
				'plural'       => sprintf(
					/* translators: %s: post type plural label. */
					__( '%s (copy)', 'normalized-fields' ),
					$def['plural']
				),
				'rewrite_slug' => '',
				'rest_base'    => '',
				'query_var'    => '',
				'active'       => false,
			) + $def
		);
	}

	/**
	 * Registration arguments of every active definition.
	 *
	 * @return array<string,array<string,mixed>> By key.
	 */
	public static function compiled(): array {
		$compiled = array();
		foreach ( DefinitionReader::active( DefinitionKind::PostType ) as $key => $def ) {
			$compiled[ (string) $key ] = self::args( $def + PostTypeValidator::defaults() );
		}
		return $compiled;
	}

	/**
	 * The arguments `register_post_type()` gets for a definition.
	 *
	 * @param array<string,mixed> $def Normalised definition.
	 * @return array<string,mixed>
	 */
	public static function args( array $def ): array {
		$singular = (string) $def['singular'];
		$plural   = (string) $def['plural'];
		$public   = (bool) $def['public'];
		$rewrite  = $public ? array(
			'slug'       => '' === $def['rewrite_slug'] ? $def['key'] : $def['rewrite_slug'],
			'with_front' => (bool) $def['rewrite_with_front'],
		) : false;
		$args     = array(
			'label'           => $plural,
			'labels'          => array_merge( PostTypeValidator::generatedLabels( $singular, $plural ), (array) ( $def['labels'] ?? array() ) ),
			'description'     => $def['description'],
			'public'          => $public,
			'hierarchical'    => (bool) $def['hierarchical'],
			'has_archive'     => $public && $def['has_archive'],
			'supports'        => array() === $def['supports'] ? false : $def['supports'],
			'menu_icon'       => $def['menu_icon'],
			'show_in_rest'    => (bool) $def['show_in_rest'],
			'rewrite'         => $rewrite,
			'query_var'       => '' !== $def['query_var'] ? $def['query_var'] : $public,
			'capability_type' => $def['capability_type'],
			'map_meta_cap'    => true,
			'taxonomies'      => $def['taxonomies'],
		);
		if ( null !== $def['menu_position'] ) {
			$args['menu_position'] = (int) $def['menu_position'];
		}
		if ( '' !== $def['rest_base'] ) {
			$args['rest_base'] = $def['rest_base'];
		}
		return $args;
	}

	/**
	 * After a write: mark the rewrite rules stale when needed and tell listeners. Works from the definitions read back,
	 * so one that another request saved meanwhile is included.
	 *
	 * @param bool $ok     Whether the write succeeded.
	 * @param bool $stale  Whether a URL-affecting setting changed.
	 * @param bool $notify Fire `nfields/post_types/saved`; false when reading a file back.
	 * @return bool False when the table could not be written (schema behind or database error); nothing else happens then.
	 */
	private function written( bool $ok, bool $stale, bool $notify = true ): bool {
		if ( ! $ok ) {
			return false;
		}
		$stored = $this->all();
		PostTypeCaps::sync( $stored );
		if ( $stale ) {
			// Autoloaded, so the registrar reads it from the options already loaded and an idle site pays no query.
			delete_option( self::FLUSH );
			add_option( self::FLUSH, 1, '', true );
		}
		if ( ! $notify ) {
			return true;
		}
		/**
		 * Fires after the stored post types changed.
		 *
		 * @param array<string,array<string,mixed>> $stored Definitions by key.
		 */
		do_action( 'nfields/post_types/saved', $stored ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return true;
	}

	/**
	 * The error returned when the definitions table cannot be written.
	 *
	 * @return \WP_Error
	 */
	private function unavailable(): \WP_Error {
		return new \WP_Error( 'nfields_definitions_unavailable', __( 'The post type could not be saved: update the NF database first.', 'normalized-fields' ), array( 'status' => 503 ) );
	}

	/**
	 * Whether a setting that changes URLs differs between two versions of a definition.
	 *
	 * @param array<string,mixed>|null $old Previous definition, null for a new one.
	 * @param array<string,mixed>      $next New definition.
	 * @return bool
	 */
	private function urlChanged( ?array $old, array $next ): bool {
		if ( null === $old ) {
			return ! empty( $next['active'] );
		}
		foreach ( PostTypeValidator::urlFields() as $field ) {
			if ( ( $old[ $field ] ?? null ) !== ( $next[ $field ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Where the validator looks for clashes with what WordPress has registered.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @param bool                $own   Whether an existing NF definition is edited, so its own registration is no clash.
	 * @return array<string,callable>
	 */
	public function lookups( array $input, bool $own = false ): array {
		unset( $input );
		$compiled = self::compiled();
		return array(
			'roles'      => static fn(): array => array_keys( wp_roles()->get_names() ),
			'exists'     => static fn( string $key ): bool => ! $own && post_type_exists( $key ) && ! isset( $compiled[ $key ] ),
			'pages'      => static function ( string $slug ): bool {
				$page = get_page_by_path( $slug, OBJECT, 'page' );
				return $page instanceof \WP_Post && 'trash' !== $page->post_status;
			},
			'slugs'      => static function ( string $key ): array {
				$slugs = array();
				foreach ( get_post_types( array(), 'objects' ) as $type ) {
					if ( $type->name !== $key && is_array( $type->rewrite ) ) {
						$slugs[] = (string) ( $type->rewrite['slug'] ?? $type->name );
					}
				}
				foreach ( get_taxonomies( array(), 'objects' ) as $tax ) {
					if ( is_array( $tax->rewrite ) ) {
						$slugs[] = (string) ( $tax->rewrite['slug'] ?? $tax->name );
					}
				}
				return $slugs;
			},
			'rest_bases' => static function ( string $key ): array {
				$bases = array();
				foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
					if ( $type->name !== $key ) {
						$bases[] = (string) ( '' !== (string) $type->rest_base ? $type->rest_base : $type->name );
					}
				}
				return $bases;
			},
			'query_vars' => static function ( string $key ): array {
				global $wp;
				$vars = $wp instanceof \WP ? (array) $wp->public_query_vars : array();
				// Registering a type adds its query variable to the public ones: the type's own is no clash.
				$self = get_post_type_object( $key );
				if ( $self instanceof \WP_Post_Type && is_string( $self->query_var ) && '' !== $self->query_var ) {
					$vars = array_values( array_diff( $vars, array( $self->query_var ) ) );
				}
				foreach ( get_post_types( array(), 'objects' ) as $type ) {
					if ( $type->name !== $key && is_string( $type->query_var ) && '' !== $type->query_var ) {
						$vars[] = $type->query_var;
					}
				}
				return $vars;
			},
		);
	}
}

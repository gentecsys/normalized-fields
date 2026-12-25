<?php
/**
 * Stored post type definitions and their compiled registration arguments.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Definitions live in one option, keyed by post type. Each change compiles every active definition into the final
 * `register_post_type()` arguments, kept in a second autoloaded option, so a request reads one value and builds nothing.
 */
final class PostTypeRegistry {

	/**
	 * Option with the stored definitions.
	 */
	public const OPTION = 'nf_post_types';

	/**
	 * Option with the compiled registration arguments of the active definitions.
	 */
	public const COMPILED = 'nf_post_types_compiled';

	/**
	 * Option set when the rewrite rules are stale; the registrar flushes once and clears it.
	 */
	public const FLUSH = 'nf_post_types_flush';

	/**
	 * Stored definitions.
	 *
	 * @return array<string,array<string,mixed>> By key.
	 */
	public function all(): array {
		$raw = get_option( self::OPTION, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $def ) {
			if ( is_array( $def ) ) {
				$out[ (string) $key ] = $def + PostTypeValidator::defaults();
			}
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
	 * @return array<string,mixed>|\WP_Error
	 */
	public function save( array $input, string $existing = '' ): array|\WP_Error {
		$stored = $this->all();
		if ( '' !== $existing ) {
			if ( ! isset( $stored[ $existing ] ) ) {
				return new \WP_Error( 'nf_post_type_not_found', __( 'Post type not found.', 'normalized-fields' ), array( 'status' => 404 ) );
			}
			if ( isset( $input['key'] ) && $input['key'] !== $existing ) {
				return new \WP_Error( 'nf_post_type_key_locked', __( 'Use a key change to rename a post type.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			$input = $input + $stored[ $existing ];
		}
		$taken = array_map( 'strval', array_keys( array_diff_key( $stored, array( $existing => 1 ) ) ) );
		$def   = PostTypeValidator::validate( $input, $taken, '' === $existing ? $this->lookups( $input ) : $this->lookups( $input, true ) );
		if ( is_wp_error( $def ) ) {
			return $def;
		}
		$old = $stored[ $existing ] ?? null;

		$stored[ $def['key'] ] = $def;
		$this->persist( $stored, $this->urlChanged( $old, $def ) );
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
			return new \WP_Error( 'nf_post_type_not_found', __( 'Post type not found.', 'normalized-fields' ), array( 'status' => 404 ) );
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
		$next = array();
		foreach ( $stored as $key => $existing ) {
			$next[ $key === $old ? $def['key'] : $key ] = $key === $old ? $def : $existing;
		}
		$this->persist( $next, true );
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
		$this->persist( $out, $stale, false );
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
		$was = $stored[ $key ];
		unset( $stored[ $key ] );
		$this->persist( $stored, ! empty( $was['active'] ) );
		return true;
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
			return new \WP_Error( 'nf_post_type_not_found', __( 'Post type not found.', 'normalized-fields' ), array( 'status' => 404 ) );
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
	 * Registration arguments of every active definition, as compiled by the last change.
	 *
	 * @return array<string,array<string,mixed>> By key.
	 */
	public static function compiled(): array {
		$raw = get_option( self::COMPILED, array() );
		return is_array( $raw ) ? $raw : array();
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
			'labels'          => array(
				'name'          => $plural,
				'singular_name' => $singular,
				/* translators: %s: singular label. */
				'add_new_item'  => sprintf( __( 'Add new %s', 'normalized-fields' ), $singular ),
				/* translators: %s: singular label. */
				'edit_item'     => sprintf( __( 'Edit %s', 'normalized-fields' ), $singular ),
				/* translators: %s: singular label. */
				'new_item'      => sprintf( __( 'New %s', 'normalized-fields' ), $singular ),
				/* translators: %s: singular label. */
				'view_item'     => sprintf( __( 'View %s', 'normalized-fields' ), $singular ),
				/* translators: %s: plural label. */
				'search_items'  => sprintf( __( 'Search %s', 'normalized-fields' ), $plural ),
				/* translators: %s: plural label. */
				'not_found'     => sprintf( __( 'No %s found', 'normalized-fields' ), $plural ),
				'all_items'     => $plural,
			),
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
	 * Store the definitions, compile the active ones and mark the rewrite rules stale when needed.
	 *
	 * @param array<string,array<string,mixed>> $stored Definitions by key.
	 * @param bool                              $stale  Whether a URL-affecting setting changed.
	 * @param bool                              $notify Fire `nf/post_types/saved`; false when reading a file back.
	 * @return void
	 */
	private function persist( array $stored, bool $stale, bool $notify = true ): void {
		update_option( self::OPTION, $stored, false );
		$compiled = array();
		foreach ( $stored as $key => $def ) {
			if ( ! empty( $def['active'] ) ) {
				$compiled[ (string) $key ] = self::args( $def );
			}
		}
		update_option( self::COMPILED, $compiled, true );
		if ( $stale ) {
			update_option( self::FLUSH, 1, false );
		}
		if ( ! $notify ) {
			return;
		}
		/**
		 * Fires after the stored post types changed.
		 *
		 * @param array<string,array<string,mixed>> $stored Definitions by key.
		 */
		do_action( 'nf/post_types/saved', $stored ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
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
	private function lookups( array $input, bool $own = false ): array {
		unset( $input );
		$compiled = self::compiled();
		return array(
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

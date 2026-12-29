<?php
/**
 * Stored taxonomy definitions and their compiled registration arguments.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Taxonomies;

use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionReader;

defined( 'ABSPATH' ) || exit;

/**
 * Definitions live in `nfields_definitions` (kind `taxonomy`), keyed by taxonomy. A request reads every active definition
 * through `DefinitionReader` (one query, or none with a persistent object cache) and builds the `register_taxonomy()`
 * arguments from them.
 */
final class TaxonomyRegistry {

	/**
	 * Option that held the definitions before they moved to the table; read only until the first save.
	 */
	public const OPTION = 'nfields_taxonomies';

	/**
	 * Option that held the compiled arguments before the move; deleted on the first save.
	 */
	public const COMPILED = 'nfields_taxonomies_compiled';

	/**
	 * Option set when the rewrite rules are stale; the registrar flushes once and clears it.
	 */
	public const FLUSH = 'nfields_taxonomies_flush';

	/**
	 * Stored definitions.
	 *
	 * @return array<string,array<string,mixed>> By key.
	 */
	public function all(): array {
		$out = array();
		foreach ( DefinitionReader::all( DefinitionKind::Taxonomy ) as $key => $def ) {
			$out[ (string) $key ] = $def + TaxonomyValidator::defaults();
		}
		return $out;
	}

	/**
	 * One definition.
	 *
	 * @param string $key Taxonomy.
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
				return $this->notFound();
			}
			if ( isset( $input['key'] ) && $input['key'] !== $existing ) {
				return new \WP_Error( 'nfields_taxonomy_key_locked', __( 'The key of a taxonomy cannot be changed here.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			$input = $input + $stored[ $existing ];
		}
		$taken = array_map( 'strval', array_keys( array_diff_key( $stored, array( $existing => 1 ) ) ) );
		$def   = TaxonomyValidator::validate( $input, $taken, $this->lookups( '' !== $existing || $takeOver ) );
		if ( is_wp_error( $def ) ) {
			return $def;
		}
		$ok = DefinitionReader::put( DefinitionKind::Taxonomy, $def['key'], $def );
		if ( ! $this->written( $ok, $this->urlChanged( $stored[ $existing ] ?? null, $def ) ) ) {
			return new \WP_Error( 'nfields_definitions_unavailable', __( 'The taxonomy could not be saved: update the NF database first.', 'normalized-fields' ), array( 'status' => 503 ) );
		}
		return $def;
	}

	/**
	 * Remove a definition. Terms stay in the database.
	 *
	 * @param string $key Taxonomy.
	 * @return bool
	 */
	public function delete( string $key ): bool {
		$stored = $this->all();
		if ( ! isset( $stored[ $key ] ) ) {
			return false;
		}
		return $this->written( DefinitionReader::remove( DefinitionKind::Taxonomy, $key ), ! empty( $stored[ $key ]['active'] ) );
	}

	/**
	 * Copy a definition under a new key, inactive until turned on.
	 *
	 * @param string $key Taxonomy to copy.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function duplicate( string $key ): array|\WP_Error {
		$def = $this->find( $key );
		if ( null === $def ) {
			return $this->notFound();
		}
		$stored = $this->all();
		$n      = 2;
		do {
			$suffix = '_' . ( $n++ );
			$next   = substr( $key, 0, TaxonomyValidator::MAX_KEY - strlen( $suffix ) ) . $suffix;
		} while ( isset( $stored[ $next ] ) || taxonomy_exists( $next ) );
		return $this->save(
			array(
				'key'          => $next,
				'singular'     => sprintf(
					/* translators: %s: taxonomy label. */
					__( '%s (copy)', 'normalized-fields' ),
					$def['singular']
				),
				'plural'       => sprintf(
					/* translators: %s: taxonomy plural label. */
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
	 * Compiled entries of every active definition.
	 *
	 * @return array<string,array{object_types:string[],args:array<string,mixed>}> By key.
	 */
	public static function compiled(): array {
		$compiled = array();
		foreach ( DefinitionReader::active( DefinitionKind::Taxonomy ) as $key => $def ) {
			$def                       = $def + TaxonomyValidator::defaults();
			$compiled[ (string) $key ] = array(
				'object_types' => array_values( (array) $def['object_types'] ),
				'args'         => self::args( $def ),
			);
		}
		return $compiled;
	}

	/**
	 * The arguments `register_taxonomy()` gets for a definition.
	 *
	 * @param array<string,mixed> $def Normalised definition.
	 * @return array<string,mixed>
	 */
	public static function args( array $def ): array {
		$singular = (string) $def['singular'];
		$plural   = (string) $def['plural'];
		$public   = (bool) $def['public'];
		$args     = array(
			'label'              => $plural,
			'labels'             => array_merge( TaxonomyValidator::generatedLabels( $singular, $plural ), (array) ( $def['labels'] ?? array() ) ),
			'description'        => $def['description'],
			'public'             => $public,
			'hierarchical'       => (bool) $def['hierarchical'],
			'show_ui'            => (bool) $def['show_ui'],
			'show_in_menu'       => (bool) $def['show_in_menu'],
			'show_in_nav_menus'  => $public,
			'show_tagcloud'      => (bool) $def['show_tagcloud'],
			'show_in_quick_edit' => (bool) $def['show_in_quick_edit'],
			'show_admin_column'  => (bool) $def['show_admin_column'],
			'show_in_rest'       => (bool) $def['show_in_rest'],
			'rewrite'            => $public ? array(
				'slug'         => '' === $def['rewrite_slug'] ? $def['key'] : $def['rewrite_slug'],
				'with_front'   => (bool) $def['rewrite_with_front'],
				'hierarchical' => (bool) $def['rewrite_hierarchical'],
			) : false,
			'query_var'          => '' !== $def['query_var'] ? $def['query_var'] : $public,
		);
		if ( 'none' === $def['meta_box'] ) {
			$args['meta_box_cb'] = false;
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
	 * @param bool $ok    Whether the write succeeded.
	 * @param bool $stale Whether a URL-affecting setting changed.
	 * @return bool False when the table could not be written (schema behind or database error); nothing else happens then.
	 */
	private function written( bool $ok, bool $stale ): bool {
		if ( ! $ok ) {
			return false;
		}
		$stored = $this->all();
		if ( $stale ) {
			// Autoloaded, so the registrar reads it from the options already loaded and an idle site pays no query.
			delete_option( self::FLUSH );
			add_option( self::FLUSH, 1, '', true );
		}
		/**
		 * Fires after the stored taxonomies changed.
		 *
		 * @param array<string,array<string,mixed>> $stored Definitions by key.
		 */
		do_action( 'nfields/taxonomies/saved', $stored ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return true;
	}

	/**
	 * Whether a setting that changes URLs differs between two versions of a definition.
	 *
	 * @param array<string,mixed>|null $old  Previous definition, null for a new one.
	 * @param array<string,mixed>      $next New definition.
	 * @return bool
	 */
	private function urlChanged( ?array $old, array $next ): bool {
		if ( null === $old ) {
			return ! empty( $next['active'] );
		}
		foreach ( TaxonomyValidator::urlFields() as $field ) {
			if ( ( $old[ $field ] ?? null ) !== ( $next[ $field ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Not found error.
	 *
	 * @return \WP_Error
	 */
	private function notFound(): \WP_Error {
		return new \WP_Error( 'nfields_taxonomy_not_found', __( 'Taxonomy not found.', 'normalized-fields' ), array( 'status' => 404 ) );
	}

	/**
	 * Where the validator looks for clashes with what WordPress has registered.
	 *
	 * @param bool $own Whether an existing NF definition is edited, so its own registration is no clash.
	 * @return array<string,callable>
	 */
	public function lookups( bool $own ): array {
		$compiled = self::compiled();
		return array(
			'exists'     => static fn( string $key ): bool => ! $own && taxonomy_exists( $key ) && ! isset( $compiled[ $key ] ),
			'pages'      => static function ( string $slug ): bool {
				$page = get_page_by_path( $slug, OBJECT, 'page' );
				return $page instanceof \WP_Post && 'trash' !== $page->post_status;
			},
			'slugs'      => static function ( string $key ): array {
				$slugs = array();
				foreach ( get_post_types( array(), 'objects' ) as $type ) {
					if ( is_array( $type->rewrite ) ) {
						$slugs[] = (string) ( $type->rewrite['slug'] ?? $type->name );
					}
				}
				foreach ( get_taxonomies( array(), 'objects' ) as $tax ) {
					if ( $tax->name !== $key && is_array( $tax->rewrite ) ) {
						$slugs[] = (string) ( $tax->rewrite['slug'] ?? $tax->name );
					}
				}
				return $slugs;
			},
			'rest_bases' => static function ( string $key ): array {
				$bases = array();
				foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
					$bases[] = (string) ( '' !== (string) $type->rest_base ? $type->rest_base : $type->name );
				}
				foreach ( get_taxonomies( array( 'show_in_rest' => true ), 'objects' ) as $tax ) {
					if ( $tax->name !== $key ) {
						$bases[] = (string) ( '' !== (string) $tax->rest_base ? $tax->rest_base : $tax->name );
					}
				}
				return $bases;
			},
			'query_vars' => static function ( string $key ): array {
				global $wp;
				$vars = $wp instanceof \WP ? (array) $wp->public_query_vars : array();
				// Registering a taxonomy adds its query variable to the public ones: the taxonomy's own is no clash.
				$self = get_taxonomy( $key );
				if ( $self instanceof \WP_Taxonomy && is_string( $self->query_var ) && '' !== $self->query_var ) {
					$vars = array_values( array_diff( $vars, array( $self->query_var ) ) );
				}
				foreach ( get_post_types( array(), 'objects' ) as $type ) {
					if ( is_string( $type->query_var ) && '' !== $type->query_var ) {
						$vars[] = $type->query_var;
					}
				}
				foreach ( get_taxonomies( array(), 'objects' ) as $tax ) {
					if ( $tax->name !== $key && is_string( $tax->query_var ) && '' !== $tax->query_var ) {
						$vars[] = $tax->query_var;
					}
				}
				return $vars;
			},
		);
	}
}

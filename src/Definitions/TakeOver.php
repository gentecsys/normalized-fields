<?php
/**
 * Finds post types and taxonomies that something else registers, so NF can manage them.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Definitions;

use NF\PostTypes\PostTypeRegistry;
use NF\PostTypes\PostTypeValidator;
use NF\Taxonomies\TaxonomyRegistry;
use NF\Taxonomies\TaxonomyValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Reads ACF post types and taxonomies (stored by ACF), CPT UI settings and types registered in code (from their registered
 * objects) and turns them into an NF bundle. The bundle goes through the same preview, validation and import as any other.
 */
final class TakeOver {

	public const SOURCE_ACF   = 'acf';
	public const SOURCE_CPTUI = 'cptui';
	public const SOURCE_CODE  = 'code';

	/**
	 * Option CPT UI keeps its post types in.
	 */
	public const CPTUI_TYPES = 'cptui_post_types';

	/**
	 * Option CPT UI keeps its taxonomies in.
	 */
	public const CPTUI_TAXONOMIES = 'cptui_taxonomies';

	/**
	 * Constructor.
	 *
	 * @param PostTypeRegistry $types      Post types.
	 * @param TaxonomyRegistry $taxonomies Taxonomies.
	 */
	public function __construct(
		private readonly PostTypeRegistry $types,
		private readonly TaxonomyRegistry $taxonomies
	) {}

	/**
	 * Everything NF could take over, as a bundle plus a summary per item.
	 *
	 * @param string[] $only Bundle kinds to look at (`post_types`, `taxonomies`); empty for both.
	 * @return array{bundle:array<string,mixed>,items:array<int,array<string,mixed>>}
	 */
	public function candidates( array $only = array() ): array {
		$bundle = array(
			'nf_schema_version' => Bundle::VERSION,
			'exported'          => gmdate( 'c' ),
		);
		$items  = array();
		$kinds  = array(
			'post_types' => array( $this->types->all(), $this->acfTypes(), $this->cptuiTypes(), $this->codeTypes() ),
			'taxonomies' => array( $this->taxonomies->all(), $this->acfTaxonomies(), $this->cptuiTaxonomies(), $this->codeTaxonomies() ),
		);
		foreach ( $kinds as $kind => $parts ) {
			if ( array() !== $only && ! in_array( $kind, $only, true ) ) {
				continue;
			}
			// Keys NF already holds are not offered again; the first source to name a key wins.
			$seen = array_map( 'strval', array_keys( $parts[0] ) );
			foreach ( array_slice( $parts, 1 ) as $found ) {
				foreach ( $found as $key => $entry ) {
					$key = (string) $key;
					if ( in_array( $key, $seen, true ) ) {
						continue;
					}
					$seen[]            = $key;
					$bundle[ $kind ][] = $entry['def'];
					$items[]           = array(
						'kind'   => $kind,
						'key'    => $key,
						'label'  => (string) ( $entry['def']['plural'] ?? $key ),
						'source' => $entry['source'],
						'notes'  => $entry['notes'],
					);
				}
			}
		}
		return array(
			'bundle' => $bundle,
			'items'  => $items,
		);
	}

	/**
	 * The candidates narrowed to a selection, with the `kind:key` list to pass to the import as taken over.
	 *
	 * @param array<string,string[]> $selection Kind => keys; empty takes everything.
	 * @return array{bundle:array<string,mixed>,take_over:string[],items:array<int,array<string,mixed>>}
	 */
	public function select( array $selection ): array {
		$found = $this->candidates( array_keys( $selection ) );
		$items = array();
		$ids   = array();
		foreach ( $found['items'] as $item ) {
			$wanted = $selection[ $item['kind'] ] ?? null;
			if ( array() !== $selection && ( null === $wanted || ( array() !== $wanted && ! in_array( $item['key'], $wanted, true ) ) ) ) {
				continue;
			}
			$items[] = $item;
			$ids[]   = $item['kind'] . ':' . $item['key'];
		}
		$bundle = $found['bundle'];
		foreach ( array_keys( Bundle::KINDS ) as $kind ) {
			if ( ! isset( $bundle[ $kind ] ) ) {
				continue;
			}
			$field           = Bundle::KINDS[ $kind ];
			$bundle[ $kind ] = array_values(
				array_filter(
					$bundle[ $kind ],
					static fn( array $def ): bool => in_array( $kind . ':' . ( $def[ $field ] ?? '' ), $ids, true )
				)
			);
		}
		return array(
			'bundle'    => $bundle,
			'take_over' => $ids,
			'items'     => $items,
		);
	}

	/**
	 * ACF post types (the `acf-post-type` posts).
	 *
	 * @return array<string,array{def:array<string,mixed>,source:string,notes:string[]}>
	 */
	private function acfTypes(): array {
		$out = array();
		foreach ( $this->acfConfigs( 'acf-post-type' ) as $c ) {
			$key = sanitize_key( (string) ( $c['post_type'] ?? '' ) );
			if ( '' === $key ) {
				continue;
			}
			$labels = is_array( $c['labels'] ?? null ) ? $c['labels'] : array();
			$icon   = $c['menu_icon'] ?? '';
			$icon   = is_array( $icon ) ? (string) ( $icon['value'] ?? '' ) : (string) $icon;
			$notes  = array();
			$def    = array(
				'key'             => $key,
				'singular'        => (string) ( $labels['singular_name'] ?? $c['title'] ?? $key ),
				'plural'          => (string) ( $labels['name'] ?? '' ),
				'description'     => (string) ( $c['description'] ?? '' ),
				'labels'          => $labels,
				'public'          => $this->flag( $c['public'] ?? true ),
				'hierarchical'    => $this->flag( $c['hierarchical'] ?? false ),
				'has_archive'     => $this->flag( $c['has_archive'] ?? false ),
				'supports'        => $this->supports( (array) ( $c['supports'] ?? array() ), $notes ),
				'show_in_rest'    => $this->flag( $c['show_in_rest'] ?? true ),
				'rest_base'       => (string) ( $c['rest_base'] ?? '' ),
				'capability_type' => (string) ( $c['capability_type'] ?? 'post' ),
				'taxonomies'      => array_map( 'strval', (array) ( $c['taxonomies'] ?? array() ) ),
				'active'          => $this->flag( $c['active'] ?? true ),
				'menu_icon'       => $icon,
				'menu_position'   => $c['menu_position'] ?? null,
			);
			$this->acfRewrite( $c, $def );
			$out[ $key ] = array(
				'def'    => $def,
				'source' => self::SOURCE_ACF,
				'notes'  => $notes,
			);
		}
		return $out;
	}

	/**
	 * ACF taxonomies (the `acf-taxonomy` posts).
	 *
	 * @return array<string,array{def:array<string,mixed>,source:string,notes:string[]}>
	 */
	private function acfTaxonomies(): array {
		$out = array();
		foreach ( $this->acfConfigs( 'acf-taxonomy' ) as $c ) {
			$key = sanitize_key( (string) ( $c['taxonomy'] ?? '' ) );
			if ( '' === $key ) {
				continue;
			}
			$labels = is_array( $c['labels'] ?? null ) ? $c['labels'] : array();
			$def    = array(
				'key'          => $key,
				'singular'     => (string) ( $labels['singular_name'] ?? $c['title'] ?? $key ),
				'plural'       => (string) ( $labels['name'] ?? '' ),
				'description'  => (string) ( $c['description'] ?? '' ),
				'labels'       => $labels,
				'object_types' => array_map( 'strval', (array) ( $c['object_type'] ?? array() ) ),
				'rest_base'    => (string) ( $c['rest_base'] ?? '' ),
				'active'       => $this->flag( $c['active'] ?? true ),
			);
			foreach ( array( 'public', 'hierarchical', 'show_ui', 'show_in_menu', 'show_tagcloud', 'show_in_quick_edit', 'show_admin_column', 'show_in_rest' ) as $flag ) {
				if ( array_key_exists( $flag, $c ) ) {
					$def[ $flag ] = $this->flag( $c[ $flag ] );
				}
			}
			$this->acfRewrite( $c, $def );
			$out[ $key ] = array(
				'def'    => $def,
				'source' => self::SOURCE_ACF,
				'notes'  => array(),
			);
		}
		return $out;
	}

	/**
	 * CPT UI post types.
	 *
	 * @return array<string,array{def:array<string,mixed>,source:string,notes:string[]}>
	 */
	private function cptuiTypes(): array {
		$out = array();
		foreach ( $this->option( self::CPTUI_TYPES ) as $name => $c ) {
			$key = sanitize_key( (string) ( $c['name'] ?? $name ) );
			if ( '' === $key ) {
				continue;
			}
			$notes = array();
			$def   = array(
				'key'             => $key,
				'singular'        => (string) ( '' !== (string) ( $c['singular_label'] ?? '' ) ? $c['singular_label'] : ( $c['label'] ?? $key ) ),
				'plural'          => (string) ( $c['label'] ?? '' ),
				'description'     => (string) ( $c['description'] ?? '' ),
				'labels'          => is_array( $c['labels'] ?? null ) ? $c['labels'] : array(),
				'public'          => $this->flag( $c['public'] ?? true ),
				'hierarchical'    => $this->flag( $c['hierarchical'] ?? false ),
				'has_archive'     => $this->flag( $c['has_archive'] ?? false ),
				'supports'        => $this->supports( (array) ( $c['supports'] ?? array() ), $notes ),
				'show_in_rest'    => $this->flag( $c['show_in_rest'] ?? true ),
				'rest_base'       => (string) ( $c['rest_base'] ?? '' ),
				'menu_icon'       => (string) ( $c['menu_icon'] ?? '' ),
				'menu_position'   => $c['menu_position'] ?? null,
				'capability_type' => (string) ( $c['capability_type'] ?? 'post' ),
				'taxonomies'      => array_map( 'strval', (array) ( $c['taxonomies'] ?? array() ) ),
			);
			$this->cptuiRewrite( $c, $def );
			$out[ $key ] = array(
				'def'    => $def,
				'source' => self::SOURCE_CPTUI,
				'notes'  => $notes,
			);
		}
		return $out;
	}

	/**
	 * CPT UI taxonomies.
	 *
	 * @return array<string,array{def:array<string,mixed>,source:string,notes:string[]}>
	 */
	private function cptuiTaxonomies(): array {
		$out = array();
		foreach ( $this->option( self::CPTUI_TAXONOMIES ) as $name => $c ) {
			$key = sanitize_key( (string) ( $c['name'] ?? $name ) );
			if ( '' === $key ) {
				continue;
			}
			$def = array(
				'key'          => $key,
				'singular'     => (string) ( '' !== (string) ( $c['singular_label'] ?? '' ) ? $c['singular_label'] : ( $c['label'] ?? $key ) ),
				'plural'       => (string) ( $c['label'] ?? '' ),
				'description'  => (string) ( $c['description'] ?? '' ),
				'labels'       => is_array( $c['labels'] ?? null ) ? $c['labels'] : array(),
				'object_types' => array_map( 'strval', (array) ( $c['object_types'] ?? array() ) ),
				'rest_base'    => (string) ( $c['rest_base'] ?? '' ),
			);
			foreach ( array( 'public', 'hierarchical', 'show_ui', 'show_in_menu', 'show_tagcloud', 'show_in_quick_edit', 'show_admin_column', 'show_in_rest' ) as $flag ) {
				if ( array_key_exists( $flag, $c ) ) {
					$def[ $flag ] = $this->flag( $c[ $flag ] );
				}
			}
			$this->cptuiRewrite( $c, $def );
			$out[ $key ] = array(
				'def'    => $def,
				'source' => self::SOURCE_CPTUI,
				'notes'  => array(),
			);
		}
		return $out;
	}

	/**
	 * Post types registered in code, read from their registered objects.
	 *
	 * @return array<string,array{def:array<string,mixed>,source:string,notes:string[]}>
	 */
	private function codeTypes(): array {
		$out = array();
		foreach ( get_post_types( array( '_builtin' => false ), 'objects' ) as $key => $type ) {
			$key = (string) $key;
			if ( $this->internal( $key ) ) {
				continue;
			}
			$notes    = array();
			$labels   = (array) $type->labels;
			$caps     = is_array( $type->capability_type ) ? (string) reset( $type->capability_type ) : (string) $type->capability_type;
			$features = array_keys( array_filter( get_all_post_type_supports( $key ) ) );
			if ( in_array( 'editor', $features, true ) ) {
				// WordPress adds `autosave` to every type with the editor, so it is not a setting of its own.
				$features = array_diff( $features, array( 'autosave' ) );
			}
			$rw  = is_array( $type->rewrite ) ? $type->rewrite : array();
			$def = array(
				'key'                => $key,
				'singular'           => (string) ( $labels['singular_name'] ?? $key ),
				'plural'             => (string) ( $labels['name'] ?? '' ),
				'description'        => (string) $type->description,
				'labels'             => array_filter( $labels, 'is_string' ),
				'public'             => (bool) $type->public,
				'hierarchical'       => (bool) $type->hierarchical,
				'has_archive'        => (bool) $type->has_archive,
				'supports'           => $this->supports( $features, $notes ),
				'show_in_rest'       => (bool) $type->show_in_rest,
				'rest_base'          => (string) $type->rest_base,
				'rewrite_slug'       => (string) ( $rw['slug'] ?? '' ) === $key ? '' : (string) ( $rw['slug'] ?? '' ),
				'rewrite_with_front' => (bool) ( $rw['with_front'] ?? true ),
				'query_var'          => is_string( $type->query_var ) && $type->query_var !== $key ? $type->query_var : '',
				'capability_type'    => '' === $caps ? 'post' : $caps,
				'taxonomies'         => array_values( get_object_taxonomies( $key ) ),
			);
			if ( is_string( $type->menu_icon ) && '' !== $type->menu_icon ) {
				$def['menu_icon'] = $type->menu_icon;
			}
			if ( is_numeric( $type->menu_position ) ) {
				$def['menu_position'] = (int) $type->menu_position;
			}
			if ( false === $type->rewrite ) {
				$notes[] = 'rewrite_disabled';
			}
			$out[ $key ] = array(
				'def'    => $def,
				'source' => self::SOURCE_CODE,
				'notes'  => $notes,
			);
		}
		return $out;
	}

	/**
	 * Taxonomies registered in code, read from their registered objects.
	 *
	 * @return array<string,array{def:array<string,mixed>,source:string,notes:string[]}>
	 */
	private function codeTaxonomies(): array {
		$out = array();
		foreach ( get_taxonomies( array( '_builtin' => false ), 'objects' ) as $key => $tax ) {
			$key = (string) $key;
			if ( $this->internal( $key ) ) {
				continue;
			}
			$notes  = array();
			$labels = (array) $tax->labels;
			$rw     = is_array( $tax->rewrite ) ? $tax->rewrite : array();
			$def    = array(
				'key'                  => $key,
				'singular'             => (string) ( $labels['singular_name'] ?? $key ),
				'plural'               => (string) ( $labels['name'] ?? '' ),
				'description'          => (string) $tax->description,
				'labels'               => array_filter( $labels, 'is_string' ),
				'object_types'         => array_values( (array) $tax->object_type ),
				'public'               => (bool) $tax->public,
				'hierarchical'         => (bool) $tax->hierarchical,
				'show_ui'              => (bool) $tax->show_ui,
				'show_in_menu'         => (bool) $tax->show_in_menu,
				'show_tagcloud'        => (bool) $tax->show_tagcloud,
				'show_in_quick_edit'   => (bool) $tax->show_in_quick_edit,
				'show_admin_column'    => (bool) $tax->show_admin_column,
				'show_in_rest'         => (bool) $tax->show_in_rest,
				'rest_base'            => (string) $tax->rest_base,
				'rewrite_slug'         => (string) ( $rw['slug'] ?? '' ) === $key ? '' : (string) ( $rw['slug'] ?? '' ),
				'rewrite_with_front'   => (bool) ( $rw['with_front'] ?? true ),
				'rewrite_hierarchical' => (bool) ( $rw['hierarchical'] ?? false ),
				'query_var'            => is_string( $tax->query_var ) && $tax->query_var !== $key ? $tax->query_var : '',
			);
			if ( false === $tax->meta_box_cb ) {
				$def['meta_box'] = 'none';
			}
			if ( null !== $tax->meta_box_cb && false !== $tax->meta_box_cb && ! in_array( $tax->meta_box_cb, array( 'post_categories_meta_box', 'post_tags_meta_box' ), true ) ) {
				$notes[] = 'custom_meta_box';
			}
			if ( false === $tax->rewrite ) {
				$notes[] = 'rewrite_disabled';
			}
			$out[ $key ] = array(
				'def'    => $def,
				'source' => self::SOURCE_CODE,
				'notes'  => $notes,
			);
		}
		return $out;
	}

	/**
	 * Decoded settings of the ACF post type or taxonomy posts.
	 *
	 * @param string $post_type `acf-post-type` or `acf-taxonomy`.
	 * @return array<int,array<string,mixed>>
	 */
	private function acfConfigs( string $post_type ): array {
		// ACF registers this status itself; without ACF active it must exist for the query to find disabled items.
		if ( null === get_post_status_object( 'acf-disabled' ) ) {
			register_post_status(
				'acf-disabled',
				array(
					'public'                    => false,
					'internal'                  => true,
					'exclude_from_search'       => true,
					'show_in_admin_all_list'    => false,
					'show_in_admin_status_list' => false,
				)
			);
		}
		$posts = get_posts(
			array(
				'post_type'        => $post_type,
				'post_status'      => array( 'publish', 'acf-disabled' ),
				'numberposts'      => 100,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			$config = is_string( $post->post_content ) ? unserialize( $post->post_content, array( 'allowed_classes' => false ) ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- ACF's own storage format, objects refused.
			if ( ! is_array( $config ) ) {
				continue;
			}
			$config['title'] = $post->post_title;
			if ( 'acf-disabled' === $post->post_status ) {
				$config['active'] = false;
			}
			$out[] = $config;
		}
		return $out;
	}

	/**
	 * A CPT UI option as arrays keyed by name.
	 *
	 * @param string $name Option name.
	 * @return array<string,array<string,mixed>>
	 */
	private function option( string $name ): array {
		$value = get_option( $name, array() );
		$out   = array();
		foreach ( is_array( $value ) ? $value : array() as $key => $entry ) {
			if ( is_array( $entry ) ) {
				$out[ (string) $key ] = $entry;
			}
		}
		return $out;
	}

	/**
	 * Rewrite and query variable settings of an ACF item.
	 *
	 * @param array<string,mixed> $c   ACF settings.
	 * @param array<string,mixed> $def Definition, changed in place.
	 * @return void
	 */
	private function acfRewrite( array $c, array &$def ): void {
		$rewrite = is_array( $c['rewrite'] ?? null ) ? $c['rewrite'] : array();
		if ( 'custom_permalink' === ( $rewrite['permalink_rewrite'] ?? '' ) ) {
			$def['rewrite_slug'] = (string) ( $rewrite['slug'] ?? '' );
		}
		if ( isset( $rewrite['with_front'] ) ) {
			$def['rewrite_with_front'] = $this->flag( $rewrite['with_front'] );
		}
		if ( isset( $rewrite['rewrite_hierarchical'] ) ) {
			$def['rewrite_hierarchical'] = $this->flag( $rewrite['rewrite_hierarchical'] );
		}
		if ( 'custom_query_var' === ( $c['query_var'] ?? '' ) ) {
			$def['query_var'] = (string) ( $c['query_var_name'] ?? '' );
		}
	}

	/**
	 * Rewrite and query variable settings of a CPT UI item.
	 *
	 * @param array<string,mixed> $c   CPT UI settings.
	 * @param array<string,mixed> $def Definition, changed in place.
	 * @return void
	 */
	private function cptuiRewrite( array $c, array &$def ): void {
		if ( $this->flag( $c['rewrite'] ?? true ) && '' !== (string) ( $c['rewrite_slug'] ?? '' ) ) {
			$def['rewrite_slug'] = (string) $c['rewrite_slug'];
		}
		if ( isset( $c['rewrite_withfront'] ) ) {
			$def['rewrite_with_front'] = $this->flag( $c['rewrite_withfront'] );
		}
		if ( isset( $c['rewrite_hierarchical'] ) ) {
			$def['rewrite_hierarchical'] = $this->flag( $c['rewrite_hierarchical'] );
		}
		if ( $this->flag( $c['query_var'] ?? false ) && '' !== (string) ( $c['query_var_slug'] ?? '' ) ) {
			$def['query_var'] = (string) $c['query_var_slug'];
		}
	}

	/**
	 * Booleans as ACF (`1`, `0`) and CPT UI (`"true"`, `"false"`) store them.
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	private function flag( mixed $value ): bool {
		return (bool) filter_var( $value, FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * The supported features among the ones named; others are listed in the notes.
	 *
	 * @param mixed[]  $features Feature names.
	 * @param string[] $notes    Notes, added to.
	 * @return string[]
	 */
	private function supports( array $features, array &$notes ): array {
		$features = array_values( array_filter( array_map( 'strval', $features ) ) );
		$unknown  = array_diff( $features, PostTypeValidator::SUPPORTS );
		if ( array() !== $unknown ) {
			$notes[] = 'unsupported_features:' . implode( ',', $unknown );
		}
		return array_values( array_intersect( $features, PostTypeValidator::SUPPORTS ) );
	}

	/**
	 * Whether a key is one of ACF's own internal types, not part of the site's content model.
	 *
	 * @param string $key Post type or taxonomy name.
	 * @return bool
	 */
	private function internal( string $key ): bool {
		return str_starts_with( $key, 'acf-' );
	}
}

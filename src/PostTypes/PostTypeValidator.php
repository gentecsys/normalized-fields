<?php
/**
 * One validator for post type definitions, used by the admin, REST, import and CLI.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Normalises a post type definition and reports every problem per field.
 */
final class PostTypeValidator {

	/**
	 * Longest key WordPress accepts.
	 */
	public const MAX_KEY = 20;

	/**
	 * Keys and query variables WordPress itself uses.
	 */
	private const RESERVED = array(
		'action',
		'author',
		'order',
		'theme',
		'type',
		'attachment',
		'attachment_id',
		'category',
		'custom_css',
		'customize_changeset',
		'depth',
		'embed',
		'feed',
		'link_category',
		'more',
		'name',
		'nav_menu',
		'nav_menu_item',
		'oembed_cache',
		'page',
		'pagename',
		'paged',
		'pb',
		'post',
		'post_format',
		'post_tag',
		'post_type',
		'posts',
		'preview',
		'revision',
		's',
		'search',
		'term',
		'terms',
		'tag',
		'taxonomy',
		'user_request',
		'wp_block',
		'wp_font_face',
		'wp_font_family',
		'wp_global_styles',
		'wp_navigation',
		'wp_template',
		'wp_template_part',
		'rest_route',
		'static',
		'subpost',
		'year',
		'monthnum',
		'day',
		'hour',
		'minute',
		'second',
		'cat',
		'p',
		'm',
		'w',
		'orderby',
		'fields',
		'offset',
		'comments',
		'withcomments',
		'withoutcomments',
		'error',
		'exact',
		'sentence',
		'calendar',
	);

	/**
	 * Features a type may support.
	 */
	public const SUPPORTS = array( 'title', 'editor', 'author', 'thumbnail', 'excerpt', 'trackbacks', 'custom-fields', 'comments', 'revisions', 'page-attributes', 'post-formats' );

	/**
	 * Label keys a definition may override, with the text generated from the singular and plural labels.
	 *
	 * @param string $singular Singular label.
	 * @param string $plural   Plural label.
	 * @return array<string,string>
	 */
	public static function generatedLabels( string $singular, string $plural ): array {
		return array(
			'name'               => $plural,
			'singular_name'      => $singular,
			/* translators: %s: singular label. */
			'add_new_item'       => sprintf( __( 'Add new %s', 'normalized-fields' ), $singular ),
			/* translators: %s: singular label. */
			'edit_item'          => sprintf( __( 'Edit %s', 'normalized-fields' ), $singular ),
			/* translators: %s: singular label. */
			'new_item'           => sprintf( __( 'New %s', 'normalized-fields' ), $singular ),
			/* translators: %s: singular label. */
			'view_item'          => sprintf( __( 'View %s', 'normalized-fields' ), $singular ),
			/* translators: %s: plural label. */
			'search_items'       => sprintf( __( 'Search %s', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'not_found'          => sprintf( __( 'No %s found', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'not_found_in_trash' => sprintf( __( 'No %s found in the trash', 'normalized-fields' ), $plural ),
			'all_items'          => $plural,
			'menu_name'          => $plural,
			/* translators: %s: singular label. */
			'archives'           => sprintf( __( '%s archives', 'normalized-fields' ), $singular ),
			/* translators: %s: plural label. */
			'items_list'         => sprintf( __( '%s list', 'normalized-fields' ), $plural ),
		);
	}

	/**
	 * Definition with every setting at its default.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'key'                => '',
			'singular'           => '',
			'plural'             => '',
			'description'        => '',
			'labels'             => array(),
			'public'             => true,
			'hierarchical'       => false,
			'has_archive'        => false,
			'supports'           => array( 'title', 'editor', 'thumbnail' ),
			'menu_icon'          => 'dashicons-admin-post',
			'menu_position'      => null,
			'show_in_rest'       => true,
			'rest_base'          => '',
			'rewrite_slug'       => '',
			'rewrite_with_front' => true,
			'query_var'          => '',
			'capability_type'    => 'post',
			'capability_roles'   => array( 'administrator' ),
			'taxonomies'         => array(),
			'active'             => true,
		);
	}

	/**
	 * Settings that change the URLs of a type; a change to one marks the rewrite rules stale.
	 *
	 * @return string[]
	 */
	public static function urlFields(): array {
		return array( 'key', 'public', 'has_archive', 'rewrite_slug', 'rewrite_with_front', 'query_var', 'active' );
	}

	/**
	 * Validate and normalise a definition.
	 *
	 * @param array<string,mixed>    $input   Raw input.
	 * @param string[]               $taken   Keys of the other NF definitions.
	 * @param array<string,callable> $lookups Where to look for clashes: pages, slugs, rest_bases, query_vars (lists of names) and exists (a bool).
	 * @return array<string,mixed>|\WP_Error Normalised definition, or an error whose data holds `errors` by field.
	 */
	public static function validate( array $input, array $taken = array(), array $lookups = array() ): array|\WP_Error {
		$d      = self::defaults();
		$errors = array();
		$key    = (string) ( $input['key'] ?? '' );
		if ( '' === $key || strtolower( $key ) !== $key || ! preg_match( '/^[a-z0-9_-]+$/', $key ) ) {
			$errors['key'] = __( 'Use lower case letters, numbers, dashes and underscores.', 'normalized-fields' );
		} elseif ( strlen( $key ) > self::MAX_KEY ) {
			$errors['key'] = sprintf(
				/* translators: %d: maximum length. */
				__( 'The key can have at most %d characters.', 'normalized-fields' ),
				self::MAX_KEY
			);
		} elseif ( in_array( $key, self::RESERVED, true ) ) {
			$errors['key'] = __( 'This key is reserved by WordPress.', 'normalized-fields' );
		} elseif ( in_array( $key, $taken, true ) ) {
			$errors['key'] = __( 'Another NF post type already uses this key.', 'normalized-fields' );
		} elseif ( isset( $lookups['exists'] ) && ( $lookups['exists'] )( $key ) ) {
			$errors['key'] = __( 'A post type with this key is already registered by WordPress, a plugin or the theme.', 'normalized-fields' );
		}
		$d['key'] = $key;
		foreach ( array( 'singular', 'plural' ) as $name ) {
			$d[ $name ] = trim( sanitize_text_field( (string) ( $input[ $name ] ?? '' ) ) );
		}
		if ( '' === $d['singular'] ) {
			$errors['singular'] = __( 'Enter a singular label.', 'normalized-fields' );
		}
		if ( '' === $d['plural'] ) {
			$d['plural'] = $d['singular'];
		}
		$d['labels'] = self::labels( $input['labels'] ?? array(), $d['singular'], $d['plural'] );

		$d['description'] = sanitize_textarea_field( (string) ( $input['description'] ?? '' ) );
		foreach ( array( 'public', 'hierarchical', 'has_archive', 'show_in_rest', 'rewrite_with_front', 'active' ) as $flag ) {
			$d[ $flag ] = array_key_exists( $flag, $input ) ? (bool) filter_var( $input[ $flag ], FILTER_VALIDATE_BOOLEAN ) : $d[ $flag ];
		}
		$supports = array_key_exists( 'supports', $input ) ? $input['supports'] : $d['supports'];
		$supports = is_array( $supports ) ? array_map( 'strval', $supports ) : array();
		if ( array_diff( $supports, self::SUPPORTS ) ) {
			$errors['supports'] = __( 'Unknown feature.', 'normalized-fields' );
		}
		$d['supports'] = array_values( array_intersect( self::SUPPORTS, $supports ) );

		$icon = (string) ( $input['menu_icon'] ?? $d['menu_icon'] );

		$d['menu_icon'] = preg_match( '/^(dashicons-[a-z0-9-]+|data:image\/svg\+xml;base64,[A-Za-z0-9+\/=]+)$/', $icon ) ? $icon : 'dashicons-admin-post';

		$position = $input['menu_position'] ?? null;

		$d['menu_position'] = ( null === $position || '' === $position ) ? null : max( 1, min( 100, (int) $position ) );

		$d['rest_base'] = sanitize_key( (string) ( $input['rest_base'] ?? '' ) );

		$d['rewrite_slug'] = trim( sanitize_title_with_dashes( (string) ( $input['rewrite_slug'] ?? '' ), '', 'save' ), '-' );

		$d['query_var'] = sanitize_key( (string) ( $input['query_var'] ?? '' ) );

		$caps = sanitize_key( (string) ( $input['capability_type'] ?? 'post' ) );

		$d['capability_type'] = '' === $caps ? 'post' : $caps;

		// Own capabilities named after the key; the roles that get them always include Administrator.
		if ( ! empty( $input['capability_own'] ) && '' !== $key ) {
			$d['capability_type'] = sanitize_key( $key );
		}
		if ( PostTypeCaps::clashes( $d['capability_type'] ) ) {
			$errors['capability_type'] = __( 'These capability names belong to WordPress itself. Use another key or capability type.', 'normalized-fields' );
		}
		$roles = is_array( $input['capability_roles'] ?? null ) ? array_map( 'sanitize_key', array_map( 'strval', $input['capability_roles'] ) ) : array();
		if ( isset( $lookups['roles'] ) ) {
			$roles = array_values( array_intersect( $roles, (array) ( $lookups['roles'] )() ) );
		}
		$d['capability_roles'] = array_values( array_unique( array_merge( array( 'administrator' ), array_filter( $roles ) ) ) );

		$taxonomies = is_array( $input['taxonomies'] ?? null ) ? $input['taxonomies'] : array();

		$d['taxonomies'] = array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $taxonomies ) ) ) ) );

		// Clashes of the public names.
		$slug = '' === $d['rewrite_slug'] ? $key : $d['rewrite_slug'];
		if ( $d['public'] && '' !== $key && ! isset( $errors['key'] ) ) {
			if ( isset( $lookups['pages'] ) && ( $lookups['pages'] )( $slug ) ) {
				$errors['rewrite_slug'] = sprintf(
					/* translators: %s: URL slug. */
					__( 'The slug "%s" is used by a page.', 'normalized-fields' ),
					$slug
				);
			} elseif ( isset( $lookups['slugs'] ) && in_array( $slug, (array) ( $lookups['slugs'] )( $key ), true ) ) {
				$errors['rewrite_slug'] = sprintf(
					/* translators: %s: URL slug. */
					__( 'The slug "%s" is used by another post type or taxonomy.', 'normalized-fields' ),
					$slug
				);
			}
		}
		$base = '' === $d['rest_base'] ? $key : $d['rest_base'];
		if ( $d['show_in_rest'] && '' !== $key && isset( $lookups['rest_bases'] ) && in_array( $base, (array) ( $lookups['rest_bases'] )( $key ), true ) ) {
			$errors['rest_base'] = sprintf(
				/* translators: %s: REST base. */
				__( 'The REST base "%s" is already in use.', 'normalized-fields' ),
				$base
			);
		}
		if ( '' !== $d['query_var'] && ( in_array( $d['query_var'], self::RESERVED, true ) || ( isset( $lookups['query_vars'] ) && in_array( $d['query_var'], (array) ( $lookups['query_vars'] )( $key ), true ) ) ) ) {
			$errors['query_var'] = __( 'This query variable is already in use.', 'normalized-fields' );
		}
		if ( array() !== $errors ) {
			return new \WP_Error(
				'nfields_post_type_invalid',
				__( 'The post type is not valid.', 'normalized-fields' ),
				array(
					'status' => 400,
					'errors' => $errors,
				)
			);
		}
		return $d;
	}

	/**
	 * Keep only the labels a person changed: known keys whose text differs from the generated one.
	 *
	 * @param mixed  $input    Raw `labels` value.
	 * @param string $singular Singular label.
	 * @param string $plural   Plural label.
	 * @return array<string,string>
	 */
	private static function labels( mixed $input, string $singular, string $plural ): array {
		$out       = array();
		$generated = self::generatedLabels( $singular, $plural );
		foreach ( is_array( $input ) ? $input : array() as $name => $text ) {
			$name = (string) $name;
			$text = is_scalar( $text ) ? trim( sanitize_text_field( (string) $text ) ) : '';
			if ( isset( $generated[ $name ] ) && '' !== $text && $text !== $generated[ $name ] ) {
				$out[ $name ] = $text;
			}
		}
		return $out;
	}
}

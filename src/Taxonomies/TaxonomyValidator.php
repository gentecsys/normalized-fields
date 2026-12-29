<?php
/**
 * One validator for taxonomy definitions, used by the admin, REST, import and CLI.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Taxonomies;

defined( 'ABSPATH' ) || exit;

/**
 * Normalises a taxonomy definition and reports every problem per field.
 */
final class TaxonomyValidator {

	/**
	 * Longest key WordPress accepts.
	 */
	public const MAX_KEY = 32;

	/**
	 * Meta box choices: WordPress default, none, or NF's own picker styles.
	 */
	public const META_BOXES = array( 'default', 'none', 'checkbox', 'radio', 'select', 'tokens' );

	/**
	 * Terms WordPress reserves; a taxonomy key or query variable may not use them.
	 */
	public const RESERVED = array(
		'attachment',
		'attachment_id',
		'author',
		'author_name',
		'calendar',
		'cat',
		'category',
		'category__and',
		'category__in',
		'category__not_in',
		'category_name',
		'comments_per_page',
		'comments_popup',
		'custom',
		'customize_messenger_channel',
		'customized',
		'cpage',
		'day',
		'debug',
		'embed',
		'error',
		'exact',
		'feed',
		'fields',
		'hour',
		'link_category',
		'm',
		'minute',
		'monthnum',
		'more',
		'name',
		'nav_menu',
		'nav_menu_item',
		'nonce',
		'nopaging',
		'offset',
		'order',
		'orderby',
		'p',
		'page',
		'page_id',
		'paged',
		'pagename',
		'pb',
		'perm',
		'post',
		'post__in',
		'post__not_in',
		'post_format',
		'post_mime_type',
		'post_status',
		'post_tag',
		'post_type',
		'posts',
		'posts_per_archive_page',
		'posts_per_page',
		'preview',
		'robots',
		's',
		'search',
		'second',
		'sentence',
		'showposts',
		'static',
		'subpost',
		'subpost_id',
		'tag',
		'tag__and',
		'tag__in',
		'tag__not_in',
		'tag_id',
		'tag_slug__and',
		'tag_slug__in',
		'taxonomy',
		'tb',
		'term',
		'terms',
		'theme',
		'themes',
		'title',
		'type',
		'types',
		'w',
		'withcomments',
		'withoutcomments',
		'year',
	);

	/**
	 * Label texts generated from the singular and plural labels.
	 *
	 * @param string $singular Singular label.
	 * @param string $plural   Plural label.
	 * @return array<string,string>
	 */
	public static function generatedLabels( string $singular, string $plural ): array {
		return array(
			'name'                  => $plural,
			'singular_name'         => $singular,
			/* translators: %s: plural label. */
			'search_items'          => sprintf( __( 'Search %s', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'popular_items'         => sprintf( __( 'Popular %s', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'all_items'             => sprintf( __( 'All %s', 'normalized-fields' ), $plural ),
			/* translators: %s: singular label. */
			'parent_item'           => sprintf( __( 'Parent %s', 'normalized-fields' ), $singular ),
			/* translators: %s: singular label. */
			'parent_item_colon'     => sprintf( __( 'Parent %s:', 'normalized-fields' ), $singular ),
			/* translators: %s: singular label. */
			'edit_item'             => sprintf( __( 'Edit %s', 'normalized-fields' ), $singular ),
			/* translators: %s: singular label. */
			'view_item'             => sprintf( __( 'View %s', 'normalized-fields' ), $singular ),
			/* translators: %s: singular label. */
			'update_item'           => sprintf( __( 'Update %s', 'normalized-fields' ), $singular ),
			/* translators: %s: singular label. */
			'add_new_item'          => sprintf( __( 'Add new %s', 'normalized-fields' ), $singular ),
			/* translators: %s: singular label. */
			'new_item_name'         => sprintf( __( 'New %s name', 'normalized-fields' ), $singular ),
			/* translators: %s: plural label. */
			'add_or_remove_items'   => sprintf( __( 'Add or remove %s', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'choose_from_most_used' => sprintf( __( 'Choose from the most used %s', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'not_found'             => sprintf( __( 'No %s found', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'no_terms'              => sprintf( __( 'No %s', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'items_list'            => sprintf( __( '%s list', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'items_list_navigation' => sprintf( __( '%s list navigation', 'normalized-fields' ), $plural ),
			/* translators: %s: plural label. */
			'back_to_items'         => sprintf( __( 'Back to %s', 'normalized-fields' ), $plural ),
			'menu_name'             => $plural,
		);
	}

	/**
	 * Definition with every setting at its default.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'key'                  => '',
			'singular'             => '',
			'plural'               => '',
			'description'          => '',
			'labels'               => array(),
			'object_types'         => array( 'post' ),
			'public'               => true,
			'hierarchical'         => false,
			'show_ui'              => true,
			'show_in_menu'         => true,
			'show_tagcloud'        => true,
			'show_in_quick_edit'   => true,
			'show_admin_column'    => false,
			'meta_box'             => 'default',
			'meta_box_single'      => false,
			'meta_box_required'    => false,
			'show_in_rest'         => true,
			'rest_base'            => '',
			'rewrite_slug'         => '',
			'rewrite_with_front'   => true,
			'rewrite_hierarchical' => false,
			'query_var'            => '',
			'active'               => true,
		);
	}

	/**
	 * Settings that change the URLs of a taxonomy; a change to one marks the rewrite rules stale.
	 *
	 * @return string[]
	 */
	public static function urlFields(): array {
		return array( 'key', 'public', 'rewrite_slug', 'rewrite_with_front', 'rewrite_hierarchical', 'query_var', 'active' );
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
			$errors['key'] = __( 'Another NF taxonomy already uses this key.', 'normalized-fields' );
		} elseif ( isset( $lookups['exists'] ) && ( $lookups['exists'] )( $key ) ) {
			$errors['key'] = __( 'A taxonomy with this key is already registered by WordPress, a plugin or the theme.', 'normalized-fields' );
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
		$d['labels']      = self::labels( $input['labels'] ?? array(), $d['singular'], $d['plural'] );
		$d['description'] = sanitize_textarea_field( (string) ( $input['description'] ?? '' ) );

		$flags = array( 'public', 'hierarchical', 'show_ui', 'show_in_menu', 'show_tagcloud', 'show_in_quick_edit', 'show_admin_column', 'meta_box_single', 'meta_box_required', 'show_in_rest', 'rewrite_with_front', 'rewrite_hierarchical', 'active' );
		foreach ( $flags as $flag ) {
			$d[ $flag ] = array_key_exists( $flag, $input ) ? (bool) filter_var( $input[ $flag ], FILTER_VALIDATE_BOOLEAN ) : $d[ $flag ];
		}

		$box = (string) ( $input['meta_box'] ?? $d['meta_box'] );
		if ( ! in_array( $box, self::META_BOXES, true ) ) {
			$errors['meta_box'] = __( 'Unknown meta box choice.', 'normalized-fields' );
			$box                = 'default';
		}
		$d['meta_box'] = $box;

		$types = array_key_exists( 'object_types', $input ) ? $input['object_types'] : $d['object_types'];
		$types = is_array( $types ) ? array_map( 'strval', $types ) : array();

		$d['object_types'] = array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );

		$d['rest_base']    = sanitize_key( (string) ( $input['rest_base'] ?? '' ) );
		$d['rewrite_slug'] = trim( sanitize_title_with_dashes( (string) ( $input['rewrite_slug'] ?? '' ), '', 'save' ), '-' );
		$d['query_var']    = sanitize_key( (string) ( $input['query_var'] ?? '' ) );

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
					__( 'The slug "%s" is used by a post type or another taxonomy.', 'normalized-fields' ),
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
				'nfields_taxonomy_invalid',
				__( 'The taxonomy is not valid.', 'normalized-fields' ),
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

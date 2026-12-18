<?php
/**
 * Options page definitions: stored in the database and added in code.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Holds every options page definition. Stored pages live in one option and go through one validator; pages added with
 * `acf_add_options_page()` and `acf_add_options_sub_page()` are kept in memory and are read-only. A code page wins over a
 * stored page with the same slug.
 */
final class OptionsPageRegistry {

	/**
	 * Option that holds the stored definitions, keyed by slug.
	 */
	public const OPTION = 'nf_options_pages';

	/**
	 * Slug of the default page (ACF's `acf-options`).
	 */
	public const DEFAULT_SLUG = 'acf-options';

	/**
	 * Pages added in code, keyed by slug.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $code = array();

	/**
	 * Add a page in code. Invalid input is refused with the validator's error; the first page with a slug stays, as in ACF.
	 *
	 * @param array<string,mixed> $args ACF-style page arguments (`page_title`, `menu_title`, `menu_slug`, `parent_slug`, `capability`, `position`, `icon_url`, `redirect`, `post_id`, `update_button`, `updated_message`).
	 * @param bool                $sub  Whether the page goes under the default page when it names no parent.
	 * @return array<string,mixed>|\WP_Error The normalised page.
	 */
	public function addCodePage( array $args, bool $sub = false ): array|\WP_Error {
		$args = array_filter( $args, static fn( $value ): bool => null === $value || is_scalar( $value ) );
		// Older ACF names of the same settings.
		foreach ( array(
			'title'  => 'page_title',
			'menu'   => 'menu_title',
			'slug'   => 'menu_slug',
			'parent' => 'parent_slug',
		) as $old => $new ) {
			if ( ! empty( $args[ $old ] ) ) {
				$args[ $new ] = $args[ $old ];
			}
		}
		$title = trim( (string) ( $args['page_title'] ?? '' ) );
		$menu  = trim( (string) ( $args['menu_title'] ?? '' ) );
		$slug  = (string) ( $args['menu_slug'] ?? '' );
		if ( '' === $title . $menu . $slug ) {
			// ACF's no-argument call adds the default page.
			$title = __( 'Options', 'normalized-fields' );
			$slug  = self::DEFAULT_SLUG;
		}
		$menu = '' === $menu ? $title : $menu;
		if ( '' === $slug ) {
			// The slug ACF makes, so location rules exported from ACF find the page.
			$slug = self::DEFAULT_SLUG . '-' . sanitize_title( $menu );
		}
		$parent = (string) ( $args['parent_slug'] ?? '' );
		$parent = $sub && '' === $parent ? self::DEFAULT_SLUG : $parent;
		if ( $sub && self::DEFAULT_SLUG === $parent && null === $this->find( self::DEFAULT_SLUG ) ) {
			$this->addCodePage( array() );
		}
		$page = self::validate(
			array(
				'title'           => '' !== $title ? $title : ( '' !== $menu ? $menu : self::titleFromSlug( $slug ) ),
				'menu_title'      => $menu,
				'slug'            => $slug,
				'parent'          => $parent,
				// ACF's default, so editors keep the pages a theme adds; stored pages default to `manage_options`.
				'capability'      => $args['capability'] ?? 'edit_posts',
				'position'        => $args['position'] ?? null,
				'icon'            => $args['icon_url'] ?? '',
				'redirect'        => $args['redirect'] ?? true,
				'post_id'         => $args['post_id'] ?? '',
				'update_button'   => $args['update_button'] ?? '',
				'updated_message' => $args['updated_message'] ?? '',
			),
			array_map( 'strval', array_keys( $this->code ) )
		);
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$page['source']              = 'code';
		$this->code[ $page['slug'] ] = $page;
		return $page;
	}

	/**
	 * A page as ACF's functions return it: themes read `menu_slug` from it to add sub pages.
	 *
	 * @param array<string,mixed> $page Page.
	 * @return array<string,mixed>
	 */
	public static function toAcf( array $page ): array {
		return array(
			'page_title'      => $page['title'],
			'menu_title'      => $page['menu_title'],
			'menu_slug'       => $page['slug'],
			'parent_slug'     => $page['parent'],
			'capability'      => $page['capability'],
			'position'        => $page['position'],
			'icon_url'        => $page['icon'],
			'redirect'        => $page['redirect'],
			'post_id'         => '' === $page['post_id'] ? 'options' : $page['post_id'],
			'update_button'   => $page['update_button'],
			'updated_message' => $page['updated_message'],
		);
	}

	/**
	 * Title for a page that only has a slug.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	public static function titleFromSlug( string $slug ): string {
		return self::DEFAULT_SLUG === $slug ? __( 'Options', 'normalized-fields' ) : ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
	}

	/**
	 * Every page, code pages first, stored pages after; inactive stored pages are included.
	 *
	 * @return array<string,array<string,mixed>> Keyed by slug.
	 */
	public function all(): array {
		$out = $this->code;
		foreach ( $this->stored() as $slug => $page ) {
			if ( ! isset( $out[ $slug ] ) ) {
				$out[ $slug ] = $page;
			}
		}
		return $out;
	}

	/**
	 * Pages that should appear in the admin menu.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function active(): array {
		return array_filter( $this->all(), static fn( array $p ): bool => ! empty( $p['active'] ) );
	}

	/**
	 * One page by slug (`option` means the default page).
	 *
	 * @param string $slug Slug.
	 * @return array<string,mixed>|null
	 */
	public function find( string $slug ): ?array {
		$slug = sanitize_key( $slug );
		$slug = 'option' === $slug ? self::DEFAULT_SLUG : $slug;
		return $this->all()[ $slug ] ?? null;
	}

	/**
	 * Stored definitions, each normalised.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function stored(): array {
		$raw = get_option( self::OPTION, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $slug => $page ) {
			if ( is_array( $page ) && '' !== $slug ) {
				// PHP turns a slug such as `2026` into an integer key.
				$out[ $slug ] = self::normalise( $page + array( 'slug' => (string) $slug ) );
			}
		}
		return $out;
	}

	/**
	 * Create a stored page, or update the settings sent for the one named by `$existing`. A changed slug moves the definition; values are kept by
	 * the page's post ID, so they stay where they were.
	 *
	 * @param array<string,mixed> $input    Raw input.
	 * @param string              $existing Slug of the page being edited, or '' to create.
	 * @return array<string,mixed>|\WP_Error The stored page.
	 */
	public function save( array $input, string $existing = '' ): array|\WP_Error {
		$stored = $this->stored();
		if ( '' !== $existing && ! isset( $stored[ $existing ] ) ) {
			return new \WP_Error( 'nf_options_page_not_found', __( 'Options page not found.', 'normalized-fields' ), array( 'status' => 404 ) );
		}
		$taken = array_keys( $this->code );
		foreach ( array_keys( $stored ) as $slug ) {
			if ( (string) $slug !== $existing ) {
				$taken[] = $slug;
			}
		}
		if ( '' !== $existing ) {
			// Settings that aren't sent keep their value; a menu title that only repeated the title follows it.
			$old = $stored[ $existing ];
			if ( $old['menu_title'] === $old['title'] ) {
				unset( $old['menu_title'] );
			}
			$input += $old;
		}
		$page = self::validate( $input, array_map( 'strval', $taken ) );
		if ( ! is_wp_error( $page ) && $page['slug'] !== $existing && self::clashesWithAdmin( $page['slug'] ) ) {
			$page = new \WP_Error( 'nf_options_page_slug_clash', __( 'This menu slug clashes with an existing admin page.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		// A renamed default-storage page keeps its values: they are under `options`, not under the slug.
		unset( $stored[ $existing ] );
		$stored[ $page['slug'] ] = $page;
		update_option( self::OPTION, array_map( static fn( array $p ): array => array_diff_key( $p, array( 'source' => 1 ) ), $stored ), false );
		return $page;
	}

	/**
	 * Delete a stored page. Values are not touched.
	 *
	 * @param string $slug Slug.
	 * @return bool Whether a stored page was removed.
	 */
	public function delete( string $slug ): bool {
		$stored = $this->stored();
		if ( ! isset( $stored[ $slug ] ) ) {
			return false;
		}
		unset( $stored[ $slug ] );
		update_option( self::OPTION, array_map( static fn( array $p ): array => array_diff_key( $p, array( 'source' => 1 ) ), $stored ), false );
		return true;
	}

	/**
	 * Slug for a title: sanitised, and made unique against the taken slugs and the admin pages.
	 *
	 * @param string   $title Title.
	 * @param string[] $taken Slugs already used.
	 * @return string
	 */
	public static function slugFromTitle( string $title, array $taken = array() ): string {
		$base = sanitize_title( $title );
		$base = '' === $base ? 'options' : $base;
		$slug = $base;
		$i    = 2;
		while ( in_array( $slug, $taken, true ) || self::clashesWithAdmin( $slug ) ) {
			$slug = $base . '-' . $i;
			++$i;
		}
		return $slug;
	}

	/**
	 * Validate and normalise a definition. The one validator for every path (forms, REST, code).
	 *
	 * @param array<string,mixed> $in    Raw input; an empty slug is made from the title.
	 * @param string[]            $taken Slugs already in use by other pages.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function validate( array $in, array $taken = array() ): array|\WP_Error {
		$title = trim( sanitize_text_field( (string) ( $in['title'] ?? '' ) ) );
		if ( '' === $title ) {
			return new \WP_Error( 'nf_options_page_invalid', __( 'An options page needs a title.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$slug = sanitize_key( (string) ( $in['slug'] ?? '' ) );
		if ( '' === $slug ) {
			$slug = sanitize_key( self::slugFromTitle( $title, $taken ) );
		}
		if ( '' === $slug ) {
			return new \WP_Error( 'nf_options_page_invalid', __( 'The menu slug is not valid.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( in_array( $slug, $taken, true ) ) {
			return new \WP_Error( 'nf_options_page_slug_taken', __( 'Another options page already uses this menu slug.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$parent = (string) ( $in['parent'] ?? '' );
		$parent = preg_match( '/^[A-Za-z0-9_.\-?=&\/]+$/', $parent ) ? $parent : '';
		if ( $slug === $parent || OptionsPages::PREFIX . $slug === $parent ) {
			return new \WP_Error( 'nf_options_page_invalid', __( 'A page cannot be its own parent.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		// An object ID (`12`, `term_5`) or any option prefix (`my_theme`), as in ACF.
		$post_id = $in['post_id'] ?? '';
		$post_id = false === $post_id ? '' : $post_id;
		if ( ! is_int( $post_id ) && ! ( is_string( $post_id ) && preg_match( '/^[A-Za-z0-9_-]{0,100}$/', $post_id ) ) ) {
			return new \WP_Error( 'nf_options_page_invalid', __( 'The value location is not valid.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		return self::normalise(
			array(
				'slug'    => $slug,
				'title'   => $title,
				'parent'  => $parent,
				'post_id' => (string) $post_id,
			) + $in
		);
	}

	/**
	 * Fill defaults and clean every field.
	 *
	 * @param array<string,mixed> $in Definition.
	 * @return array<string,mixed>
	 */
	public static function normalise( array $in ): array {
		$title      = trim( sanitize_text_field( (string) ( $in['title'] ?? '' ) ) );
		$menu_title = trim( sanitize_text_field( (string) ( $in['menu_title'] ?? '' ) ) );
		$capability = sanitize_key( (string) ( $in['capability'] ?? '' ) );
		$position   = $in['position'] ?? null;
		$icon       = trim( (string) ( $in['icon'] ?? '' ) );
		if ( '' !== $icon && ! preg_match( '/^(dashicons-[a-z0-9-]+|https?:\/\/\S+|data:image\/svg\+xml;base64,[A-Za-z0-9+\/=]+)$/', $icon ) ) {
			$icon = '';
		}
		return array(
			'slug'            => sanitize_key( (string) ( $in['slug'] ?? '' ) ),
			'title'           => $title,
			'menu_title'      => '' === $menu_title ? $title : $menu_title,
			'parent'          => (string) ( $in['parent'] ?? '' ),
			'capability'      => '' === $capability ? 'manage_options' : $capability,
			'position'        => is_numeric( $position ) ? (int) $position : null,
			'icon'            => '' === $icon ? 'dashicons-admin-settings' : $icon,
			'redirect'        => ! isset( $in['redirect'] ) || (bool) $in['redirect'],
			'post_id'         => (string) ( $in['post_id'] ?? '' ),
			'update_button'   => sanitize_text_field( (string) ( $in['update_button'] ?? '' ) ),
			'updated_message' => sanitize_text_field( (string) ( $in['updated_message'] ?? '' ) ),
			'active'          => ! isset( $in['active'] ) || (bool) $in['active'],
			'source'          => 'code' === ( $in['source'] ?? '' ) ? 'code' : 'db',
		);
	}

	/**
	 * The ACF object ID values are stored under: the page's own post ID, else `option`.
	 *
	 * @param array<string,mixed> $page Page.
	 * @return string|int
	 */
	public static function storageId( array $page ): string|int {
		$id = (string) ( $page['post_id'] ?? '' );
		return '' === $id ? 'option' : ( ctype_digit( $id ) ? (int) $id : $id );
	}

	/**
	 * Whether a slug is already a menu or submenu page that isn't an NF options page.
	 *
	 * @param string $slug Slug.
	 * @return bool
	 */
	private static function clashesWithAdmin( string $slug ): bool {
		global $menu, $submenu;
		$items = is_array( $menu ) ? $menu : array();
		foreach ( is_array( $submenu ) ? $submenu : array() as $children ) {
			$items = array_merge( $items, array_values( (array) $children ) );
		}
		return in_array( $slug, array_column( $items, 2 ), true )
			|| in_array( $slug, array( 'index', 'options', 'options-general', 'plugins', 'users', 'tools', 'themes', 'upload', 'edit', 'profile', 'update-core' ), true );
	}
}

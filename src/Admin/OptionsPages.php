<?php
/**
 * Options page screens that carry the NF edit form.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

use NFields\Acf\LocalRegistry;
use NFields\Core\PluginSettings;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an admin page for every options page that an active collection's location names, and mounts the edit form on
 * it. The form reads and saves through the `nfields/v1/admin/objects/options` routes. The REST routes accept only the
 * slugs this class lists.
 */
final class OptionsPages {

	/**
	 * Menu slug prefix.
	 */
	public const PREFIX = 'nfields-options-';

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry            $registry Collection registry.
	 * @param OptionsPageRegistry|null $pages    Page definitions (the plugin's registry when null).
	 */
	public function __construct( private readonly LocalRegistry $registry, private readonly ?OptionsPageRegistry $pages = null ) {}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// After other plugins, as ACF does, so their menus can be parents.
		add_action( 'admin_menu', array( $this, 'addPages' ), 99 );
	}

	/**
	 * Options page slugs named by the location rules of active collections.
	 *
	 * @param LocalRegistry            $registry Collection registry.
	 * @param OptionsPageRegistry|null $pages    Page definitions (the plugin's registry when null).
	 * @return string[] Slugs as sanitize_key() leaves them; `acf-options` is the default page. Defined active pages come first; a page switched off stays off when a rule names it.
	 */
	public static function slugs( LocalRegistry $registry, ?OptionsPageRegistry $pages = null ): array {
		$out = array();
		$off = array();
		foreach ( ( $pages ?? Plugin::optionsPageRegistry() )->all() as $page ) {
			if ( $page['active'] ) {
				$out[ $page['slug'] ] = $page['slug'];
			} else {
				$off[ $page['slug'] ] = true;
			}
		}
		foreach ( $registry->groups() as $group ) {
			if ( isset( $group['active'] ) && ! $group['active'] ) {
				continue;
			}
			foreach ( self::ruleSlugs( $group ) as $slug ) {
				if ( ! isset( $off[ $slug ] ) ) {
					$out[ $slug ] = $slug;
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Options page slugs a collection's location rules name.
	 *
	 * @param array<string,mixed> $group Collection.
	 * @return string[]
	 */
	public static function ruleSlugs( array $group ): array {
		$out = array();
		foreach ( (array) ( $group['location'] ?? array() ) as $rules ) {
			foreach ( (array) $rules as $rule ) {
				if ( ! is_array( $rule ) || 'options_page' !== ( $rule['param'] ?? '' ) || '==' !== ( $rule['operator'] ?? '==' ) ) {
					continue;
				}
				$slug = sanitize_key( (string) ( $rule['value'] ?? '' ) );
				if ( '' !== $slug ) {
					$out[] = $slug;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Choices for the Options page location rule: the default page first, then every page in the menu.
	 *
	 * @param LocalRegistry            $registry Collection registry.
	 * @param OptionsPageRegistry|null $pages    Page definitions (the plugin's registry when null).
	 * @return array<int,array{value:string,label:string}>
	 */
	public static function ruleChoices( LocalRegistry $registry, ?OptionsPageRegistry $pages = null ): array {
		$default = OptionsPageRegistry::DEFAULT_SLUG;
		$out     = array(
			array(
				'value' => $default,
				'label' => sprintf(
					/* translators: %s: title of the default options page. */
					__( '%s (default page)', 'normalized-fields' ),
					self::definition( $default, $pages )['title']
				),
			),
		);
		foreach ( self::slugs( $registry, $pages ) as $slug ) {
			if ( $default !== (string) $slug ) {
				$out[] = array(
					'value' => (string) $slug,
					'label' => self::definition( (string) $slug, $pages )['title'],
				);
			}
		}
		return $out;
	}

	/**
	 * Whether the slug (as the REST route gives it, `option` for the default page) is a known options page.
	 *
	 * @param LocalRegistry            $registry Collection registry.
	 * @param string                   $slug     Slug from the route.
	 * @param OptionsPageRegistry|null $pages    Page definitions (the plugin's registry when null).
	 * @return bool
	 */
	public static function isKnown( LocalRegistry $registry, string $slug, ?OptionsPageRegistry $pages = null ): bool {
		$slug = sanitize_key( $slug );
		return in_array( 'option' === $slug ? 'acf-options' : $slug, self::slugs( $registry, $pages ), true );
	}

	/**
	 * Definition for a slug: the registered page, or one made from the slug for a page only a rule names.
	 *
	 * @param string                   $slug  Slug (`option` is the default page).
	 * @param OptionsPageRegistry|null $pages Page definitions (the plugin's registry when null).
	 * @return array<string,mixed>
	 */
	public static function definition( string $slug, ?OptionsPageRegistry $pages = null ): array {
		$slug = sanitize_key( $slug );
		$slug = 'option' === $slug ? OptionsPageRegistry::DEFAULT_SLUG : $slug;
		$page = ( $pages ?? Plugin::optionsPageRegistry() )->find( $slug );
		if ( null !== $page ) {
			return $page;
		}
		return OptionsPageRegistry::normalise(
			array(
				'slug'       => $slug,
				'title'      => OptionsPageRegistry::titleFromSlug( $slug ),
				'capability' => 'manage_options',
				'position'   => 81,
			)
		);
	}

	/**
	 * Add one admin page per options page: top level pages first, then sub pages.
	 *
	 * @return void
	 */
	public function addPages(): void {
		$defs = array();
		foreach ( self::slugs( $this->registry, $this->pages ) as $slug ) {
			$defs[ $slug ] = self::definition( $slug, $this->pages );
		}
		$children = array();
		foreach ( $defs as $slug => $def ) {
			$parent = self::parentMenu( $def, $defs );
			if ( '' !== $parent ) {
				$children[ $parent ][] = $slug;
				continue;
			}
			$hook = add_menu_page( $def['title'], $def['menu_title'], $def['capability'], self::PREFIX . $slug, fn() => $this->render( (string) $slug ), $def['icon'], $def['position'] ?? 81 );
			add_action( 'admin_print_scripts-' . $hook, array( EditFormBox::class, 'enqueueAssets' ) );
		}
		foreach ( $children as $parent => $slugs ) {
			foreach ( $slugs as $slug ) {
				$def  = $defs[ $slug ];
				$hook = add_submenu_page( (string) $parent, $def['title'], $def['menu_title'], $def['capability'], self::PREFIX . $slug, fn() => $this->render( (string) $slug ), $def['position'] );
				if ( is_string( $hook ) ) {
					add_action( 'admin_print_scripts-' . $hook, array( EditFormBox::class, 'enqueueAssets' ) );
				}
			}
			$own    = str_starts_with( (string) $parent, self::PREFIX ) ? ( $defs[ substr( (string) $parent, strlen( self::PREFIX ) ) ] ?? null ) : null;
			$usable = array_filter( $slugs, static fn( $slug ): bool => current_user_can( $defs[ $slug ]['capability'] ) );
			if ( null !== $own && $own['redirect'] && array() !== $usable ) {
				// The page only opens its first sub page, so it gets no entry of its own in the submenu.
				remove_submenu_page( (string) $parent, (string) $parent );
				$target = self::PREFIX . reset( $usable );
				add_action( 'load-toplevel_page_' . $parent, static fn() => self::redirectTo( $target ) );
			}
		}
	}

	/**
	 * Menu slug to put a page under, or '' for the top level. A page whose parent isn't in the menu goes to the top level,
	 * so it can still be reached; under a sub page it goes next to that sub page, as the menu has two levels.
	 *
	 * @param array<string,mixed>               $def  Page.
	 * @param array<string,array<string,mixed>> $defs Every page in the menu, keyed by slug.
	 * @return string
	 */
	private static function parentMenu( array $def, array $defs ): string {
		$parent = $def['parent'];
		$seen   = array( $def['slug'] => true );
		while ( isset( $defs[ $parent ] ) ) {
			if ( isset( $seen[ $parent ] ) ) {
				return '';
			}
			$seen[ $parent ] = true;
			$above           = $defs[ $parent ]['parent'];
			if ( '' === $above || ( ! isset( $defs[ $above ] ) && ! self::inMenu( $above ) ) ) {
				return self::PREFIX . $parent;
			}
			$parent = $above;
		}
		return '' !== $parent && self::inMenu( $parent ) ? $parent : '';
	}

	/**
	 * Whether a menu slug is a top level admin menu.
	 *
	 * @param string $slug Menu slug.
	 * @return bool
	 */
	private static function inMenu( string $slug ): bool {
		global $menu;
		return in_array( $slug, array_column( is_array( $menu ) ? $menu : array(), 2 ), true );
	}

	/**
	 * Open another admin page instead of this one.
	 *
	 * @param string $menu_slug Menu slug.
	 * @return void
	 */
	private static function redirectTo( string $menu_slug ): void {
		wp_safe_redirect( admin_url( 'admin.php?page=' . $menu_slug ) );
		exit;
	}

	/**
	 * Print the page: a titled mount per active collection that matches the options page.
	 *
	 * @param string $slug Options page slug.
	 * @return void
	 */
	private function render( string $slug ): void {
		$def = self::definition( $slug, $this->pages );
		if ( ! current_user_can( $def['capability'] ) ) {
			return;
		}
		$id      = 'acf-options' === $slug ? 'option' : $slug;
		$groups  = array_filter( $this->registry->groups( array( 'options_page' => $slug ) ), static fn( array $group ): bool => ! isset( $group['active'] ) || (bool) $group['active'] );
		$history = array() !== $groups && ( new OptionsHistory( new PluginSettings() ) )->enabled();
		echo '<div class="wrap nfields-options-page"><h1 class="wp-heading-inline">' . esc_html( get_admin_page_title() ) . '</h1>';
		if ( $history ) {
			echo ' <a class="page-title-action" href="#nfields-options-history">' . esc_html__( 'History', 'normalized-fields' ) . '</a><hr class="wp-header-end" />';
		}
		if ( self::wasSaved( $slug ) ) {
			// The browser submits this form only after the fields were saved through the REST API.
			$message = '' === $def['updated_message'] ? __( 'Changes saved.', 'normalized-fields' ) : $def['updated_message'];
			echo '<div id="nfields-options-saved" class="notice notice-success is-dismissible" role="status"><p>' . esc_html( $message ) . '</p></div>';
		}
		if ( array() === $groups ) {
			echo '<div class="nfields-options-card nfields-options-card--empty"><p>' . esc_html__( 'This page has no fields yet. Choose it in the location rules of a collection.', 'normalized-fields' ) . '</p>';
			if ( current_user_can( AdminPage::CAPABILITY ) ) {
				echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . AdminPage::SLUG ) ) . '">' . esc_html__( 'Go to collections', 'normalized-fields' ) . '</a></p>';
			}
			echo '</div></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=' . self::PREFIX . $slug ) ) . '">';
		wp_nonce_field( 'nfields_options_saved_' . $slug, 'nfields_options_nonce' );
		foreach ( $groups as $group ) {
			printf(
				'<div class="nfields-options-card"><h2 class="nfields-options-card__title">%1$s</h2><div class="nfields-edit-form-mount" data-type="options" data-id="%2$s" data-collection="%3$s" data-label="top" data-instructions="label"></div></div>',
				esc_html( (string) ( $group['title'] ?? '' ) ),
				esc_attr( $id ),
				esc_attr( (string) $group['key'] )
			);
		}
		$button = '' === $def['update_button'] ? __( 'Save changes', 'normalized-fields' ) : $def['update_button'];
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html( $button ) . '</button></p></form>';
		if ( $history ) {
			echo '<div id="nfields-options-history" class="nfields-options-history-mount" data-id="' . esc_attr( $id ) . '"></div>';
		}
		echo '</div>';
	}

	/**
	 * Whether this request is the form coming back after a save.
	 *
	 * @param string $slug Options page slug.
	 * @return bool
	 */
	public static function wasSaved( string $slug ): bool {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! isset( $_POST['nfields_options_nonce'] ) ) {
			return false;
		}
		return false !== wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['nfields_options_nonce'] ) ), 'nfields_options_saved_' . $slug );
	}
}

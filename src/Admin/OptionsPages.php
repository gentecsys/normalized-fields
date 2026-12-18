<?php
/**
 * Options page screens that carry the NF edit form.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Admin;

use NF\Acf\LocalRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an admin page for every options page that an active collection's location names, and mounts the edit form on
 * it. The form reads and saves through the `nf/v1/admin/objects/options` routes. The REST routes accept only the
 * slugs this class lists.
 */
final class OptionsPages {

	/**
	 * Menu slug prefix.
	 */
	public const PREFIX = 'nf-options-';

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry $registry Collection registry.
	 */
	public function __construct( private readonly LocalRegistry $registry ) {}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addPages' ) );
	}

	/**
	 * Options page slugs named by the location rules of active collections.
	 *
	 * @param LocalRegistry $registry Collection registry.
	 * @return string[] Slugs as sanitize_key() leaves them; `acf-options` is the default page.
	 */
	public static function slugs( LocalRegistry $registry ): array {
		$out = array();
		foreach ( $registry->groups() as $group ) {
			if ( isset( $group['active'] ) && ! $group['active'] ) {
				continue;
			}
			foreach ( (array) ( $group['location'] ?? array() ) as $rules ) {
				foreach ( (array) $rules as $rule ) {
					if ( ! is_array( $rule ) || 'options_page' !== ( $rule['param'] ?? '' ) || '==' !== ( $rule['operator'] ?? '==' ) ) {
						continue;
					}
					$slug = sanitize_key( (string) ( $rule['value'] ?? '' ) );
					if ( '' !== $slug ) {
						$out[ $slug ] = $slug;
					}
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Whether the slug (as the REST route gives it, `option` for the default page) is a known options page.
	 *
	 * @param LocalRegistry $registry Collection registry.
	 * @param string        $slug     Slug from the route.
	 * @return bool
	 */
	public static function isKnown( LocalRegistry $registry, string $slug ): bool {
		$slug = sanitize_key( $slug );
		return in_array( 'option' === $slug ? 'acf-options' : $slug, self::slugs( $registry ), true );
	}

	/**
	 * Add one admin page per options page slug.
	 *
	 * @return void
	 */
	public function addPages(): void {
		foreach ( self::slugs( $this->registry ) as $slug ) {
			$title = 'acf-options' === $slug ? __( 'Options', 'normalized-fields' ) : ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
			$hook  = add_menu_page(
				$title,
				$title,
				'manage_options',
				self::PREFIX . $slug,
				fn() => $this->render( $slug ),
				'dashicons-admin-settings',
				81
			);
			if ( is_string( $hook ) ) {
				add_action( 'admin_print_scripts-' . $hook, array( EditFormBox::class, 'enqueueAssets' ) );
			}
		}
	}

	/**
	 * Print the page: a titled mount per active collection that matches the options page.
	 *
	 * @param string $slug Options page slug.
	 * @return void
	 */
	private function render( string $slug ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$id = 'acf-options' === $slug ? 'option' : $slug;
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		if ( self::wasSaved( $slug ) ) {
			// The browser submits this form only after the fields were saved through the REST API.
			echo '<div id="nf-options-saved" class="notice notice-success is-dismissible" role="status"><p>' . esc_html__( 'Changes saved.', 'normalized-fields' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=' . self::PREFIX . $slug ) ) . '">';
		wp_nonce_field( 'nf_options_saved_' . $slug, 'nf_options_nonce' );
		foreach ( $this->registry->groups( array( 'options_page' => $slug ) ) as $group ) {
			if ( isset( $group['active'] ) && ! $group['active'] ) {
				continue;
			}
			printf(
				'<h2>%1$s</h2><div class="nf-edit-form-mount" data-type="options" data-id="%2$s" data-collection="%3$s" data-label="top" data-instructions="label"></div>',
				esc_html( (string) ( $group['title'] ?? '' ) ),
				esc_attr( $id ),
				esc_attr( (string) $group['key'] )
			);
		}
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'normalized-fields' ) . '</button></p></form></div>';
	}

	/**
	 * Whether this request is the form coming back after a save.
	 *
	 * @param string $slug Options page slug.
	 * @return bool
	 */
	public static function wasSaved( string $slug ): bool {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! isset( $_POST['nf_options_nonce'] ) ) {
			return false;
		}
		return false !== wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['nf_options_nonce'] ) ), 'nf_options_saved_' . $slug );
	}
}

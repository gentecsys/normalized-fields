<?php
/**
 * Admin shell: the top-level Normalized Fields menu and its React app.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the admin menu page and loads the built script on that page only.
 *
 * The page does no database work on load: the screens fetch their data through nfields/v1.
 */
final class AdminPage {

	public const SLUG       = 'nfields';
	public const CAPABILITY = 'manage_options';
	public const HANDLE     = 'nfields-admin';

	/**
	 * Menu icon: `admin/menu-icon.svg` (the repository logo drawn for the menu), base64-encoded so
	 * WordPress recolours it to the admin colour scheme. A test keeps it equal to the file.
	 */
	public const MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9Ii0zIC0zIDM2IDM2Ij48ZyBmaWxsPSJibGFjayI+PHJlY3QgeD0iMCIgeT0iMCIgd2lkdGg9IjYiIGhlaWdodD0iNiIgcng9IjEuMiIvPjxyZWN0IHg9IjI0IiB5PSIwIiB3aWR0aD0iNiIgaGVpZ2h0PSI2IiByeD0iMS4yIi8+PHJlY3QgeD0iMCIgeT0iOCIgd2lkdGg9IjYiIGhlaWdodD0iNiIgcng9IjEuMiIvPjxyZWN0IHg9IjgiIHk9IjgiIHdpZHRoPSI2IiBoZWlnaHQ9IjYiIHJ4PSIxLjIiLz48cmVjdCB4PSIyNCIgeT0iOCIgd2lkdGg9IjYiIGhlaWdodD0iNiIgcng9IjEuMiIvPjxyZWN0IHg9IjAiIHk9IjE2IiB3aWR0aD0iNiIgaGVpZ2h0PSI2IiByeD0iMS4yIi8+PHJlY3QgeD0iMTYiIHk9IjE2IiB3aWR0aD0iNiIgaGVpZ2h0PSI2IiByeD0iMS4yIi8+PHJlY3QgeD0iMjQiIHk9IjE2IiB3aWR0aD0iNiIgaGVpZ2h0PSI2IiByeD0iMS4yIi8+PHJlY3QgeD0iMCIgeT0iMjQiIHdpZHRoPSI2IiBoZWlnaHQ9IjYiIHJ4PSIxLjIiLz48cmVjdCB4PSIyNCIgeT0iMjQiIHdpZHRoPSI2IiBoZWlnaHQ9IjYiIHJ4PSIxLjIiLz48L2c+PGcgZmlsbD0iYmxhY2siIGZpbGwtb3BhY2l0eT0iMC4yMiI+PHJlY3QgeD0iOCIgeT0iMCIgd2lkdGg9IjYiIGhlaWdodD0iNiIgcng9IjEuMiIvPjxyZWN0IHg9IjE2IiB5PSIwIiB3aWR0aD0iNiIgaGVpZ2h0PSI2IiByeD0iMS4yIi8+PHJlY3QgeD0iMTYiIHk9IjgiIHdpZHRoPSI2IiBoZWlnaHQ9IjYiIHJ4PSIxLjIiLz48cmVjdCB4PSI4IiB5PSIxNiIgd2lkdGg9IjYiIGhlaWdodD0iNiIgcng9IjEuMiIvPjxyZWN0IHg9IjgiIHk9IjI0IiB3aWR0aD0iNiIgaGVpZ2h0PSI2IiByeD0iMS4yIi8+PHJlY3QgeD0iMTYiIHk9IjI0IiB3aWR0aD0iNiIgaGVpZ2h0PSI2IiByeD0iMS4yIi8+PC9nPjwvc3ZnPgo=';

	/**
	 * Constructor.
	 *
	 * @param \Closure|null                   $editable Returns whether collections can be created and edited here; null means they cannot.
	 * @param \NFields\Acf\LocalRegistry|null $registry Collection registry, for the options pages the rules name; null lists none.
	 */
	public function __construct( private readonly ?\Closure $editable = null, private readonly ?\NFields\Acf\LocalRegistry $registry = null ) {}

	/**
	 * Bridge mode: ACF or Secure Custom Fields is loaded, so NF runs beside it to port its fields
	 * (the same condition under which collections cannot be edited here).
	 *
	 * @return bool
	 */
	private function bridge(): bool {
		return null !== $this->editable && ! ( $this->editable )();
	}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the top-level menu entry.
	 *
	 * @return void
	 */
	public function addMenu(): void {
		add_menu_page(
			__( 'Normalized Fields', 'normalized-fields' ),
			/* translators: Short plugin name for the admin menu. */
			__( 'N Fields', 'normalized-fields' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' ),
			self::MENU_ICON,
			80.5
		);
	}

	/**
	 * Print the heading with the logo (`admin/logo.svg`, a copy of `.github/logo.svg`) and the mount point for the app.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$logo  = plugins_url( 'admin/logo.svg', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		$badge = $this->bridge()
			? ' <span class="nfields-mode-badge">' . esc_html__( 'Bridge mode', 'normalized-fields' ) . '</span>'
			: '';
		// One header bar: logo and title, then the section nav the script mounts in #nfields-admin-nav.
		// WordPress places admin notices after .wp-header-end, so they show below the bar.
		echo '<div class="wrap nfields-wrap"><div class="nfields-header"><h1 class="nfields-admin-heading">'
			. '<img class="nfields-admin-heading__logo" src="' . esc_url( $logo ) . '" width="32" height="32" alt="" />'
			. esc_html__( 'Normalized Fields', 'normalized-fields' )
			. $badge // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			. '</h1><div id="nfields-admin-nav" class="nfields-header__nav"></div></div>'
			. '<hr class="wp-header-end" /><div id="nfields-admin-root"></div></div>';
	}

	/**
	 * Load the built script and styles on the NF page.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue( string $hook ): void {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		$dir       = dirname( __DIR__, 2 ) . '/admin/build/';
		$assetFile = $dir . 'index.asset.php';
		if ( ! is_readable( $assetFile ) ) {
			add_action( 'admin_notices', array( $this, 'missingBuildNotice' ) );
			return;
		}
		$asset = require $assetFile;
		$url   = plugins_url( 'admin/build/', dirname( __DIR__, 2 ) . '/normalized-fields.php' );
		wp_enqueue_script( self::HANDLE, $url . 'index.js', $asset['dependencies'], (string) $asset['version'], true );
		wp_add_inline_script(
			self::HANDLE,
			'window.nfieldsAdmin = ' . wp_json_encode(
				array(
					'collectionsEditable' => null !== $this->editable && (bool) ( $this->editable )(),
					'bridge'              => $this->bridge(),
					'definitionsLocked'   => ( new \NFields\Definitions\ProductionLock() )->locked(),
					'site'                => $this->siteChoices(),
					'adminMenus'          => self::adminMenus(),
					'ai'                  => current_user_can( \NFields\Rest\AdminCollectionsController::CAPABILITY ) ? array(
						'enabled' => ( new \NFields\Ai\AiSettings() )->enabled(),
						'client'  => \NFields\Ai\CoreModel::connected(),
					) : null,
					'contentFull'         => \NFields\Plugin::standalone() && current_user_can( \NFields\Rest\AdminCollectionsController::CAPABILITY ) && ( ! is_multisite() || current_user_can( 'manage_network_options' ) ),
					'contentExportAll'    => ! is_multisite() || current_user_can( 'manage_network_options' ),
					'contentExportUrl'    => current_user_can( \NFields\Rest\AdminCollectionsController::CAPABILITY ) ? ContentDownload::url() : '',
				)
			) . ';',
			'before'
		);
		wp_set_script_translations( self::HANDLE, 'normalized-fields' );
		if ( is_readable( $dir . 'style-index.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'style-index.css', array( 'wp-components' ), (string) $asset['version'] );
		}
	}

	/**
	 * Top level admin menus an options page can sit under, plugins' menus included. Options pages are left out: the
	 * Options pages screen reads those from its route.
	 *
	 * @return array<int,array{value:string,label:string}>
	 */
	public static function adminMenus(): array {
		global $menu;
		$out = array();
		foreach ( is_array( $menu ) ? $menu : array() as $item ) {
			$slug = (string) ( $item[2] ?? '' );
			// Counters such as the number of updates are in a span after the name.
			$label = trim( wp_strip_all_tags( (string) preg_replace( '/<span.*$/s', '', (string) ( $item[0] ?? '' ) ) ) );
			if ( '' === $label || str_starts_with( $slug, OptionsPages::PREFIX ) || ! preg_match( OptionsPageRegistry::PARENT_PATTERN, $slug ) ) {
				continue;
			}
			$out[] = array(
				'value' => $slug,
				'label' => html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ),
			);
		}
		return $out;
	}

	/**
	 * Post types, taxonomies and roles of this site, as suggestions for the builder's settings, and the registered
	 * Series row sorters (name => label).
	 *
	 * @return array<string, array<int|string, mixed>>
	 */
	private function siteChoices(): array {
		$out = array(
			'postTypes'    => array(),
			'taxonomies'   => array(),
			'roles'        => array(),
			'templates'    => array(),
			'statuses'     => array(),
			'comments'     => array(
				array(
					'value' => 'comment',
					'label' => __( 'Comment', 'normalized-fields' ),
				),
			),
			'userForms'    => array(
				array(
					'value' => 'all',
					'label' => __( 'All user forms', 'normalized-fields' ),
				),
				array(
					'value' => 'edit',
					'label' => __( 'Edit user', 'normalized-fields' ),
				),
				array(
					'value' => 'add',
					'label' => __( 'Add new user', 'normalized-fields' ),
				),
				array(
					'value' => 'register',
					'label' => __( 'Register form (shown to visitors; only collections with this rule appear there)', 'normalized-fields' ),
				),
			),
			'menus'        => array(),
			'optionsPages' => OptionsPages::ruleChoices( $this->registry ?? new \NFields\Acf\LocalRegistry() ),
		);
		foreach ( wp_get_nav_menus() as $menu ) {
			$out['menus'][] = array(
				'value' => (string) $menu->term_id,
				'label' => (string) $menu->name,
			);
		}
		foreach ( get_registered_nav_menus() as $slug => $name ) {
			$out['menus'][] = array(
				'value' => 'location/' . $slug,
				'label' => sprintf(
					/* translators: %s: theme menu location name. */
					__( 'Location: %s', 'normalized-fields' ),
					(string) $name
				),
			);
		}
		foreach ( wp_get_theme()->get_page_templates() as $file => $name ) {
			$out['templates'][] = array(
				'value' => (string) $file,
				'label' => (string) $name,
			);
		}
		foreach ( get_post_stati( array( 'show_in_admin_status_list' => true ), 'objects' ) as $slug => $status ) {
			$out['statuses'][] = array(
				'value' => (string) $slug,
				'label' => (string) $status->label,
			);
		}
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $slug => $type ) {
			$out['postTypes'][] = array(
				'value' => (string) $slug,
				'label' => (string) $type->labels->singular_name,
			);
		}
		foreach ( get_taxonomies( array( 'show_ui' => true ), 'objects' ) as $slug => $tax ) {
			$out['taxonomies'][] = array(
				'value' => (string) $slug,
				'label' => (string) $tax->labels->singular_name,
			);
		}
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$out['roles'][] = array(
				'value' => (string) $slug,
				'label' => translate_user_role( (string) $name ),
			);
		}
		$out['sorters']     = \NFields\Plugin::sorter()->sorters();
		$out['dateFormats'] = ( new \NFields\Core\PluginSettings() )->effective();
		return $out;
	}

	/**
	 * Tell an administrator the JavaScript build is missing.
	 *
	 * @return void
	 */
	public function missingBuildNotice(): void {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The Normalized Fields admin script is not built. Run npm run build in the plugin folder.', 'normalized-fields' ) . '</p></div>';
	}
}

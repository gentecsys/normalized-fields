<?php
/**
 * Browser tests only: a theme menu location, so Appearance > Menus is available with a block theme.
 *
 * @package NF
 */

add_action(
	'init',
	static function (): void {
		register_nav_menus( array( 'nf_e2e' => 'E2E location' ) );
	}
);

add_action(
	'admin_menu',
	static function (): void {
		add_menu_page( 'E2E plugin menu', 'E2E plugin menu', 'manage_options', 'nf-e2e-plugin', '__return_empty_string' );
	}
);

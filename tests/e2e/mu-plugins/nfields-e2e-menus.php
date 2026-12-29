<?php
/**
 * Browser tests only: a theme menu location, so Appearance > Menus is available with a block theme.
 *
 * @package NF
 */

add_action(
	'init',
	static function (): void {
		register_nav_menus( array( 'nfields_e2e' => 'E2E location' ) );
	}
);

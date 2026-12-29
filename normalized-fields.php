<?php
/**
 * Plugin Name:       Normalized Fields
 * Plugin URI:        https://normalized-fields.com
 * Description:       ACF-compatible custom fields stored in typed, pivot and lookup tables instead of wp_postmeta.
 * Version:           1.0.0
 * Requires at least: 7.0
 * Requires PHP:      8.2
 * Author:            gentecsys
 * Author URI:        https://github.com/gentecsys
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       normalized-fields
 *
 * @package NF
 */

defined( 'ABSPATH' ) || exit;

define( 'NF_VERSION', '1.0.0' );
define( 'NF_MIN_WP', '7.0' );
define( 'NF_MIN_PHP', '8.2' );
define( 'NF_FILE', __FILE__ );
define( 'NF_PATH', plugin_dir_path( __FILE__ ) );
define( 'NF_URL', plugin_dir_url( __FILE__ ) );

// Requirements is kept free of newer PHP syntax so it loads on old PHP and can report the problem.
require_once NF_PATH . 'src/Core/Requirements.php';

// Registered before any early return so activation still refuses unsupported environments.
register_activation_hook( __FILE__, array( 'NF\Core\Requirements', 'activate' ) );

if ( ! NF\Core\Requirements::met() ) {
	add_action( 'admin_notices', array( 'NF\Core\Requirements', 'notice' ) );
	return;
}

// A release zip brings its own vendor/; installed with Composer, the site's autoloader has the classes.
if ( is_readable( NF_PATH . 'vendor/autoload.php' ) ) {
	define( 'NF_AUTOLOAD', NF_PATH . 'vendor/autoload.php' );
} elseif ( ! class_exists( 'NF\Plugin' ) ) {
	add_action( 'admin_notices', array( 'NF\Core\Requirements', 'autoload_notice' ) );
	return;
}

// Anonymous query guard: plain PHP, runs before Composer so a refused request costs almost nothing.
require_once NF_PATH . 'src/Rest/Guard.php';
NF\Rest\Guard::early();

if ( defined( 'NF_AUTOLOAD' ) ) {
	require_once NF_AUTOLOAD;
}

register_deactivation_hook( __FILE__, array( 'NF\Install\Activator', 'deactivate' ) );

// D-07: NF loads first and serves the ACF API to plugins included after it when ACF is not active.
NF\Core\EarlyShim::register();
NF\Core\EarlyShim::load();

NF\Plugin::boot();

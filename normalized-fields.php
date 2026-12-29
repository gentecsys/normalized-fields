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

define( 'NFIELDS_VERSION', '1.0.0' );
define( 'NFIELDS_MIN_WP', '7.0' );
define( 'NFIELDS_MIN_PHP', '8.2' );
define( 'NFIELDS_FILE', __FILE__ );
define( 'NFIELDS_PATH', plugin_dir_path( __FILE__ ) );
define( 'NFIELDS_URL', plugin_dir_url( __FILE__ ) );

// Settings a site made for a release candidate in wp-config.php keep working (PgsqlConfig reads the PostgreSQL ones).
foreach ( array( 'EARLY_SHIM', 'WRITES_PAUSED', 'TRUSTED_PROXIES', 'TRUSTED_IP_HEADER', 'REST_ANONYMOUS_MODE', 'REST_MAX_URL_LENGTH' ) as $nfields_name ) {
	if ( defined( 'NF_' . $nfields_name ) && ! defined( 'NFIELDS_' . $nfields_name ) ) {
		define( 'NFIELDS_' . $nfields_name, constant( 'NF_' . $nfields_name ) );
	}
}
unset( $nfields_name );

// Requirements is kept free of newer PHP syntax so it loads on old PHP and can report the problem.
require_once NFIELDS_PATH . 'src/Core/Requirements.php';

// Registered before any early return so activation still refuses unsupported environments.
register_activation_hook( __FILE__, array( 'NFields\Core\Requirements', 'activate' ) );

if ( ! NFields\Core\Requirements::met() ) {
	add_action( 'admin_notices', array( 'NFields\Core\Requirements', 'notice' ) );
	return;
}

// A release zip brings its own vendor/; installed with Composer, the site's autoloader has the classes.
if ( is_readable( NFIELDS_PATH . 'vendor/autoload.php' ) ) {
	define( 'NFIELDS_AUTOLOAD', NFIELDS_PATH . 'vendor/autoload.php' );
} elseif ( ! class_exists( 'NFields\Plugin' ) ) {
	add_action( 'admin_notices', array( 'NFields\Core\Requirements', 'autoload_notice' ) );
	return;
}

// Anonymous query guard: plain PHP, runs before Composer so a refused request costs almost nothing.
require_once NFIELDS_PATH . 'src/Rest/Guard.php';
NFields\Rest\Guard::early();

if ( defined( 'NFIELDS_AUTOLOAD' ) ) {
	require_once NFIELDS_AUTOLOAD;
}

register_deactivation_hook( __FILE__, array( 'NFields\Install\Activator', 'deactivate' ) );

// D-07: NF loads first and serves the ACF API to plugins included after it when ACF is not active.
NFields\Core\EarlyShim::register();
NFields\Core\EarlyShim::load();

NFields\Plugin::boot();

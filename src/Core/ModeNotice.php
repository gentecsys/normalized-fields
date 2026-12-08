<?php
/**
 * Admin notice and WP-CLI command for the site mode.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Core;

use NF\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Tells an administrator when the stored site mode no longer matches the site, and re-detects it on request.
 *
 * The notice reads the stored mode and one constant: no query on a page load. Detection runs only from
 * `wp nf mode refresh` (trusted context) or the plugin's activation and upgrade.
 */
final class ModeNotice {

	/**
	 * Add the admin notice and `wp nf mode refresh`.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'notice' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\\WP_CLI' ) ) {
			\WP_CLI::add_command( 'nf mode refresh', array( $this, 'cliRefresh' ) );
		}
	}

	/**
	 * Message for a stored mode and ACF state, or '' when there is nothing to say.
	 *
	 * @param SiteMode|null $stored    Stored mode.
	 * @param bool          $acfActive Whether ACF or SCF is active now.
	 * @return string
	 */
	public static function message( ?SiteMode $stored, bool $acfActive ): string {
		if ( SiteMode::AcfDataOnly === $stored && ! $acfActive ) {
			return __( 'This site has ACF field definitions, but ACF is not active. NF owns no fields yet, so field values are not read from NF. Reactivate ACF or Secure Custom Fields, then run wp nf port scan to move the data into NF.', 'normalized-fields' );
		}
		if ( SiteMode::Bridge === $stored && ! $acfActive ) {
			return __( 'ACF was deactivated since NF last checked this site. Fields moved to NF keep working only when NF owns them. Run wp nf mode refresh to re-detect the site mode.', 'normalized-fields' );
		}
		if ( ( SiteMode::Native === $stored || SiteMode::AcfDataOnly === $stored ) && $acfActive ) {
			return __( 'ACF was activated since NF last checked this site. Run wp nf mode refresh to re-detect the site mode.', 'normalized-fields' );
		}
		return '';
	}

	/**
	 * Print the notice for administrators.
	 *
	 * @return void
	 */
	public function notice(): void {
		if ( ! current_user_can( Upgrader::CAPABILITY ) ) {
			return;
		}
		$text = self::message( ( new Ownership() )->mode(), defined( 'ACF_VERSION' ) );
		if ( '' !== $text ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Detect the site mode again and store it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nf mode refresh
	 *
	 * @return void
	 */
	public function cliRefresh(): void {
		if ( ! Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF schema is behind. Run wp nf upgrade first.' );
		}
		$mode = Ownership::refresh();
		\WP_CLI::success( sprintf( 'Site mode: %s.', $mode->value ) );
	}
}

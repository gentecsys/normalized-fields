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
	 * Add the admin notice, `wp nf mode` and `wp nf stage`.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'notice' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\\WP_CLI' ) ) {
			\WP_CLI::add_command( 'nf mode', ModeCommand::class );
			\WP_CLI::add_command( 'nf stage', StageCommand::class );
			\WP_CLI::add_command( 'nf meta-backup', \NF\Migration\MetaBackupCommand::class );
			\WP_CLI::add_command( 'nf schema', \NF\SchemaIO\SchemaCommand::class );
			\WP_CLI::add_command( 'nf content', \NF\Migration\ContentCommand::class );
		}
	}

	/**
	 * Message for a stored mode and ACF state, or '' when there is nothing to say.
	 *
	 * @param SiteMode|null $stored    Stored mode.
	 * @param bool          $acfActive Whether ACF or SCF is active now.
	 * @param bool          $owned     Whether NF owns any collection (bridge sites).
	 * @return string
	 */
	public static function message( ?SiteMode $stored, bool $acfActive, bool $owned = false ): string {
		if ( SiteMode::AcfDataOnly === $stored && ! $acfActive ) {
			return __( 'This site has ACF field definitions, but ACF is not active. NF owns no fields yet, so field values are not read from NF. Reactivate ACF or Secure Custom Fields, then run wp nf port scan to move the data into NF. To register the field definitions without ACF, run wp nf port definitions.', 'normalized-fields' );
		}
		if ( SiteMode::Bridge === $stored && ! $acfActive && ! $owned ) {
			// With collections NF owns, ACF switched off is the expected last step of a migration.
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
		$owner = new Ownership();
		$text  = self::message( $owner->mode(), defined( 'ACF_VERSION' ), $owner->anyOwned() );
		if ( '' !== $text ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $text ) . '</p></div>';
		}
	}
}

<?php
/**
 * Admin notice while definitions come from the last-good copy.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

defined( 'ABSPATH' ) || exit;

/**
 * Tells administrators that the backend cannot be reached and definitions cannot be edited.
 */
final class DefinitionsNotice {

	/**
	 * Hook the notice.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Print the notice when the reader fell back to the copy or has nothing.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state = DefinitionReader::state();
		if ( DefinitionReader::STATE_OK === $state ) {
			return;
		}
		$text = DefinitionReader::STATE_SNAPSHOT === $state
			? __( 'Normalized Fields cannot reach its database. Post types, taxonomies, options pages and collections come from the last saved copy, and they cannot be edited until the connection is back.', 'normalized-fields' )
			: __( 'Normalized Fields cannot reach its database and has no saved copy of its definitions, so it registers no post types, taxonomies, options pages or collections.', 'normalized-fields' );
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $text ) );
	}
}

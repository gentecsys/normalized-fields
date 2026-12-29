<?php
/**
 * WP-CLI: wp nfields mode.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Core;

use NFields\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Site mode commands.
 */
final class ModeCommand {

	/**
	 * Detect the site mode again and store it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields mode refresh
	 *
	 * @return void
	 */
	public function refresh(): void {
		if ( ! Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF schema is behind. Run wp nfields upgrade first.' );
		}
		$mode = Ownership::refresh();
		\WP_CLI::success( sprintf( 'Site mode: %s.', $mode->value ) );
	}
}

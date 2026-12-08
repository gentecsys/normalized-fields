<?php
/**
 * WP-CLI: wp nf mode.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Core;

use NF\Install\Upgrader;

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
	 *     wp nf mode refresh
	 *
	 * @return void
	 */
	public function refresh(): void {
		if ( ! Upgrader::isCurrent() ) {
			\WP_CLI::error( 'The NF schema is behind. Run wp nf upgrade first.' );
		}
		$mode = Ownership::refresh();
		\WP_CLI::success( sprintf( 'Site mode: %s.', $mode->value ) );
	}
}

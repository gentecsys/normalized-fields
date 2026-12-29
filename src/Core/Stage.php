<?php
/**
 * Per-collection migration stage.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Stage of a collection on a site with ACF active (modes ordered by progress).
 */
enum Stage: string {

	case Shadow     = 'shadow';
	case Verify     = 'verify';
	case ReadNf     = 'read-nf';
	case Standalone = 'standalone';

	/**
	 * Whether NF owns the values of a collection at this stage (reads, queries and counts come from NF).
	 *
	 * @return bool
	 */
	public function ownsValues(): bool {
		return self::ReadNf === $this || self::Standalone === $this; // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Enum method.
	}
}

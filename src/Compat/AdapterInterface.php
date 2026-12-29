<?php
/**
 * Contract for a third-party plugin adapter.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * One adapter covers one target plugin (or a small family of them).
 *
 * Adapters ship in NF core and switch on only when the target plugin is active.
 */
interface AdapterInterface {

	/**
	 * Stable identifier, e.g. `seo-analysis`.
	 */
	public function id(): string;

	/**
	 * Whether the plugin this adapter serves is active on this request.
	 */
	public function targetActive(): bool;

	/**
	 * Add the adapter's hooks. Called only when the target is active and the adapter is enabled.
	 */
	public function register(): void;
}

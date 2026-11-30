<?php
/**
 * Minimal Timber 2 stub for PHPStan.
 *
 * @package NF
 */

// phpcs:disable

namespace Timber\Integrations;

interface IntegrationInterface {
	public function should_init(): bool;
	public function init(): void;
}

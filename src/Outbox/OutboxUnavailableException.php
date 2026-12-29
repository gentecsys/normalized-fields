<?php
/**
 * A write had to wait in the outbox, and the outbox could not take it.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Outbox;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown instead of dropping a write or running it ahead of an older queued write of the same object.
 */
final class OutboxUnavailableException extends \RuntimeException {
}

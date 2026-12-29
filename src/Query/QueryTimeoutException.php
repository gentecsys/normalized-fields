<?php
/**
 * Raised when a cold query hits the statement timeout (WP 3.9e2).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Query;

defined( 'ABSPATH' ) || exit;

/**
 * The database cancelled the statement because it ran past the cold-work timeout.
 */
final class QueryTimeoutException extends \RuntimeException {}

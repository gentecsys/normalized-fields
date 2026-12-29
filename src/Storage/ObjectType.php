<?php
/**
 * Object types.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * What a value belongs to (nfields_*.object_type).
 */
enum ObjectType: int {
	case Post    = 1;
	case Term    = 2;
	case User    = 3;
	case Comment = 4;
	case Option  = 5;
}

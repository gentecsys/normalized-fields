<?php
/**
 * Kinds of definition kept in the definitions table.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

defined( 'ABSPATH' ) || exit;

/**
 * The closed set of things NF stores as a definition.
 */
enum DefinitionKind: string {

	case Collection  = 'collection';
	case PostType    = 'post_type';
	case Taxonomy    = 'taxonomy';
	case OptionsPage = 'options_page';
}

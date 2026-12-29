<?php
/**
 * Site mode: which of the three site scenarios NF runs in.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Detected on activation and on each schema upgrade, then stored in the `nfields_site_mode` option.
 */
enum SiteMode: string {

	/** No ACF/SCF active and no ACF data: NF owns every field. */
	case Native = 'native';

	/** ACF/SCF active: each collection has a stage; NF owns it from "read NF". */
	case Bridge = 'bridge';

	/** ACF data present but ACF inactive: never native; NF owns nothing until a port or reactivation. */
	case AcfDataOnly = 'acf-data-only';
}

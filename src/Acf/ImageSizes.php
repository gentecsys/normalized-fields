<?php
/**
 * Image size labels for `acf_get_image_sizes()`.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

/**
 * Registered image sizes keyed by name, labelled for a select.
 */
final class ImageSizes {

	/**
	 * Size names and labels: the three core sizes first, then every other registered size, then 'full'.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		$sizes = array(
			'thumbnail' => __( 'Thumbnail', 'normalized-fields' ),
			'medium'    => __( 'Medium', 'normalized-fields' ),
			'large'     => __( 'Large', 'normalized-fields' ),
		);
		foreach ( get_intermediate_image_sizes() as $size ) {
			if ( ! isset( $sizes[ $size ] ) ) {
				$sizes[ $size ] = ucwords( str_replace( array( '-', '_' ), ' ', $size ) );
			}
		}
		$sizes['full'] = __( 'Full Size', 'normalized-fields' );
		/**
		 * Filter the image sizes.
		 *
		 * @param array<string,string> $sizes Names and labels.
		 */
		return (array) apply_filters( 'acf/get_image_sizes', $sizes ); // phpcs:ignore WordPress.NamingConventions.ValidHookName
	}
}

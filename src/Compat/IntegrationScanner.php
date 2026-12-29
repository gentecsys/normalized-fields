<?php
/**
 * Scanner report for known integrations.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the active plugins into the cover each one needs and a suggested configuration. Pure: it changes nothing.
 */
final class IntegrationScanner {

	/**
	 * Build the report.
	 *
	 * @param string[] $activePlugins Plugin files as stored in `active_plugins`.
	 * @param string[] $adapterIds    Ids of the adapters NF ships.
	 * @param string[] $disabled      Adapter ids the admin switched off.
	 * @param string[] $sqlFieldKeys  Keys of fields that code reads with raw SQL and that are not yet decided.
	 * @return array{plugins:array<int,array<string,mixed>>,suggested:array{shim:bool,adapters_enable:string[],mirror_fields:string[],unsupported:string[]}}
	 */
	public static function report( array $activePlugins, array $adapterIds, array $disabled, array $sqlFieldKeys = array() ): array {
		$plugins     = array();
		$shim        = false;
		$enable      = array();
		$unsupported = array();
		foreach ( KnownIntegrations::detect( $activePlugins ) as $key => $entry ) {
			$adapter   = $entry['adapter'];
			$available = '' !== $adapter && in_array( $adapter, $adapterIds, true );
			$enabled   = $available && ! in_array( $adapter, $disabled, true );
			if ( in_array( 'shim', $entry['cover'], true ) ) {
				$shim = true;
			}
			if ( $available && ! $enabled ) {
				$enable[ $adapter ] = $adapter;
			}
			if ( in_array( 'adapter', $entry['cover'], true ) && ! $available ) {
				$unsupported[] = $key;
			}
			$plugins[] = array(
				'key'       => $key,
				'label'     => $entry['label'],
				'area'      => $entry['area'],
				'cover'     => $entry['cover'],
				'adapter'   => $adapter,
				'available' => $available,
				'enabled'   => $enabled,
			);
		}
		return array(
			'plugins'   => $plugins,
			'suggested' => array(
				'shim'            => $shim,
				'adapters_enable' => array_values( $enable ),
				'mirror_fields'   => array_values( array_unique( array_map( 'strval', $sqlFieldKeys ) ) ),
				'unsupported'     => $unsupported,
			),
		);
	}

	/**
	 * The disabled-adapters list after the admin approves the suggestion.
	 *
	 * @param string[] $disabled Current list.
	 * @param string[] $enable   Adapter ids to switch on.
	 * @return string[]
	 */
	public static function approve( array $disabled, array $enable ): array {
		return array_values( array_diff( $disabled, $enable ) );
	}
}

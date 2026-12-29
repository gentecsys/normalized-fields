<?php
/**
 * Results of the compatibility run, per plugin, version and scenario.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Compat;

use InvalidArgumentException;

/**
 * Collects results, refuses invalid ones and renders the Markdown table.
 */
final class ResultTable {

	public const PASS         = 'pass';
	public const PASS_SETTING = 'pass-with-setting';
	public const UNSUPPORTED  = 'unsupported';

	/**
	 * Rows keyed by plugin id, version and scenario.
	 *
	 * @var array<string, array{plugin: string, version: string, scenario: string, status: string, note: string}>
	 */
	private array $rows = array();

	/**
	 * Add one result.
	 *
	 * @param string $plugin   Plugin id from the manifest.
	 * @param string $version  Plugin version tested.
	 * @param string $scenario One of PluginManifest::SCENARIOS.
	 * @param string $status   pass, pass-with-setting or unsupported.
	 * @param string $note     Setting used, or the reason when unsupported.
	 * @param bool   $ci       True when recorded by a CI run (premium plugins are refused).
	 * @throws InvalidArgumentException On any invalid field.
	 */
	public function add( string $plugin, string $version, string $scenario, string $status, string $note = '', bool $ci = false ): void {
		if ( ! array_key_exists( $plugin, PluginManifest::plugins() ) ) {
			throw new InvalidArgumentException( 'Unknown plugin: ' . $plugin );
		}
		if ( $ci && ! PluginManifest::isFree( $plugin ) ) {
			throw new InvalidArgumentException( 'Premium plugin cannot run in CI: ' . $plugin );
		}
		if ( ! in_array( $scenario, PluginManifest::SCENARIOS, true ) ) {
			throw new InvalidArgumentException( 'Unknown scenario: ' . $scenario );
		}
		if ( ! in_array( $status, array( self::PASS, self::PASS_SETTING, self::UNSUPPORTED ), true ) ) {
			throw new InvalidArgumentException( 'Unknown status: ' . $status );
		}
		if ( '' === trim( $version ) ) {
			throw new InvalidArgumentException( 'A version is required.' );
		}
		if ( '' === trim( $note ) && self::PASS !== $status ) {
			throw new InvalidArgumentException( 'A note (setting or reason) is required for ' . $status );
		}
		$this->rows[ $plugin . '|' . $version . '|' . $scenario ] = compact( 'plugin', 'version', 'scenario', 'status', 'note' );
	}

	/**
	 * Free plugins of the manifest with no result for some scenario.
	 *
	 * @return string[] Entries like "relevanssi:nfields-only".
	 */
	public function missingFree(): array {
		$have = array();
		foreach ( $this->rows as $row ) {
			$have[ $row['plugin'] . ':' . $row['scenario'] ] = true;
		}
		$missing = array();
		foreach ( PluginManifest::freeIds() as $id ) {
			foreach ( PluginManifest::SCENARIOS as $scenario ) {
				if ( ! isset( $have[ $id . ':' . $scenario ] ) ) {
					$missing[] = $id . ':' . $scenario;
				}
			}
		}
		return $missing;
	}

	/**
	 * Premium plugins of the manifest with no result for some scenario (filled in by hand on a local site).
	 *
	 * @return string[] Entries like "facetwp:nfields-only".
	 */
	public function missingPremium(): array {
		$have = array();
		foreach ( $this->rows as $row ) {
			$have[ $row['plugin'] . ':' . $row['scenario'] ] = true;
		}
		$missing = array();
		foreach ( PluginManifest::premiumIds() as $id ) {
			foreach ( PluginManifest::SCENARIOS as $scenario ) {
				if ( ! isset( $have[ $id . ':' . $scenario ] ) ) {
					$missing[] = $id . ':' . $scenario;
				}
			}
		}
		return $missing;
	}

	/**
	 * Markdown table, sorted by plugin, version and scenario.
	 */
	public function toMarkdown(): string {
		$rows = $this->rows;
		ksort( $rows );
		$plugins = PluginManifest::plugins();
		$out     = "| Plugin | Version | Scenario | Result | Note |\n| --- | --- | --- | --- | --- |\n";
		foreach ( $rows as $row ) {
			$out .= sprintf(
				"| %s | %s | %s | %s | %s |\n",
				$plugins[ $row['plugin'] ]['name'],
				$row['version'],
				$row['scenario'],
				$row['status'],
				str_replace( '|', '\\|', $row['note'] )
			);
		}
		return $out;
	}
}

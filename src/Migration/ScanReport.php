<?php
/**
 * The dry-run report of what a port would copy (shared by WP-CLI and REST).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the scan report from ACF's registered field groups.
 */
final class ScanReport {

	/**
	 * Constructor.
	 *
	 * @param AcfSource $source     ACF field group source.
	 * @param bool|null $standalone Whether NF serves the ACF API itself; null to ask the plugin.
	 */
	public function __construct( private readonly AcfSource $source = new AcfSource(), private readonly ?bool $standalone = null ) {}

	/**
	 * Whether ACF (or Secure Custom Fields) is active. NF's own ACF functions do not count: without ACF, a port would
	 * read from NF, and a verify would compare NF with itself.
	 *
	 * @return bool
	 */
	public function available(): bool {
		return ! ( $this->standalone ?? Plugin::standalone() ) && $this->source->available();
	}

	/**
	 * Whether a field group can be ported.
	 *
	 * @param string $group Field group key, or GroupPortJob::ALL for any.
	 * @return bool
	 */
	public function portable( string $group ): bool {
		return array() !== $this->source->portableFields( $this->source->only( $group ) );
	}

	/**
	 * Build the report.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$groups                   = $this->source->groups();
		$report                   = ( new Scanner() )->scan( $groups );
		$offtype                  = new OffTypeScanner();
		$report['offtype']        = $offtype->scan( $groups );
		$report['offtype_fields'] = $offtype->registered();
		return $report;
	}
}

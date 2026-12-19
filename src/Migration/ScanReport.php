<?php
/**
 * The dry-run report of what a port would copy (shared by WP-CLI and REST).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the scan report from ACF's registered field groups.
 */
final class ScanReport {

	/**
	 * Constructor.
	 *
	 * @param AcfSource $source ACF field group source.
	 */
	public function __construct( private readonly AcfSource $source = new AcfSource() ) {}

	/**
	 * Whether ACF (or Secure Custom Fields) is active.
	 *
	 * @return bool
	 */
	public function available(): bool {
		return $this->source->available();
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

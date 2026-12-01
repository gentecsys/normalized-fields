<?php
/**
 * Location of the trace file that passes recorded ACF results to the standalone run.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NF\Tests\Differential;

final class TraceFile {

	/** Default trace location; override with NF_DIFF_TRACE. */
	public static function path( string $kind = '' ): string {
		$env = getenv( 'NF_DIFF_TRACE' );
		$env = $env && '' !== $kind ? $env . '.' . $kind : $env;
		return $env ? $env : rtrim( sys_get_temp_dir(), '/\\' ) . '/nf-diff-trace' . ( '' !== $kind ? '-' . $kind : '' ) . '.ser';
	}
}

<?php
/**
 * Location of the trace file that passes recorded ACF results to the standalone run.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

final class TraceFile {

	/** Default trace location; override with NFIELDS_DIFF_TRACE. */
	public static function path( string $kind = '' ): string {
		$env = getenv( 'NFIELDS_DIFF_TRACE' );
		$env = $env && '' !== $kind ? $env . '.' . $kind : $env;
		return $env ? $env : rtrim( sys_get_temp_dir(), '/\\' ) . '/nfields-diff-trace' . ( '' !== $kind ? '-' . $kind : '' ) . '.ser';
	}
}

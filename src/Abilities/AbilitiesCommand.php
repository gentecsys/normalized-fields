<?php
/**
 * `wp nfields abilities guide`: print or write the AI agent guide.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Abilities;

use NFields\Rest\AdminAgentGuideController;

/**
 * WP-CLI command for the agent guide.
 */
final class AbilitiesCommand {

	/**
	 * Constructor.
	 *
	 * @param AdminAgentGuideController $guide Guide builder.
	 */
	public function __construct( private readonly AdminAgentGuideController $guide ) {}

	/**
	 * Prints the Markdown guide for AI agents.
	 *
	 * ## OPTIONS
	 *
	 * [--site]
	 * : Add this site's URL, AI settings and post types.
	 *
	 * [--collections]
	 * : With --site, also list collection and field names.
	 *
	 * [--output=<file>]
	 * : Write to a file instead of printing.
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string,string> $assoc Options.
	 * @return void
	 */
	public function guide( array $args, array $assoc ): void {
		$site        = self::flag( $assoc, 'site' );
		$collections = $site && self::flag( $assoc, 'collections' );
		$switched    = function_exists( 'switch_to_locale' ) && switch_to_locale( 'en_US' );
		$markdown    = $this->guide->markdown( $site, (bool) $collections );
		if ( $switched ) {
			restore_previous_locale();
		}
		if ( isset( $assoc['output'] ) && '' !== $assoc['output'] ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === file_put_contents( $assoc['output'], $markdown ) ) {
				\WP_CLI::error( 'Could not write the file.' );
			}
			\WP_CLI::success( 'Guide written.' );
			return;
		}
		\WP_CLI::line( rtrim( $markdown ) );
	}

	/**
	 * Whether a boolean flag is on; `--flag=false` is off.
	 *
	 * @param array<string,mixed> $assoc Options.
	 * @param string              $name  Flag name.
	 * @return bool
	 */
	private static function flag( array $assoc, string $name ): bool {
		return isset( $assoc[ $name ] ) && ! in_array( $assoc[ $name ], array( false, 'false', '0', 0 ), true );
	}
}

<?php
/**
 * `wp nf abilities guide`: print or write the AI agent guide.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Abilities;

use NF\Rest\AdminAgentGuideController;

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
		$site     = isset( $assoc['site'] );
		$markdown = $this->guide->markdown( $site, $site && isset( $assoc['collections'] ) );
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
}

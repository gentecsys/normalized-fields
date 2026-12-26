<?php
/**
 * Recording WP_CLI double for the command tests.
 *
 * @package NF
 */

if ( ! class_exists( 'WP_CLI' ) ) {
	/**
	 * Recording WP_CLI double (WP-CLI is not loaded in the PHPUnit run).
	 */
	class WP_CLI { // phpcs:ignore Generic.Classes.OpeningBraceSameLine,PEAR.NamingConventions.ValidClassName,Squiz.Commenting
		/**
		 * Logged lines.
		 *
		 * @var string[]
		 */
		public static array $lines = array();

		/**
		 * Log.
		 *
		 * @param string $m Message.
		 */
		public static function log( $m ): void {
			self::$lines[] = (string) $m;
		}

		/**
		 * Plain line.
		 *
		 * @param string $m Message.
		 */
		public static function line( $m = '' ): void {
			self::$lines[] = (string) $m;
		}

		/**
		 * Success line.
		 *
		 * @param string $m Message.
		 */
		public static function success( $m ): void {
			self::$lines[] = 'Success: ' . $m;
		}

		/**
		 * Warning line.
		 *
		 * @param string $m Message.
		 */
		public static function warning( $m ): void {
			self::$lines[] = 'Warning: ' . $m;
		}

		/**
		 * Error: recorded, then thrown so the command stops as WP-CLI's exit would.
		 *
		 * @param string $m Message.
		 * @throws RuntimeException Always.
		 */
		public static function error( $m ): void {
			self::$lines[] = 'Error: ' . $m;
			throw new RuntimeException( esc_html( (string) $m ) );
		}
	}
}

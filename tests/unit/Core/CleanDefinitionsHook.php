<?php
/**
 * PHPUnit hook: collections, options pages and the field map in memory never carry over from one test to the next.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionReader;
use NFields\Install\Schema;
use NFields\Install\Upgrader;
use PHPUnit\Runner\BeforeTestHook;

/**
 * The definitions table is not rolled back with the test transaction, so empty these two kinds before every test.
 */
final class CleanDefinitionsHook implements BeforeTestHook {

	/**
	 * Whether the table and the schema version were set up in this run.
	 *
	 * @var bool
	 */
	private static bool $ready = false;

	/**
	 * How many NF tables the schema made.
	 *
	 * @var int
	 */
	private static int $tables = 0;

	/**
	 * Whether the table already exists, so a test does not run DDL (which would commit its transaction).
	 *
	 * @return bool
	 */
	public static function tableReady(): bool {
		return self::$ready;
	}

	/**
	 * Real (not temporary) NF tables now.
	 *
	 * @return int
	 */
	private static function count(): int {
		global $wpdb;
		return count( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'nfields_' ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Create the table once, then delete stored collections and options pages.
	 *
	 * @param string $test Test name.
	 * @return void
	 */
	public function executeBeforeTest( string $test ): void {
		global $wpdb;
		if ( ! function_exists( 'get_option' ) || ! isset( $wpdb ) || ! function_exists( 'nfields_db' ) || ! class_exists( DefinitionReader::class ) ) {
			return;
		}
		$suppress = $wpdb->suppress_errors( true );
		try {
			// Between tests, outside any test transaction, so the DDL commits nothing a test wrote. Again when a
			// test dropped NF tables, as tests that run the upgrader do.
			if ( ! self::$ready || self::count() < self::$tables ) {
				Schema::install();
				update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
				self::$ready  = true;
				self::$tables = self::count();
			}
			$db = nfields_db();
			foreach ( array( DefinitionKind::Collection, DefinitionKind::OptionsPage ) as $kind ) {
				$db->execute( 'DELETE FROM ' . $db->table( 'nfields_definitions' ) . ' WHERE kind = ' . "'" . $kind->value . "'" );
			}
			DefinitionReader::forget();
			// The test before was rolled back: what the field map holds in memory may describe rows that are gone.
			\NFields\Plugin::fields()->flush();
		} catch ( \Throwable $e ) {
			unset( $e ); // The table does not exist yet.
		}
		$wpdb->suppress_errors( $suppress );
	}
}

<?php
/**
 * PHPUnit hook: collections and options pages never carry over from one test to the next.
 *
 * @package NF
 */

declare(strict_types=1);

use NF\Definitions\DefinitionKind;
use NF\Definitions\DefinitionReader;
use NF\Install\Schema;
use NF\Install\Upgrader;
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
	 * Whether the table already exists, so a test does not run DDL (which would commit its transaction).
	 *
	 * @return bool
	 */
	public static function tableReady(): bool {
		return self::$ready;
	}

	/**
	 * Create the table once, then delete stored collections and options pages.
	 *
	 * @param string $test Test name.
	 * @return void
	 */
	public function executeBeforeTest( string $test ): void {
		global $wpdb;
		if ( ! function_exists( 'get_option' ) || ! isset( $wpdb ) || ! function_exists( 'nf_db' ) || ! class_exists( DefinitionReader::class ) ) {
			return;
		}
		$suppress = $wpdb->suppress_errors( true );
		try {
			if ( ! self::$ready ) {
				Schema::install();
				update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
				self::$ready = true;
			}
			$db = nf_db();
			foreach ( array( DefinitionKind::Collection, DefinitionKind::OptionsPage ) as $kind ) {
				$db->execute( 'DELETE FROM ' . $db->table( 'nf_definitions' ) . ' WHERE kind = ' . "'" . $kind->value . "'" );
			}
			DefinitionReader::forget();
		} catch ( \Throwable $e ) {
			unset( $e ); // The table does not exist yet.
		}
		$wpdb->suppress_errors( $suppress );
	}
}

<?php
/**
 * PHPUnit hook: collections and options pages never carry over from one test to the next.
 *
 * @package NF
 */

declare(strict_types=1);

use NF\Definitions\DefinitionKind;
use NF\Definitions\DefinitionReader;
use PHPUnit\Runner\BeforeTestHook;

/**
 * The definitions table is not rolled back with the test transaction, so empty these two kinds before every test.
 */
final class CleanDefinitionsHook implements BeforeTestHook {

	/**
	 * Delete stored collections and options pages when the table exists.
	 *
	 * @param string $test Test name.
	 * @return void
	 */
	public function executeBeforeTest( string $test ): void {
		global $wpdb;
		if ( ! function_exists( 'nf_db' ) || ! class_exists( DefinitionReader::class ) ) {
			return;
		}
		$suppress = $wpdb->suppress_errors( true );
		try {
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

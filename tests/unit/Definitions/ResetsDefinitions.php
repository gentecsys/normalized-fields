<?php
/**
 * Test helper: an empty definitions table.
 *
 * @package NF
 */

declare(strict_types=1);

use NFields\Definitions\DefinitionReader;
use NFields\Install\Upgrader;

/**
 * Gives a test case an empty `nfields_definitions` table and forgets what the reader holds.
 */
trait ResetsDefinitions {

	/**
	 * Create the table when needed, mark the schema current and delete every definition.
	 *
	 * @return void
	 */
	protected function reset_definitions(): void {
		if ( ! class_exists( 'CleanDefinitionsHook' ) || ! CleanDefinitionsHook::tableReady() ) {
			// A real table (not a temporary one), so it outlives the test; only for this call, so field tables stay temporary.
			remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
			remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
			NFields\Install\Schema::install();
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_definitions' ) );
		DefinitionReader::forget();
	}

	/**
	 * Empty the table again so no definition outlives its test class.
	 *
	 * @return void
	 */
	protected function tear_down_definitions(): void {
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_definitions' ) );
		DefinitionReader::forget();
	}
}

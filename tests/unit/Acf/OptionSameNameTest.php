<?php
/**
 * Same-name fields on options.
 *
 * @package NF
 */

use NFields\Plugin;
use NFields\Storage\DataTable;
use NFields\Storage\ObjectType;

/**
 * On options (one object, ID 0) the same-name field holding the value is the one read, as on posts.
 */
class OptionSameNameTest extends WP_UnitTestCase {

	/**
	 * Create the tables.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		$db = nfields_db();
		$db->execute( 'DELETE FROM ' . $db->table( 'nfields_fields' ) . ' WHERE field_key LIKE ?', array( 'field\\_optsame%' ) );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		Plugin::store()->deleteObject( ObjectType::Option, 0 );
		parent::tear_down();
	}

	/**
	 * A field left from a deleted collection shares the name; the newer field holds the value and is read.
	 */
	public function test_field_holding_the_option_value_is_read() {
		Plugin::fields()->register( 'field_optsame_old', 'optsame_text', DataTable::Str );
		Plugin::fields()->register( 'field_optsame_new', 'optsame_text', DataTable::Str );
		Plugin::store()->set( ObjectType::Option, 0, 'field_optsame_new', 'kept' );
		Plugin::names()->forget();

		$def = Plugin::names()->byName( 'optsame_text', ObjectType::Option, 0 );
		$this->assertSame( 'field_optsame_new', $def['key'] ?? null );
		$this->assertSame( 'field_optsame_new', Plugin::names()->readFrom( 'field_optsame_new', 'optsame_text', ObjectType::Option, 0 )['key'] ?? null );
	}
}

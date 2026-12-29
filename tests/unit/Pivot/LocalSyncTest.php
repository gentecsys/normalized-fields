<?php
/**
 * Native sites: local collections sync into the field map and slots (WP 3.12a).
 *
 * @package NF
 */

use NFields\Acf\LocalRegistry;
use NFields\Pivot\LocalSync;

/**
 * Trusted contexts sync changed definitions once; visitors write nothing.
 */
class LocalSyncTest extends WP_UnitTestCase {

	/**
	 * Clean state.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		NFields\Install\Schema::install();
		update_option( NFields\Install\Upgrader::OPTION, NFields\Install\Upgrader::SCHEMA_VERSION );
		delete_option( LocalSync::OPTION );
	}

	/**
	 * A registry holding one group on posts.
	 *
	 * @return LocalRegistry
	 */
	private function registry(): LocalRegistry {
		$registry = new LocalRegistry();
		$registry->addGroup(
			array(
				'key'      => 'group_t312a',
				'title'    => 'T',
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						),
					),
				),
				'fields'   => array(
					array(
						'key'   => 'field_t312a_price',
						'name'  => 't312a_price',
						'label' => 'Price',
						'type'  => 'number',
					),
				),
			)
		);
		return $registry;
	}

	/**
	 * A visitor causes no sync and no option write.
	 */
	public function test_anonymous_request_writes_nothing(): void {
		wp_set_current_user( 0 );
		$this->assertFalse( ( new LocalSync( $this->registry() ) )->maybeSync() );
		$this->assertFalse( get_option( LocalSync::OPTION ) );
	}

	/**
	 * The groups the registry holds come back with their fields.
	 */
	public function test_sync_registers_fields_and_is_idempotent(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		$sync = new LocalSync( $this->registry() );
		$this->assertTrue( $sync->maybeSync() );
		$this->assertNotNull( NFields\Plugin::fields()->byKey( 'field_t312a_price' ) );
		$this->assertFalse( $sync->maybeSync(), 'Unchanged definitions are not synced twice.' );
	}

	/**
	 * While writes are paused (a backend cutover) the sync writes nothing; it runs once they resume.
	 */
	public function test_paused_writes_hold_the_sync(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		$sync = new LocalSync( $this->registry() );
		add_filter( 'nfields/writes_paused', '__return_true' );
		$this->assertFalse( $sync->maybeSync() );
		$this->assertFalse( $sync->maybeSync( true ), 'Not even for a checked caller.' );
		$this->assertNull( NFields\Plugin::fields()->byKey( 'field_t312a_price' ) );
		$this->assertFalse( get_option( LocalSync::OPTION ) );
		remove_filter( 'nfields/writes_paused', '__return_true' );
		$this->assertTrue( $sync->maybeSync() );
		$this->assertNotNull( NFields\Plugin::fields()->byKey( 'field_t312a_price' ) );
	}

	/**
	 * A field whose type changed to another storage table is moved to it (it used to throw on every request).
	 */
	public function test_storage_change_is_applied_not_fatal(): void {
		NFields\Plugin::fields()->register( 'field_t312a_moved', 't312a_moved', NFields\Storage\DataTable::Int );
		$groups = array(
			array(
				'key'      => 'group_t312a',
				'location' => array(),
				'fields'   => array(
					array(
						'key'        => 'field_t312a_moved',
						'name'       => 't312a_moved',
						'type'       => 'repeater',
						'sub_fields' => array(),
					),
					array(
						'key'  => 'field_t312a_other',
						'name' => 't312a_other',
						'type' => 'text',
					),
				),
			),
		);
		( new LocalSync( $this->registry() ) )->sync( $groups );
		$this->assertSame( array(), get_option( LocalSync::CONFLICTS ) );
		$this->assertNotNull( NFields\Plugin::fields()->byKey( 'field_t312a_other' ) );
		$this->assertSame( NFields\Storage\DataTable::Rows, NFields\Plugin::fields()->byKey( 'field_t312a_moved' )->table );
	}

	/**
	 * While the schema is behind nothing is written and no hash is stored.
	 */
	public function test_schema_behind_skips_sync(): void {
		if ( ! NFields\Plugin::standalone() ) {
			$this->markTestSkipped( 'ACF is loaded.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		update_option( NFields\Install\Upgrader::OPTION, '0.0.1' );
		$this->assertFalse( ( new LocalSync( $this->registry() ) )->maybeSync() );
		$this->assertFalse( get_option( LocalSync::OPTION ) );
	}
}

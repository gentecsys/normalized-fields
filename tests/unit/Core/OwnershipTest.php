<?php
/**
 * Site mode detection and field ownership tests.
 *
 * @package NF
 */

use NF\Core\Ownership;
use NF\Core\SiteMode;
use NF\Core\Stage;

/**
 * Who owns a field depends on the stored mode and the collection stage.
 */
class OwnershipTest extends WP_UnitTestCase {

	/**
	 * Build a service whose fields all live in collection group_a, except fld_other in group_b.
	 */
	private function owner(): Ownership {
		return new Ownership( static fn( string $key ): string => 'fld_other' === $key ? 'group_b' : ( 'fld_none' === $key ? '' : 'group_a' ) );
	}

	/**
	 * Detection matrix.
	 */
	public function test_detect(): void {
		$this->assertSame( SiteMode::Bridge, Ownership::detect( true, false ) );
		$this->assertSame( SiteMode::Bridge, Ownership::detect( true, true ) );
		$this->assertSame( SiteMode::AcfDataOnly, Ownership::detect( false, true ) );
		$this->assertSame( SiteMode::Native, Ownership::detect( false, false ) );
	}

	/**
	 * Without a stored mode NF owns nothing.
	 */
	public function test_unset_mode_owns_nothing(): void {
		delete_option( Ownership::MODE_OPTION );
		$o = $this->owner();
		$this->assertNull( $o->mode() );
		$this->assertFalse( $o->owns( 'fld_a' ) );
		$this->assertFalse( $o->anyOwned() );
		$this->assertFalse( $o->ownsAll() );
	}

	/**
	 * Native sites own every field.
	 */
	public function test_native_owns_all(): void {
		update_option( Ownership::MODE_OPTION, 'native' );
		$o = $this->owner();
		$this->assertTrue( $o->owns( 'fld_a' ) );
		$this->assertTrue( $o->anyOwned() );
		$this->assertTrue( $o->ownsAll() );
	}

	/**
	 * ACF data without ACF: never native, owns nothing.
	 */
	public function test_acf_data_only_owns_nothing(): void {
		update_option( Ownership::MODE_OPTION, 'acf-data-only' );
		$o = $this->owner();
		$this->assertFalse( $o->owns( 'fld_a' ) );
		$this->assertFalse( $o->anyOwned() );
	}

	/**
	 * Bridge sites own a collection from "read NF".
	 */
	public function test_bridge_owns_by_stage(): void {
		update_option( Ownership::MODE_OPTION, 'bridge' );
		delete_option( Ownership::STAGES_OPTION );
		$o = $this->owner();
		$this->assertFalse( $o->owns( 'fld_a' ) );
		$this->assertFalse( $o->anyOwned() );
		$o->setStage( 'group_a', Stage::Verify );
		$this->assertFalse( $o->owns( 'fld_a' ) );
		$o->setStage( 'group_a', Stage::ReadNf );
		$this->assertTrue( $o->owns( 'fld_a' ) );
		$this->assertFalse( $o->owns( 'fld_other' ), 'Another collection stays with ACF.' );
		$this->assertFalse( $o->owns( 'fld_none' ), 'A field with no collection is not owned.' );
		$this->assertTrue( $this->owner()->anyOwned(), 'The stage map is stored.' );
		$o->setStage( 'group_a', Stage::Standalone );
		$this->assertTrue( $o->owns( 'fld_a' ) );
		$this->assertFalse( $o->ownsAll() );
	}

	/**
	 * Refresh stores the detected mode (no ACF is loaded in the test run).
	 */
	public function test_refresh_stores_mode(): void {
		delete_option( Ownership::MODE_OPTION );
		$mode = Ownership::refresh();
		$this->assertSame( $mode->value, get_option( Ownership::MODE_OPTION ) );
		$this->assertSame( $mode, ( new Ownership() )->mode() );
	}
}

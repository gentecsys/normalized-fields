<?php
/**
 * Site mode notice tests.
 *
 * @package NF
 */

use NFields\Core\ModeNotice;
use NFields\Core\SiteMode;

/**
 * The notice appears only when the stored mode and the ACF state disagree.
 */
class ModeNoticeTest extends WP_UnitTestCase {

	/**
	 * Message matrix.
	 */
	public function test_message_matrix(): void {
		$this->assertNotSame( '', ModeNotice::message( SiteMode::AcfDataOnly, false ) );
		$this->assertStringContainsString( 'port scan', ModeNotice::message( SiteMode::AcfDataOnly, false ) );
		$this->assertNotSame( '', ModeNotice::message( SiteMode::Bridge, false ) );
		$this->assertNotSame( '', ModeNotice::message( SiteMode::Native, true ) );
		$this->assertSame( '', ModeNotice::message( SiteMode::Native, false ) );
		$this->assertSame( '', ModeNotice::message( SiteMode::Bridge, true ) );
		$this->assertSame( '', ModeNotice::message( null, false ) );
		$this->assertSame( '', ModeNotice::message( SiteMode::Bridge, false, true ), 'ACF off is expected once NF owns collections.' );
	}

	/**
	 * Only administrators see it, and the stored mode drives it.
	 */
	public function test_notice_output_needs_capability(): void {
		update_option( \NFields\Core\Ownership::MODE_OPTION, SiteMode::AcfDataOnly->value );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		( new ModeNotice() )->notice();
		$this->assertSame( '', ob_get_clean() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new ModeNotice() )->notice();
		$this->assertStringContainsString( 'notice-warning', ob_get_clean() );
	}

	/**
	 * Activation on a site with no ACF and no ACF data stores native.
	 */
	public function test_refresh_without_acf_is_native(): void {
		$this->assertSame( SiteMode::Native, \NFields\Core\Ownership::detect( false, false ) );
	}
}

<?php
/**
 * Tests for wp nfields sync.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Core/JobCommandTestCli.php';

use NFields\Admin\OptionsPageRegistry;
use NFields\Definitions\Bundle;
use NFields\Definitions\NetworkSync;
use NFields\Definitions\SyncCommand;
use NFields\PostTypes\PostTypeRegistry;
use NFields\Taxonomies\TaxonomyRegistry;

/**
 * Command tests.
 */
class SyncCommandTest extends WP_UnitTestCase {

	/**
	 * Run the command and return what it wrote.
	 *
	 * @param array<string,string|true> $assoc Flags.
	 * @return string[]
	 */
	private function run_cmd( array $assoc ): array {
		WP_CLI::$lines = array();
		$make          = static fn(): Bundle => new Bundle( new PostTypeRegistry(), new TaxonomyRegistry(), new OptionsPageRegistry() );
		$cmd           = new SyncCommand( $make(), new NetworkSync( $make ) );
		try {
			$cmd( array(), $assoc );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
		return WP_CLI::$lines;
	}

	/**
	 * Make the current user a network administrator.
	 */
	private function become_super_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		grant_super_admin( get_current_user_id() );
	}

	/**
	 * A single site says so.
	 */
	public function test_single_site_is_an_error(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single-site check.' );
		}
		$this->assertSame( 'Error: This is not a multisite network.', $this->run_cmd( array( 'sites' => '2' ) )[0] );
	}

	/**
	 * Without a super admin user the command asks for --user.
	 */
	public function test_needs_network_admin(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		wp_set_current_user( 0 );
		$this->assertStringContainsString( '--user', $this->run_cmd( array( 'sites' => '2' ) )[0] );
	}

	/**
	 * Bad flags are refused.
	 */
	public function test_bad_flags(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->become_super_admin();
		$this->assertSame( 'Error: Use --on-conflict=skip or --on-conflict=replace.', $this->run_cmd( array( 'on-conflict' => 'x' ) )[0] );
		$this->assertSame( 'Error: Give --sites=<ids> or --sites=all.', $this->run_cmd( array() )[0] );
	}

	/**
	 * Nothing stored is an error.
	 */
	public function test_nothing_to_push(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->become_super_admin();
		$lines = $this->run_cmd(
			array(
				'sites'      => '999999',
				'post-types' => 'nfields_no_such_type',
			)
		);
		$this->assertSame( 'Error: There is nothing stored to push.', end( $lines ) );
	}

	/**
	 * A dry run reports the site and writes nothing.
	 */
	public function test_dry_run_reports_site_and_writes_nothing(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->become_super_admin();
		if ( ! \NFields\Install\Upgrader::isCurrent() ) {
			( new \NFields\Install\Upgrader() )->maybe_upgrade();
		}
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_sync_cli',
				'singular' => 'Cli',
				'plural'   => 'Clis',
			)
		);
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		( new \NFields\Install\Upgrader() )->maybe_upgrade();
		restore_current_blog();

		$lines = $this->run_cmd(
			array(
				'sites'      => (string) $other,
				'post-types' => 'nfields_sync_cli',
				'dry-run'    => true,
			)
		);
		$this->assertContains( 'Site ' . $other . ': dry_run', $lines );
		$this->assertContains( '  post_types:nfields_sync_cli  new', $lines );
		$this->assertSame( 'Success: Dry run: nothing written.', end( $lines ) );
		switch_to_blog( $other );
		$this->assertNull( ( new PostTypeRegistry() )->find( 'nfields_sync_cli' ) );
		restore_current_blog();

		$lines = $this->run_cmd(
			array(
				'sites'      => (string) $other,
				'post-types' => true,
			)
		);
		$this->assertContains( 'Site ' . $other . ': ok', $lines );
		switch_to_blog( $other );
		$this->assertNotNull( ( new PostTypeRegistry() )->find( 'nfields_sync_cli' ) );
		restore_current_blog();
	}

	/**
	 * --on-conflict=replace overwrites a site's changed copy and still imports the items the site lacks.
	 */
	public function test_replace_overwrites_changed_and_imports_new(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->become_super_admin();
		if ( ! \NFields\Install\Upgrader::isCurrent() ) {
			( new \NFields\Install\Upgrader() )->maybe_upgrade();
		}
		foreach ( array( 'nfields_sync_a', 'nfields_sync_b' ) as $key ) {
			( new PostTypeRegistry() )->save(
				array(
					'key'      => $key,
					'singular' => 'Source',
					'plural'   => 'Sources',
				)
			);
		}
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		( new \NFields\Install\Upgrader() )->maybe_upgrade();
		( new PostTypeRegistry() )->save(
			array(
				'key'      => 'nfields_sync_a',
				'singular' => 'Target',
				'plural'   => 'Targets',
			)
		);
		restore_current_blog();

		$lines = $this->run_cmd(
			array(
				'sites'       => (string) $other,
				'post-types'  => 'nfields_sync_a,nfields_sync_b',
				'on-conflict' => 'replace',
			)
		);
		$this->assertContains( 'Site ' . $other . ': ok', $lines );
		switch_to_blog( $other );
		$a = ( new PostTypeRegistry() )->find( 'nfields_sync_a' );
		$b = ( new PostTypeRegistry() )->find( 'nfields_sync_b' );
		restore_current_blog();
		$this->assertSame( 'Sources', $a['plural'] ?? null );
		$this->assertSame( 'Sources', $b['plural'] ?? null );
	}
}

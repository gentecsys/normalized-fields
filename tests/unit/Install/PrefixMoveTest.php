<?php
/**
 * Tests for the upgrade step that gives a release candidate's data its current names.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionStore;
use NFields\Install\PrefixMove;
use NFields\Install\Upgrader;

/**
 * Renames the test site's tables to the old names, then upgrades.
 */
class PrefixMoveTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	private const TABLES = array( 'rows', 'text', 'json', 'str', 'int', 'dec', 'date', 'pivot_sets', 'pivot_slots', 'pivot', 'row_pivot', 'count', 'count_cache', 'dict', 'archive', 'options_history', 'definitions', 'outbox', 'meta_backup', 'fields' );

	/**
	 * Real tables, not the temporary ones of the WordPress test case.
	 */
	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_all_actions( 'nfields/upgraded' ); // The copy from ACF needs ACF.
		$this->reset_definitions();
	}

	/**
	 * Current names, whatever a test left.
	 */
	public function tear_down(): void {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$this->rename( "nf_{$name}", "nfields_{$name}" );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'nf\\_%' OR option_name IN ('nfields_upgrade_lock', 'nfields_upgrade_failed', 'nfields_needs_resync', 'nfields_job_t1', 'nfields_rest_anonymous_mode')" );
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_title = 'prefix move'" );
		// phpcs:enable
		foreach ( array( 'nf_run_job', 'nfields_run_job' ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
		wp_cache_flush();
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$this->tear_down_definitions();
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		parent::tear_down();
	}

	/**
	 * Rename a table when it exists.
	 *
	 * @param string $from Old name without the site prefix.
	 * @param string $to   New name without the site prefix.
	 */
	private function rename( string $from, string $to ): void {
		global $wpdb;
		if ( $this->exists( $from ) ) {
			$wpdb->query( "RENAME TABLE {$wpdb->prefix}{$from} TO {$wpdb->prefix}{$to}" ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Name without the site prefix.
	 */
	private function exists( string $table ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $table ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * The site as a release candidate left it.
	 */
	private function release_candidate(): void {
		$settings = array(
			'key'           => 'group_pm',
			'title'         => 'Prefix',
			'nf_ai_exclude' => 1,
			'fields'        => array(
				array(
					'key'     => 'field_pm',
					'name'    => 'nf',
					'type'    => 'select',
					'nf'      => array( 'filterable' => true ),
					'nf_sort' => array( 'by' => 'x' ),
					'choices' => array( 'nf' => 'NF' ),
				),
			),
		);
		$this->assertTrue( ( new DefinitionStore( nfields_db() ) )->put( DefinitionKind::Collection, 'group_pm', $settings ) );
		foreach ( self::TABLES as $name ) {
			$this->rename( "nfields_{$name}", "nf_{$name}" );
		}
		delete_option( Upgrader::OPTION );
		update_option( 'nf_db_version', '16' );
		update_option( 'nf_rest_anonymous_mode', 'off' );
		update_option( 'nf_job_t1', array( 'key' => 'x' ), false );
		update_option( 'nf_admin_notice', 'another plugin' );
		update_option(
			'nf_needs_resync',
			array(
				'since'   => 1,
				'objects' => array( 5 ),
			)
		);
		update_option(
			'nfields_needs_resync',
			array(
				'since'   => 2,
				'objects' => array( 5, 'user_3' ),
			)
		);
		wp_schedule_single_event( time() + 500, 'nf_run_job', array( 't1' ) );
	}

	/**
	 * Tables, options, events, definitions and block markup get their new names; nothing of another plugin changes.
	 */
	public function test_release_candidate_is_renamed(): void {
		$this->release_candidate();
		$post = self::factory()->post->create(
			array(
				'post_title'   => 'prefix move',
				'post_content' => wp_slash( '<!-- wp:query {"namespace":"nf/collection","query":{"nf":{"where":{"a":1}}}} --><!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"nf/field","args":{"key":"nf"}}}}} --><p>"nf":{ stays</p><!-- /wp:paragraph --><!-- /wp:query -->' ),
			)
		);
		$this->assertTrue( PrefixMove::pending() );
		$this->assertFalse( Upgrader::isCurrent() );

		$upgrader = new Upgrader();
		$this->assertTrue( $upgrader->maybe_upgrade(), (string) $upgrader->lastError() );

		$this->assertTrue( Upgrader::isCurrent() );
		$this->assertFalse( PrefixMove::pending() );
		foreach ( self::TABLES as $name ) {
			$this->assertTrue( $this->exists( "nfields_{$name}" ), $name );
			$this->assertFalse( $this->exists( "nf_{$name}" ), $name );
		}
		$this->assertFalse( get_option( 'nf_db_version' ) );
		$this->assertSame( 'off', get_option( 'nfields_rest_anonymous_mode' ) );
		$this->assertSame( array( 'key' => 'x' ), get_option( 'nfields_job_t1' ) );
		$this->assertFalse( get_option( 'nf_job_t1' ) );
		$this->assertSame( 'another plugin', get_option( 'nf_admin_notice' ) );
		$this->assertSame( array( 5, 'user_3' ), get_option( 'nfields_needs_resync' )['objects'] );
		$this->assertNotFalse( wp_next_scheduled( 'nfields_run_job', array( 't1' ) ) );
		$this->assertFalse( wp_next_scheduled( 'nf_run_job', array( 't1' ) ) );

		$group = ( new DefinitionStore( nfields_db() ) )->get( DefinitionKind::Collection, 'group_pm' )['settings'];
		$this->assertSame( 1, $group['nfields_ai_exclude'] );
		$this->assertSame( array( 'filterable' => true ), $group['fields'][0]['nfields'] );
		$this->assertSame( array( 'by' => 'x' ), $group['fields'][0]['nfields_sort'] );
		$this->assertSame( array( 'nf' => 'NF' ), $group['fields'][0]['choices'] );
		$this->assertSame( 'nf', $group['fields'][0]['name'] );

		$this->assertSame(
			'<!-- wp:query {"namespace":"nfields/collection","query":{"nfields":{"where":{"a":1}}}} --><!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"nfields/field","args":{"key":"nf"}}}}} --><p>"nf":{ stays</p><!-- /wp:paragraph --><!-- /wp:query -->',
			get_post( $post )->post_content
		);
	}

	/**
	 * A run that stopped half way is finished by the next one.
	 */
	public function test_half_done_move_is_finished(): void {
		$this->release_candidate();
		foreach ( self::TABLES as $name ) {
			$this->rename( "nf_{$name}", "nfields_{$name}" );
		}
		$this->assertTrue( PrefixMove::pending() );
		$this->assertTrue( ( new Upgrader() )->maybe_upgrade() );
		$this->assertSame( 'off', get_option( 'nfields_rest_anonymous_mode' ) );
		$this->assertFalse( PrefixMove::pending() );
	}

	/**
	 * Tables kept after the plugin was deleted are picked up without the version option.
	 */
	public function test_tables_without_the_version_option(): void {
		$this->release_candidate();
		delete_option( 'nf_db_version' );
		$this->assertTrue( PrefixMove::pending() );
		$this->assertTrue( ( new Upgrader() )->maybe_upgrade() );
		$this->assertFalse( $this->exists( 'nf_fields' ) );
		$this->assertNotNull( ( new DefinitionStore( nfields_db() ) )->get( DefinitionKind::Collection, 'group_pm' ) );
	}

	/**
	 * A table of another plugin with the same name is not NF's.
	 */
	public function test_another_plugins_table_is_left_alone(): void {
		global $wpdb;
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}nf_fields (id INT, label VARCHAR(20))" ); // phpcs:ignore WordPress.DB
		$pending = PrefixMove::pending();
		$wpdb->query( "DROP TABLE {$wpdb->prefix}nf_fields" ); // phpcs:ignore WordPress.DB
		$this->assertFalse( $pending );
	}
}

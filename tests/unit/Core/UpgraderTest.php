<?php
/**
 * Schema upgrade tests.
 *
 * @package NF
 */

use NFields\Install\Upgrader;

require_once __DIR__ . '/UpgraderTestMigration.php';
require_once __DIR__ . '/UpgraderTestFailingMigration.php';

/**
 * A lower stored version recreates missing tables and runs migrations once; only explicit triggers upgrade.
 */
class UpgraderTest extends WP_UnitTestCase {

	/**
	 * Remove a lock left by an earlier test, before and after each test.
	 *
	 * The DDL that dbDelta runs (CREATE TABLE here; ALTER TABLE on MySQL 5.7 and MariaDB, where dbDelta sees
	 * column differences) commits implicitly, so the lock row can be committed while its delete
	 * in finally is rolled back with the test. Production runs outside a transaction.
	 */
	public static function clear_lock(): void {
		global $wpdb;
		delete_option( Upgrader::LOCK );
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Start each test without a lock.
	 */
	public function set_up() {
		parent::set_up();
		self::clear_lock();
	}

	/**
	 * Leave no lock behind.
	 */
	public function tear_down() {
		self::clear_lock();
		parent::tear_down();
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $name Table name.
	 * @return bool
	 */
	private function table_exists( string $name ): bool {
		global $wpdb;
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Dropped table comes back when the stored version is lower.
	 */
	public function test_missing_table_is_created() {
		global $wpdb;
		$table = $wpdb->prefix . 'nfields_pivot_sets';
		// The test suite rewrites DROP/CREATE TABLE to TEMPORARY; lift that so the real table is dropped and recreated.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB
		update_option( Upgrader::OPTION, 1 );
		$this->assertFalse( $this->table_exists( $table ) );
		$upgraded = ( new Upgrader() )->maybe_upgrade();
		$exists   = $this->table_exists( $table );
		// The new table numbers sets from 1 again: drop rows of the old sets so later tests do not inherit them.
		foreach ( array( 'nfields_pivot', 'nfields_pivot_slots', 'nfields_row_pivot', 'nfields_count', 'nfields_count_cache' ) as $child ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}{$child} WHERE pivot_id NOT IN (SELECT pivot_id FROM {$table})" ); // phpcs:ignore WordPress.DB
		}
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->assertTrue( $upgraded );
		$this->assertTrue( $exists );
		$this->assertSame( Upgrader::SCHEMA_VERSION, (int) get_option( Upgrader::OPTION ) );
		$this->assertFalse( ( new Upgrader() )->maybe_upgrade() );
	}

	/**
	 * Installing over an up-to-date schema changes nothing, on every server: dbDelta used to alter every integer
	 * column on MySQL 5.7 and MariaDB because NF declared no display widths.
	 */
	public function test_reinstall_issues_no_alter() {
		NFields\Install\Schema::install();
		$alters = array();
		$log    = static function ( string $sql ) use ( &$alters ): string {
			if ( 0 === stripos( ltrim( $sql ), 'ALTER TABLE' ) ) {
				$alters[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $log );
		NFields\Install\Schema::install();
		remove_filter( 'query', $log );
		$this->assertSame( array(), $alters );
		// Display widths go on column types only, never on ENUM values.
		$this->assertStringContainsString( "ENUM('int','dec'", NFields\Install\Schema::withDisplayWidths( "CREATE TABLE t (\n  data_table ENUM('int','dec') NOT NULL,\n  a INT UNSIGNED NOT NULL\n)" ) );
		$this->assertStringContainsString( 'a INT(10) UNSIGNED', NFields\Install\Schema::withDisplayWidths( "CREATE TABLE t (\n  a INT UNSIGNED NOT NULL\n)" ) );
	}

	/**
	 * Schema 5: an existing DECIMAL(20,6) value column is widened to DECIMAL(24,10) by the upgrade.
	 */
	public function test_decimal_columns_are_widened() {
		global $wpdb;
		$table = $wpdb->prefix . 'nfields_dec';
		NFields\Install\Schema::install();
		$pivot = $wpdb->prefix . 'nfields_pivot';
		$wpdb->query( "ALTER TABLE {$table} MODIFY value DECIMAL(20,6) NOT NULL" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "ALTER TABLE {$pivot} MODIFY n1 DECIMAL(20,6) NULL, MODIFY n4 DECIMAL(20,6) NULL" ); // phpcs:ignore WordPress.DB
		update_option( Upgrader::OPTION, 4 );
		$alters = array();
		$log    = static function ( string $sql ) use ( &$alters ): string {
			if ( 0 === stripos( ltrim( $sql ), 'ALTER TABLE' ) ) {
				$alters[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $log );
		$this->assertTrue( ( new Upgrader() )->maybe_upgrade() );
		remove_filter( 'query', $log );
		foreach ( array( array( $table, 'value' ), array( $pivot, 'n1' ), array( $pivot, 'n4' ) ) as [ $t, $c ] ) {
			$type = $wpdb->get_var( $wpdb->prepare( 'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $t, $c ) ); // phpcs:ignore WordPress.DB
			$this->assertSame( 'decimal(24,10)', strtolower( (string) $type ), "{$t}.{$c}" );
		}
		// One ALTER per table (the migration), not one per column from dbDelta.
		$pivot_alters = array_filter( $alters, static fn( string $q ): bool => str_contains( $q, $pivot . ' ' ) || str_contains( $q, $pivot . '`' ) );
		$this->assertCount( 1, $pivot_alters, implode( "\n", $alters ) );
	}

	/**
	 * Schema 11: the pivot's keys end in object_id, in one ALTER, so a list by a value and then by ID is read in order.
	 */
	public function test_pivot_keys_give_the_order() {
		global $wpdb;
		NFields\Install\Schema::install();
		$pivot = $wpdb->prefix . 'nfields_pivot';
		$wpdb->query( "ALTER TABLE {$pivot} DROP KEY by_published, ADD KEY by_published (pivot_id, status, published), DROP KEY n1, ADD KEY n1 (pivot_id, n1), ADD KEY own (pivot_id, parent_id)" ); // phpcs:ignore WordPress.DB
		update_option( Upgrader::OPTION, 10 );
		$alters = array();
		$log    = static function ( string $sql ) use ( &$alters ): string {
			if ( 0 === stripos( ltrim( $sql ), 'ALTER TABLE' ) ) {
				$alters[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $log );
		$this->assertTrue( ( new Upgrader() )->maybe_upgrade() );
		remove_filter( 'query', $log );
		$this->assertCount( 1, $alters, implode( "\n", $alters ) );
		$this->assertStringNotContainsString( ' own ', $alters[0], "A key NF didn't make is left alone." );
		$wpdb->query( "ALTER TABLE {$pivot} DROP KEY own" ); // phpcs:ignore WordPress.DB

		$rows = array();
		for ( $id = 1; $id <= 50; $id++ ) {
			$rows[] = "(65000, {$id}, 1, '2026-01-01 00:00:00', {$id})";
		}
		$wpdb->query( "INSERT INTO {$pivot} (pivot_id, object_id, status, published, n1) VALUES " . implode( ', ', $rows ) ); // phpcs:ignore WordPress.DB
		$extra = array();
		foreach ( array(
			'by_published' => 'status = 1 ORDER BY published DESC, object_id DESC',
			'n1'           => 'status = 1 ORDER BY n1 DESC, object_id DESC',
		) as $key => $tail ) {
			$plan          = $wpdb->get_row( "EXPLAIN SELECT object_id FROM {$pivot} FORCE INDEX ({$key}) WHERE pivot_id = 65000 AND {$tail} LIMIT 5", ARRAY_A ); // phpcs:ignore WordPress.DB
			$extra[ $key ] = (string) ( $plan['Extra'] ?? '' );
		}
		$wpdb->query( "DELETE FROM {$pivot} WHERE pivot_id = 65000" ); // phpcs:ignore WordPress.DB
		foreach ( $extra as $key => $text ) {
			$this->assertStringNotContainsString( 'filesort', $text, $key );
		}
	}

	/**
	 * Only migrations newer than the stored version run, in order.
	 */
	public function test_migrations_run_in_order_once() {
		require_once __DIR__ . '/UpgraderTestMigration.php';
		$log = new ArrayObject();
		update_option( Upgrader::OPTION, 0 );
		$up = new Upgrader(
			array(
				new UpgraderTestMigration( 2, $log ),
				new UpgraderTestMigration( 1, $log ),
				new UpgraderTestMigration( 99, $log ),
			)
		);
		$up->maybe_upgrade();
		$up->maybe_upgrade();
		$this->assertSame( array( 1, 2 ), $log->getArrayCopy() );
	}

	/**
	 * While writes are paused the upgrade runs but `nfields/upgraded` waits; a trusted request after they resume fires it once.
	 */
	public function test_upgraded_hook_waits_while_writes_are_paused() {
		$fired = array();
		$spy   = static function ( $from ) use ( &$fired ) {
			$fired[] = (int) $from;
		};
		add_action( 'nfields/upgraded', $spy );
		add_filter( 'nfields/writes_paused', '__return_true' );
		delete_option( Upgrader::UPGRADED_PENDING );
		update_option( Upgrader::OPTION, 0 );
		$up = new Upgrader( array() );
		// Real tables, as the suite's own: temporary ones would shadow them for the tests that follow.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$this->assertTrue( $up->maybe_upgrade() );
		} finally {
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
			add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		}
		$follow = new \NFields\Install\UpgradedFollowUp();
		$this->assertSame( array(), $fired, 'Nothing fires while writes are paused.' );
		$this->assertSame( 0, (int) get_option( Upgrader::UPGRADED_PENDING ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		$follow->fire();
		$this->assertSame( array(), $fired, 'Still paused: still waiting.' );

		remove_filter( 'nfields/writes_paused', '__return_true' );
		$follow->fire();
		$follow->fire();
		$this->assertSame( array( 0 ), $fired, 'Fires once, from the version the upgrade started at.' );
		$this->assertFalse( get_option( Upgrader::UPGRADED_PENDING, false ) );
		set_current_screen( 'front' );
		remove_action( 'nfields/upgraded', $spy );
	}

	/**
	 * No request upgrades on its own: visitor, editor or admin, front end, admin page, REST or cron.
	 * wp-cron.php is public, so cron is not a trusted context.
	 */
	public function test_no_request_context_upgrades() {
		foreach ( array( 0, 'editor', 'administrator' ) as $who ) {
			wp_set_current_user( 0 === $who ? 0 : self::factory()->user->create( array( 'role' => $who ) ) );
			update_option( Upgrader::OPTION, 1 );
			$up = new Upgrader();
			$up->register();
			do_action( 'init' );
			$this->assertSame( 1, (int) get_option( Upgrader::OPTION ), "No upgrade for {$who}" );
			// The only hooks are the notice and the button handler: nothing on init, admin_init, REST or cron.
			$this->assertSame( array( 'admin_notices', 'admin_post_' . Upgrader::ACTION ), $this->hooks_of( $up ) );
			remove_action( 'admin_notices', array( $up, 'notice' ) );
			remove_action( 'admin_post_' . Upgrader::ACTION, array( $up, 'handleButton' ) );
		}
	}

	/**
	 * Hooks that have a callback on an object.
	 *
	 * @param object $obj Object.
	 * @return string[]
	 */
	private function hooks_of( object $obj ): array {
		global $wp_filter;
		$out = array();
		foreach ( $wp_filter as $hook => $wp_hook ) {
			foreach ( $wp_hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $cb ) {
					if ( is_array( $cb['function'] ) && $cb['function'][0] === $obj ) {
						$out[] = (string) $hook;
					}
				}
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Render the notice.
	 *
	 * @param array<string,string> $get Query args.
	 * @return string
	 */
	private function notice_html( array $get = array() ): string {
		$_GET = $get;
		ob_start();
		( new Upgrader() )->notice();
		$_GET = array();
		return (string) ob_get_clean();
	}

	/**
	 * Admins see the update button while the schema is behind; others and current sites see nothing.
	 */
	public function test_notice() {
		update_option( Upgrader::OPTION, 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->notice_html() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->notice_html();
		$this->assertStringContainsString( 'admin-post.php', $html );
		$this->assertStringContainsString( 'value="' . Upgrader::ACTION . '"', $html );
		$this->assertStringContainsString( '_wpnonce', $html );
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$this->assertSame( '', $this->notice_html() );
		$this->assertStringContainsString( 'up to date', $this->notice_html( array( 'nfields_upgrade' => 'done' ) ) );
	}

	/**
	 * The button needs activate_plugins.
	 */
	public function test_button_requires_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		update_option( Upgrader::OPTION, 1 );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Upgrader::ACTION );
		try {
			( new Upgrader() )->runFromAdmin();
			$this->fail( 'Expected wp_die' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 1, (int) get_option( Upgrader::OPTION ) );
		} finally {
			unset( $_REQUEST['_wpnonce'] );
		}
	}

	/**
	 * The button needs a valid nonce.
	 */
	public function test_button_requires_nonce() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( Upgrader::OPTION, 1 );
		$_REQUEST['_wpnonce'] = 'bad';
		try {
			( new Upgrader() )->runFromAdmin();
			$this->fail( 'Expected wp_die' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 1, (int) get_option( Upgrader::OPTION ) );
		} finally {
			unset( $_REQUEST['_wpnonce'] );
		}
	}

	/**
	 * An admin's click with a valid nonce upgrades.
	 */
	public function test_button_upgrades() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( Upgrader::OPTION, 1 );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Upgrader::ACTION );
		$result               = ( new Upgrader() )->runFromAdmin();
		unset( $_REQUEST['_wpnonce'] );
		$this->assertSame( 'done', $result );
		$this->assertTrue( Upgrader::isCurrent() );
	}

	/**
	 * A failed migration is recorded, keeps the old version and releases the lock; it is shown in the notice.
	 */
	public function test_failure_is_recorded() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( Upgrader::OPTION, 1 );
		$up = new Upgrader( array( new UpgraderTestFailingMigration() ) );
		$this->assertFalse( $up->maybe_upgrade() );
		$this->assertSame( 1, (int) get_option( Upgrader::OPTION ) );
		$this->assertFalse( get_option( Upgrader::LOCK ) );
		$failed = get_option( Upgrader::FAILED );
		$this->assertSame( Upgrader::SCHEMA_VERSION, $failed['version'] );
		$this->assertSame( 'migration broke', $failed['message'] );
		$this->assertStringContainsString( 'migration broke', $this->notice_html() );
		$this->assertTrue( ( new Upgrader() )->maybe_upgrade() );
		$this->assertFalse( get_option( Upgrader::FAILED ), 'A successful run clears the failure' );
	}

	/**
	 * The PostgreSQL step runs once per upgrade, and a failure there keeps the stored version behind.
	 */
	public function test_pgsql_step_runs_in_the_upgrade_and_can_fail_it() {
		$calls = 0;
		$fp    = static fn(): string => 'pg-a';
		update_option( Upgrader::OPTION, 1 );
		$up    = new Upgrader(
			array(),
			static function () use ( &$calls ): int {
				++$calls;
				return 1;
			},
			$fp
		);
		$this->assertTrue( $up->maybe_upgrade() );
		$this->assertSame( 1, $calls );
		$this->assertSame( Upgrader::SCHEMA_VERSION, (int) get_option( Upgrader::OPTION ) );
		$this->assertSame( 'pg-a', get_option( Upgrader::PGSQL_OPTION ) );

		update_option( Upgrader::OPTION, 1 );
		delete_option( Upgrader::PGSQL_OPTION );
		$failing = new Upgrader(
			array(),
			static function (): int {
				throw new RuntimeException( 'pgsql down' );
			},
			$fp
		);
		$this->assertFalse( $failing->maybe_upgrade() );
		$this->assertSame( 1, (int) get_option( Upgrader::OPTION ) );
		$this->assertSame( 'pgsql down', $failing->lastError() );
		$this->assertFalse( get_option( Upgrader::PGSQL_OPTION ), 'No fingerprint after a failed migration' );
		delete_option( Upgrader::FAILED );
	}

	/**
	 * A site whose MySQL schema is current adopts PostgreSQL: only the PostgreSQL step runs, once per fingerprint.
	 */
	public function test_current_mysql_site_runs_only_the_pgsql_step() {
		$calls = 0;
		$fp    = 'pg-a';
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		delete_option( Upgrader::PGSQL_OPTION );
		$up = new Upgrader(
			array(),
			static function () use ( &$calls ): int {
				++$calls;
				return 1;
			},
			static function () use ( &$fp ): string {
				return $fp;
			}
		);
		$this->assertTrue( $up->maybe_upgrade(), 'A missing fingerprint is pending work' );
		$this->assertSame( 1, $calls );
		$this->assertSame( Upgrader::SCHEMA_VERSION, (int) get_option( Upgrader::OPTION ), 'The MySQL version is left alone' );
		$this->assertSame( 'pg-a', get_option( Upgrader::PGSQL_OPTION ) );

		$this->assertFalse( $up->maybe_upgrade(), 'Same fingerprint: nothing to do' );
		$this->assertSame( 1, $calls );

		$fp = 'pg-b'; // Another host, database, schema or migration count.
		$this->assertTrue( $up->maybe_upgrade(), 'A stale fingerprint is pending work' );
		$this->assertSame( 2, $calls );
		$this->assertSame( 'pg-b', get_option( Upgrader::PGSQL_OPTION ) );
		delete_option( Upgrader::PGSQL_OPTION );
	}

	/**
	 * Without PostgreSQL the fingerprint is empty: nothing is pending and the PostgreSQL step never runs.
	 */
	public function test_mysql_only_site_never_runs_the_pgsql_step() {
		$calls = 0;
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$up = new Upgrader(
			array(),
			static function () use ( &$calls ): int {
				++$calls;
				return 1;
			},
			static fn(): string => ''
		);
		$this->assertFalse( $up->maybe_upgrade() );
		update_option( Upgrader::OPTION, 1 );
		$this->assertTrue( $up->maybe_upgrade() );
		$this->assertSame( 0, $calls );
		$this->assertFalse( get_option( Upgrader::PGSQL_OPTION ) );
	}

	/**
	 * An unusable NFIELDS_PGSQL_* setting is a recorded failed upgrade, not a fatal error, for the upgrade and the button.
	 */
	public function test_unusable_pgsql_setting_is_a_recorded_failure() {
		update_option( Upgrader::OPTION, Upgrader::SCHEMA_VERSION );
		$bad = static function (): string {
			throw new InvalidArgumentException( 'A remote PostgreSQL host needs sslmode verify-full or verify-ca.' );
		};
		$up  = new Upgrader( array(), static fn(): int => 1, $bad );
		$this->assertFalse( $up->maybe_upgrade() );
		$this->assertSame( 'A remote PostgreSQL host needs sslmode verify-full or verify-ca.', $up->lastError() );
		$this->assertIsArray( get_option( Upgrader::FAILED ) );
		delete_option( Upgrader::FAILED );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Upgrader::ACTION );
		$this->assertSame( 'failed', ( new Upgrader( array(), static fn(): int => 1, $bad ) )->runFromAdmin() );
		$this->assertSame( 'done', ( new Upgrader( array(), static fn(): int => 1, static fn(): string => 'pg-c' ) )->runFromAdmin(), 'PostgreSQL-only work runs from the button' );
		unset( $_REQUEST['_wpnonce'] );
		delete_option( Upgrader::FAILED );
		delete_option( Upgrader::PGSQL_OPTION );
	}

	/**
	 * A fresh lock held by another request blocks the upgrade; the lock is left alone.
	 */
	public function test_fresh_lock_blocks_upgrade() {
		update_option( Upgrader::OPTION, 1 );
		add_option( Upgrader::LOCK, (string) time(), '', false );
		$this->assertFalse( ( new Upgrader() )->maybe_upgrade() );
		$this->assertSame( 1, (int) get_option( Upgrader::OPTION ) );
		$this->assertNotFalse( get_option( Upgrader::LOCK ) );
		delete_option( Upgrader::LOCK );
	}

	/**
	 * A stale lock (crashed upgrade) is taken over, and the lock is released afterwards.
	 */
	public function test_stale_lock_is_taken_over_and_released() {
		update_option( Upgrader::OPTION, 1 );
		add_option( Upgrader::LOCK, (string) ( time() - Upgrader::LOCK_TTL - 1 ), '', false );
		$this->assertTrue( ( new Upgrader() )->maybe_upgrade() );
		$this->assertTrue( Upgrader::isCurrent() );
		$this->assertFalse( get_option( Upgrader::LOCK ) );
	}
}

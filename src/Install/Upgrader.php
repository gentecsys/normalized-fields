<?php
/**
 * Schema upgrades on plugin update.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install;

use NFields\Install\Migrations\MigrationInterface;
use NFields\Pivot\Pivot;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the stored schema version (nfields_db_version, per site) with SCHEMA_VERSION. When it is lower,
 * creates missing tables with dbDelta and runs the versioned migrations in order.
 * Raise SCHEMA_VERSION whenever contracts/schema.sql changes.
 */
final class Upgrader {

	/**
	 * Current schema version. 2 = 1.3 pivot tables added; 3 = 2.2a nfields_dict added; 4 = 2.3 nfields_archive added; 5 = decimals widened to DECIMAL(24,10) (M005WidenDecimals, before dbDelta); 6 = 2.2c nfields_row_pivot added; 7 = 3.4a nfields_count added; 8 = 3.4c nfields_count_cache added; 9 = nfields_pivot.title and by_title added (3.9c2d); 10 = by_field added to nfields_text and nfields_json (3.24); 11 = nfields_pivot's keys end in object_id (M011PivotKeysByObject, before dbDelta); 12 = nfields_options_history added (4.3g2); 13 = nfields_definitions added (4.25a); 14 = definitions moved out of options (DefinitionsMover, 4.25d); 15 = nfields_outbox added (5.6a); 16 = nfields_meta_backup added (4.4c3).
	 */
	public const SCHEMA_VERSION = 16;

	/**
	 * Option holding the installed schema version for the current site.
	 */
	public const OPTION = 'nfields_db_version';

	/**
	 * Option holding which PostgreSQL schema (host, database, schema, migration count) the migrator last completed.
	 */
	public const PGSQL_OPTION = 'nfields_pgsql_schema';

	/**
	 * Option holding which PostgreSQL database and schema (host, port, database, schema) the migrator last completed.
	 */
	public const PGSQL_LOCATION_OPTION = 'nfields_pgsql_location';

	/**
	 * Migrations, run in version order.
	 *
	 * @var MigrationInterface[]
	 */
	private array $migrations;

	/**
	 * Constructor.
	 *
	 * @param MigrationInterface[]|null $migrations   Migrations to run; null for NF's own (defaults()).
	 * @param \Closure|null             $pgsqlMigrate     fn(): int that brings the PostgreSQL database up to date; null for the configured one.
	 * @param \Closure|null             $pgsqlFingerprint fn(): string naming the PostgreSQL schema and how far NF migrates it, '' when PostgreSQL is not configured; null for the configured one.
	 * @param \Closure|null             $pgsqlLocation    Replaces the PostgreSQL location fn(): string (tests).
	 */
	public function __construct( ?array $migrations = null, private readonly ?\Closure $pgsqlMigrate = null, private readonly ?\Closure $pgsqlFingerprint = null, private readonly ?\Closure $pgsqlLocation = null ) {
		$migrations ??= self::defaults();
		usort( $migrations, static fn( MigrationInterface $a, MigrationInterface $b ): int => $a->version() <=> $b->version() );
		$this->migrations = $migrations;
	}

	/**
	 * NF's migrations.
	 *
	 * @return MigrationInterface[]
	 */
	public static function defaults(): array {
		return array( new Migrations\M005WidenDecimals(), new Migrations\M011PivotKeysByObject() );
	}

	/**
	 * Option used as an atomic lock so concurrent requests never run dbDelta at the same time.
	 */
	public const LOCK = 'nfields_upgrade_lock';

	/**
	 * Seconds after which a lock left by a crashed upgrade is ignored.
	 */
	public const LOCK_TTL = 600;

	/**
	 * Capability needed to run the upgrade from wp-admin.
	 */
	public const CAPABILITY = 'activate_plugins';

	/**
	 * Option recording the last failed upgrade: array{version:int,time:int,message:string}.
	 */
	public const FAILED = 'nfields_upgrade_failed';

	/**
	 * Option set when NF skipped a write because the schema was behind: array{since:int,objects:string[],overflow:bool}.
	 * `objects` lists ACF post IDs (12, 'user_3', 'term_5', 'option') to re-copy from ACF after the upgrade.
	 */
	public const NEEDS_RESYNC = 'nfields_needs_resync';

	/**
	 * Action name (admin-post.php and nonce) of the update button.
	 */
	public const ACTION = 'nfields_upgrade';

	/**
	 * Set when an upgrade ran while writes were paused (a backend cutover): `nfields/upgraded` then fires on the first
	 * trusted request after writes resume, so its follow-up syncs do not write into a copy target. Holds the version
	 * the first deferred upgrade started from; UpgradedFollowUp fires it.
	 */
	public const UPGRADED_PENDING = 'nfields_upgraded_pending';

	/**
	 * Message of the last failed upgrade in this request.
	 *
	 * @var string|null
	 */
	private ?string $error = null;

	/**
	 * Add the update notice, the button handler and `wp nfields upgrade`.
	 *
	 * The upgrade never runs on its own: not on visitor, REST, admin-ajax, cron or admin page requests.
	 * Only plugin activation, the button and `wp nfields upgrade` run it. Until then NF skips its writes
	 * (Bridge) and records that a re-sync is needed. wp-cron.php is public, so cron is not trusted.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handleButton' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\\WP_CLI' ) ) {
			\WP_CLI::add_command( 'nfields upgrade', array( $this, 'cliUpgrade' ) );
		}
	}

	/**
	 * Admin notice: database update required (with the button), or the result of the last click.
	 *
	 * @return void
	 */
	public function notice(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// Display only: the result of our own redirect, never acted on.
		$result = isset( $_GET['nfields_upgrade'] ) ? sanitize_key( wp_unslash( (string) $_GET['nfields_upgrade'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pgsql  = self::pgsqlSchemaPending();
		if ( self::isCurrent() && ! $pgsql ) {
			if ( 'done' === $result ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The Normalized Fields database is up to date.', 'normalized-fields' ) . '</p>';
				$pending = self::resyncPending();
				if ( null !== $pending ) {
					echo '<p>' . esc_html(
						$pending['all']
							? __( 'More ACF values were saved while the update was pending than NF could list. Copy them again from ACF with wp nfields resync --all.', 'normalized-fields' )
							/* translators: %d: number of objects (posts, terms, users, options) still to re-sync. */
							: sprintf( _n( '%d object saved while the update was pending still needs a re-sync from ACF. Run wp nfields resync.', '%d objects saved while the update was pending still need a re-sync from ACF. Run wp nfields resync.', $pending['count'], 'normalized-fields' ), $pending['count'] )
					) . '</p>';
				}
				echo '</div>';
			}
			return;
		}
		$failed = get_option( self::FAILED );
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Normalized Fields needs a database update.', 'normalized-fields' ) . '</strong> ';
		$rename = 0 === (int) get_option( self::OPTION, 0 ) && PrefixMove::pending();
		if ( $rename ) {
			esc_html_e( 'This version uses new names for its tables and settings. Until the update renames them, field groups and values are not shown and NF does not write to its tables.', 'normalized-fields' );
		} else {
			printf(
				/* translators: 1: installed schema version, 2: required schema version. */
				esc_html__( 'Schema %1$d is installed; this version needs %2$d. Until the update runs, NF does not write to its tables.', 'normalized-fields' ),
				(int) get_option( self::OPTION, 0 ),
				(int) self::SCHEMA_VERSION
			);
		}
		echo '</p>';
		if ( $pgsql && ! $rename ) {
			echo '<p>' . esc_html__( 'The PostgreSQL database has no NF tables yet, so NF shows no collections, post types, taxonomies or options pages until the update runs.', 'normalized-fields' ) . '</p>';
		}
		if ( is_array( $failed ) && (int) ( $failed['version'] ?? 0 ) === self::SCHEMA_VERSION ) {
			echo '<p>' . esc_html__( 'The last update failed:', 'normalized-fields' ) . ' <code>' . esc_html( (string) ( $failed['message'] ?? '' ) ) . '</code></p>';
		} elseif ( 'busy' === $result ) {
			echo '<p>' . esc_html__( 'Another update is running. Try again in a few minutes.', 'normalized-fields' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		wp_nonce_field( self::ACTION );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Update the NF database', 'normalized-fields' ) . '</button> ';
		echo esc_html__( 'or run', 'normalized-fields' ) . ' <code>wp nfields upgrade</code> ' . esc_html__( '(recommended on large sites: some updates rebuild tables).', 'normalized-fields' ) . '</p></form></div>';
	}

	/**
	 * Handle the button (admin-post): checks capability and nonce, upgrades, redirects back.
	 *
	 * @return void
	 */
	public function handleButton(): void {
		$result = $this->runFromAdmin();
		$back   = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'nfields_upgrade', $result, $back ? $back : admin_url() ) );
		exit;
	}

	/**
	 * Run the upgrade for an admin click. Dies on a missing capability or a bad nonce.
	 *
	 * @return string 'done', 'current', 'busy' or 'failed'.
	 */
	public function runFromAdmin(): string {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to update the Normalized Fields database.', 'normalized-fields' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		// Table rebuilds can be slow on large sites; wp nfields upgrade avoids web server timeouts altogether.
		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		$current = $this->upToDate();
		if ( true === $current ) {
			return 'current';
		}
		if ( null === $current ) {
			return 'failed';
		}
		if ( $this->maybe_upgrade() ) {
			return 'done';
		}
		if ( null !== $this->lastError() ) {
			return 'failed';
		}
		// Not run: either another request finished it meanwhile, or it still holds the lock.
		wp_cache_delete( self::OPTION, 'options' );
		return (int) get_option( self::OPTION, 0 ) >= self::SCHEMA_VERSION ? 'current' : 'busy';
	}

	/**
	 * Message of the last failed upgrade run by this instance, or null.
	 *
	 * @return string|null
	 */
	public function lastError(): ?string {
		return $this->error;
	}

	/**
	 * Bring the NF schema up to date.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nfields upgrade
	 *     wp site list --field=url | xargs -I{} wp nfields upgrade --url={}
	 *
	 * @return void
	 */
	public function cliUpgrade(): void {
		$before = (int) get_option( self::OPTION, 0 );
		if ( $this->maybe_upgrade() ) {
			\WP_CLI::success( sprintf( 'NF schema upgraded from %d to %d.', $before, self::SCHEMA_VERSION ) );
		} elseif ( null !== $this->lastError() ) {
			\WP_CLI::error( 'NF schema upgrade failed: ' . $this->lastError() );
		} elseif ( self::isCurrent() ) {
			\WP_CLI::success( sprintf( 'NF schema is current (%d).', self::SCHEMA_VERSION ) );
		} else {
			\WP_CLI::error( 'Another NF upgrade is running; try again shortly.' );
		}
	}

	/**
	 * What still needs a re-sync from ACF, or null when nothing does.
	 *
	 * @return array{count:int,all:bool}|null
	 */
	public static function resyncPending(): ?array {
		$flag = get_option( self::NEEDS_RESYNC );
		if ( false === $flag ) {
			return null;
		}
		if ( ! is_array( $flag ) ) {
			// Recorded before objects were listed: which objects is unknown.
			return array(
				'count' => 0,
				'all'   => true,
			);
		}
		return array(
			'count' => count( (array) ( $flag['objects'] ?? array() ) ),
			'all'   => ! empty( $flag['overflow'] ),
		);
	}

	/**
	 * Whether the stored schema version is current. Code that writes NF tables checks this and skips
	 * the write instead of creating tables itself.
	 *
	 * @return bool
	 */
	public static function isCurrent(): bool {
		// Asked for every value read: straight from the autoloaded options, where it is.
		$options = wp_cache_get( 'alloptions', 'options' );
		$version = is_array( $options ) && isset( $options[ self::OPTION ] ) ? $options[ self::OPTION ] : get_option( self::OPTION, 0 );
		return (int) $version >= self::SCHEMA_VERSION;
	}

	/**
	 * Whether PostgreSQL is configured and the configured database was never migrated: its tables may not exist. That
	 * is the case on a first switch to PostgreSQL and also when the site points at another database (a new provider,
	 * project or schema) than the one last migrated. A schema that is only behind (NF added a migration) still has its
	 * tables, so reads keep working against it. Reads constants and options only and never connects, so a read path can
	 * use it to stay away from tables that do not exist. An unusable PostgreSQL setting counts as not pending (the upgrade
	 * reports that failure itself).
	 *
	 * @return bool
	 */
	public static function pgsqlSchemaPending(): bool {
		try {
			if ( '' === \NFields\Backend\BackendFactory::pgsqlFingerprint() ) {
				return false;
			}
			$location = (string) get_option( self::PGSQL_LOCATION_OPTION, '' );
			if ( '' !== $location ) {
				return \NFields\Backend\BackendFactory::pgsqlLocation() !== $location;
			}
			// Migrated before the location was recorded: only a missing schema record says the tables are missing.
			return '' === (string) get_option( self::PGSQL_OPTION, '' );
		} catch ( \Throwable $e ) {
			unset( $e );
			return false;
		}
	}

	/**
	 * Upgrade the current site when its schema version is behind. Callers are activation, the admin
	 * button and `wp nfields upgrade` only; see register(). A failure is recorded (FAILED) and not retried
	 * until someone runs the upgrade again.
	 *
	 * After a successful run, `nfields/upgraded` fires (outside the lock): the ACF bridge re-syncs what it had to skip.
	 *
	 * @return bool True when an upgrade ran; false when current, locked by another request, or failed.
	 */
	public function maybe_upgrade(): bool {
		$from = (int) get_option( self::OPTION, 0 );
		$ran  = $this->runUpgrade();
		if ( $ran ) {
			\NFields\Storage\ValueCache::reset( nfields_db() );
			\NFields\Core\Ownership::refresh();
			if ( self::writesPaused() ) {
				// The follow-up syncs write field registrations and slots; during a cutover they would fill the copy target.
				if ( false === get_option( self::UPGRADED_PENDING, false ) ) {
					update_option( self::UPGRADED_PENDING, $from, false );
				}
			} else {
				do_action( 'nfields/upgraded', $from, self::SCHEMA_VERSION ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			}
		}
		return $ran;
	}

	/**
	 * Whether writes are paused (maintenance mode or `NFIELDS_WRITES_PAUSED`).
	 *
	 * @return bool
	 */
	public static function writesPaused(): bool {
		return \NFields\Migration\Backend\CopyGuard::writesPaused();
	}

	/**
	 * The upgrade itself, under the lock.
	 *
	 * @return bool
	 */
	private function runUpgrade(): bool {
		$this->error = null;
		if ( false !== $this->upToDate() ) {
			return false; // Current, or the PostgreSQL setting is unusable (recorded as a failure).
		}
		if ( ! $this->acquireLock() ) {
			return false;
		}
		try {
			// Re-read after taking the lock: another request may have finished the upgrade meanwhile.
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			$stored = (int) get_option( self::OPTION, 0 );
			$mysql  = $stored < self::SCHEMA_VERSION;
			$rename = 0 === $stored && PrefixMove::pending() ? new PrefixMove() : null;
			if ( null !== $rename ) {
				$stored = $rename->run(); // A release candidate: its tables and settings get their current names first.
			}
			if ( ! $mysql && ! $this->pgsqlPending() ) {
				return false;
			}
			if ( $mysql ) {
				$this->upgradeMysql( $stored );
			}
			// With PostgreSQL configured its schema is brought up to date in the same run; a failure keeps the version behind.
			$this->migratePgsql();
			// After both schemas exist: the table may be on PostgreSQL. Throws (recorded as a failed upgrade) when a definition does not arrive.
			if ( DefinitionsMover::pending() ) {
				( new DefinitionsMover() )->run();
			}
			$rename?->finish();
			if ( $mysql ) {
				update_option( self::OPTION, self::SCHEMA_VERSION, true );
			}
			// The last-good copy of the definitions, now that they are all in the table.
			\NFields\Definitions\DefinitionReader::refreshSnapshot();
			delete_option( self::FAILED );
			return true;
		} catch ( \Throwable $e ) {
			return $this->fail( $e );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Take the lock. add_option() is an INSERT on a unique option_name, so only one request wins.
	 * A lock older than LOCK_TTL (crashed upgrade) is removed and retaken once.
	 *
	 * @return bool
	 */
	private function acquireLock(): bool {
		if ( add_option( self::LOCK, (string) time(), '', false ) ) {
			return true;
		}
		wp_cache_delete( self::LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$since = (int) get_option( self::LOCK, 0 );
		if ( $since > 0 && time() - $since < self::LOCK_TTL ) {
			return false;
		}
		delete_option( self::LOCK );
		return add_option( self::LOCK, (string) time(), '', false );
	}

	/**
	 * Run the MySQL side of the upgrade from the stored version.
	 *
	 * @param int $stored Stored schema version.
	 * @return void
	 */
	private function upgradeMysql( int $stored ): void {
		$due = array_values(
			array_filter(
				$this->migrations,
				static fn( MigrationInterface $m ): bool => $m->version() > $stored && $m->version() <= self::SCHEMA_VERSION
			)
		);
		// Multi-column changes first, so dbDelta finds nothing left to alter column by column.
		foreach ( $due as $migration ) {
			if ( $migration instanceof Migrations\BeforeSchemaInterface ) {
				$migration->up();
			}
		}
		Schema::install();
		foreach ( $due as $migration ) {
			if ( ! $migration instanceof Migrations\BeforeSchemaInterface ) {
				$migration->up();
			}
		}
		// An option that doesn't exist costs a query in every request that asks for it.
		foreach ( array( Store::OFF_TYPE_OPTION, Store::EMPTY_ROWS_OPTION, Pivot::BORROWED_OPTION ) as $option ) {
			add_option( $option, array(), '', true );
		}
	}

	/**
	 * Whether PostgreSQL is configured and its schema has not been brought to the current version. Tracked apart from
	 * the MySQL version so a site that is already current can adopt PostgreSQL; reads constants and one option only,
	 * never connects.
	 *
	 * @return bool
	 */
	private function pgsqlPending(): bool {
		$fingerprint = $this->pgsqlFingerprint();
		return '' !== $fingerprint && get_option( self::PGSQL_OPTION, '' ) !== $fingerprint;
	}

	/**
	 * Fingerprint of the configured PostgreSQL schema; '' on MySQL.
	 *
	 * @return string
	 * @throws \InvalidArgumentException When an NFIELDS_PGSQL_* setting is unusable.
	 */
	private function pgsqlFingerprint(): string {
		return null !== $this->pgsqlFingerprint ? (string) ( $this->pgsqlFingerprint )() : \NFields\Backend\BackendFactory::pgsqlFingerprint();
	}

	/**
	 * Whether nothing is left to upgrade: true when current, false when work is pending, null when the PostgreSQL
	 * setting is unusable (recorded as a failed upgrade, so activation, the button and `wp nfields upgrade` report it).
	 *
	 * @return bool|null
	 */
	private function upToDate(): ?bool {
		if ( ! self::isCurrent() ) {
			return false;
		}
		try {
			if ( $this->pgsqlPending() ) {
				return false;
			}
			$this->adoptPgsqlLocation();
			return true;
		} catch ( \Throwable $e ) {
			$this->fail( $e );
			return null;
		}
	}

	/**
	 * Record a failed upgrade.
	 *
	 * @param \Throwable $e Error.
	 * @return bool False.
	 */
	private function fail( \Throwable $e ): bool {
		$this->error = $e->getMessage();
		update_option(
			self::FAILED,
			array(
				'version' => self::SCHEMA_VERSION,
				'time'    => time(),
				'message' => $this->error,
			),
			false
		);
		return false;
	}

	/**
	 * A site migrated before the location was recorded, whose schema record still matches the configured database:
	 * record the location now, so a later switch to another database is seen as pending.
	 *
	 * @return void
	 */
	private function adoptPgsqlLocation(): void {
		$fingerprint = $this->pgsqlFingerprint();
		if ( '' === $fingerprint || '' !== (string) get_option( self::PGSQL_LOCATION_OPTION, '' ) || get_option( self::PGSQL_OPTION, '' ) !== $fingerprint ) {
			return;
		}
		$location = null !== $this->pgsqlLocation ? (string) ( $this->pgsqlLocation )() : \NFields\Backend\BackendFactory::pgsqlLocation();
		if ( '' !== $location ) {
			update_option( self::PGSQL_LOCATION_OPTION, $location, true );
		}
	}

	/**
	 * Run the PostgreSQL migrations when that backend is configured.
	 *
	 * @return void
	 */
	private function migratePgsql(): void {
		$fingerprint = $this->pgsqlFingerprint();
		if ( '' === $fingerprint ) {
			return;
		}
		if ( null !== $this->pgsqlMigrate ) {
			( $this->pgsqlMigrate )();
		} else {
			$migrator = \NFields\Backend\BackendFactory::migrator();
			if ( null !== $migrator ) {
				$migrator->assertScoped( is_multisite() ); // Before migrating: the scoping is useless on a network with such a role.
				$migrator->run();
			}
		}
		// Only after the migrator succeeded: a failure throws above and leaves the old fingerprint, so it is retried.
		update_option( self::PGSQL_OPTION, $fingerprint, true );
		$location = null !== $this->pgsqlLocation ? (string) ( $this->pgsqlLocation )() : \NFields\Backend\BackendFactory::pgsqlLocation();
		if ( '' !== $location ) {
			update_option( self::PGSQL_LOCATION_OPTION, $location, true );
		}
	}
}

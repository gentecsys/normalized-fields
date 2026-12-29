<?php
/**
 * Request-level and object-cache access to the stored definitions.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

use NFields\Backend\Pgsql\PgsqlUnavailableException;
use NFields\Install\Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the definition kinds that moved from `wp_options` to `nfields_definitions`.
 *
 * A request reads every active definition with one query (`DefinitionStore::allActive()`). With a persistent object cache
 * that result is kept under the store's version token, so an idle site pays no definitions query; every write clears the
 * cached token. Until a kind has been written to the table, its definitions are still read from the options of earlier
 * versions (`LEGACY`); the first write of that kind copies them over and deletes the options.
 */
final class DefinitionReader {

	/**
	 * Object cache group.
	 */
	public const GROUP = 'nfields_definitions';

	/**
	 * Options of earlier versions, by kind: the stored definitions and the autoloaded compiled copy.
	 */
	private const LEGACY = array(
		'post_type'    => array( 'nfields_post_types', 'nfields_post_types_compiled' ),
		'taxonomy'     => array( 'nfields_taxonomies', 'nfields_taxonomies_compiled' ),
		// These two never had an autoloaded compiled copy: the stored option itself is the signal.
		'collection'   => array( 'nfields_collections', '' ),
		'options_page' => array( 'nfields_options_pages', '' ),
	);

	/**
	 * Definitions come from the database.
	 */
	public const STATE_OK = 'ok';

	/**
	 * The backend is unreachable and the last-good copy is in use.
	 */
	public const STATE_SNAPSHOT = 'snapshot';

	/**
	 * The backend is unreachable and there is no copy: nothing is registered.
	 */
	public const STATE_NONE = 'none';

	/**
	 * Where this request's definitions came from, by blog id.
	 *
	 * @var array<int,string>
	 */
	private static array $state = array();

	/**
	 * Store used instead of the default one (tests simulate an outage with it).
	 *
	 * @var DefinitionStore|null
	 */
	private static ?DefinitionStore $store = null;

	/**
	 * Replaces the pending-schema check (tests).
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $pending = null;

	/**
	 * Active definitions read in this request, by blog id.
	 *
	 * @var array<int,array<string,array<string,array<string,mixed>>>>
	 */
	private static array $active = array();

	/**
	 * Every definition of a kind read in this request, by blog id then kind.
	 *
	 * @var array<int,array<string,array<string,array<string,mixed>>>>
	 */
	private static array $all = array();

	/**
	 * Active definitions of one kind.
	 *
	 * @param DefinitionKind $kind Kind.
	 * @return array<string,array<string,mixed>> Settings by key.
	 */
	public static function active( DefinitionKind $kind ): array {
		$blog = get_current_blog_id();
		if ( ! isset( self::$active[ $blog ] ) ) {
			self::$active[ $blog ] = self::loadActive();
		}
		$out = array();
		foreach ( self::$active[ $blog ][ $kind->value ] ?? array() as $key => $settings ) {
			$out[ (string) $key ] = $settings;
		}
		if ( array() === $out && self::STATE_OK === self::state() ) {
			foreach ( self::legacy( $kind ) as $key => $settings ) {
				if ( ! empty( $settings['active'] ) ) {
					$out[ $key ] = $settings;
				}
			}
		}
		return $out;
	}

	/**
	 * Every definition of one kind, active or not.
	 *
	 * @param DefinitionKind $kind       Kind.
	 * @param bool           $withActive Add the stored `active` column to each definition; false returns the settings exactly as saved.
	 * @return array<string,array<string,mixed>> Settings by key.
	 */
	public static function all( DefinitionKind $kind, bool $withActive = true ): array {
		$blog  = get_current_blog_id();
		$cache = $kind->value . ( $withActive ? '' : ':raw' );
		if ( isset( self::$all[ $blog ][ $cache ] ) ) {
			return self::$all[ $blog ][ $cache ];
		}
		$out = array();
		if ( self::schemaPending() ) {
			return $out;
		}
		try {
			foreach ( self::store()->all( $kind ) as $key => $row ) {
				$out[ $key ] = $withActive ? array( 'active' => $row['active'] ) + $row['settings'] : $row['settings'];
			}
		} catch ( PgsqlUnavailableException $e ) {
			// Read-only view from the last-good copy (active definitions only); writes refuse while the state is not ok.
			$copy = self::fallback( $blog );
			foreach ( $copy[ $kind->value ] ?? array() as $key => $settings ) {
				$out[ (string) $key ] = $withActive ? array( 'active' => true ) + $settings : $settings;
			}
			return $out;
		}
		if ( array() === $out ) {
			$out = self::legacy( $kind );
		}
		self::$all[ $blog ][ $cache ] = $out;
		return $out;
	}

	/**
	 * Make the table hold exactly these definitions of a kind. Rows that did not change are not written.
	 *
	 * @param DefinitionKind                    $kind Kind.
	 * @param array<string,array<string,mixed>> $defs Settings by key; `active` says whether a definition is on.
	 * @return bool False when a write was skipped or failed (schema behind, database error).
	 */
	public static function replace( DefinitionKind $kind, array $defs ): bool {
		$store = self::store();
		if ( self::schemaPending() ) {
			return false;
		}
		try {
			$current = $store->all( $kind );
		} catch ( PgsqlUnavailableException $e ) {
			self::fallback( get_current_blog_id() );
			return false;
		}
		$ok    = true;
		$wrote = false;
		foreach ( $defs as $key => $settings ) {
			$active = (bool) ( $settings['active'] ?? true );
			$old    = $current[ (string) $key ] ?? null;
			if ( null !== $old && $old['active'] === $active && wp_json_encode( $old['settings'] ) === wp_json_encode( $settings ) ) {
				continue;
			}
			$ok    = $store->put( $kind, (string) $key, $settings, $active ) && $ok;
			$wrote = true;
		}
		foreach ( array_diff_key( $current, $defs ) as $key => $_row ) {
			$ok    = $store->delete( $kind, (string) $key ) && $ok;
			$wrote = true;
		}
		self::forget();
		if ( $ok ) {
			foreach ( self::LEGACY[ $kind->value ] as $option ) {
				delete_option( $option );
			}
		}
		if ( $wrote ) {
			self::refreshSnapshot();
		}
		return $ok;
	}

	/**
	 * Create or replace one definition. Only its own row is written; a definition another request saved meanwhile stays.
	 *
	 * @param DefinitionKind      $kind     Kind.
	 * @param string              $key      Definition key.
	 * @param array<string,mixed> $settings Settings; `active` says whether it is on (default on).
	 * @return bool False when the write was skipped or failed.
	 */
	public static function put( DefinitionKind $kind, string $key, array $settings ): bool {
		return self::change( $kind, array( $key => $settings ) );
	}

	/**
	 * Delete one definition. Only its own row is deleted.
	 *
	 * @param DefinitionKind $kind Kind.
	 * @param string         $key  Definition key.
	 * @return bool False when it did not exist or the write failed.
	 */
	public static function remove( DefinitionKind $kind, string $key ): bool {
		return isset( self::all( $kind )[ $key ] ) && self::change( $kind, array(), array( $key ) );
	}

	/**
	 * Write and delete the named definitions and leave every other row alone. Definitions an earlier version kept in
	 * options are moved into the table first. Nothing is deleted when a write failed, so a rename cannot lose a definition.
	 *
	 * @param DefinitionKind                        $kind   Kind.
	 * @param array<int|string,array<string,mixed>> $put    Settings by key; `active` says whether a definition is on (default on).
	 * @param array<int,int|string>                 $remove Keys to delete.
	 * @return bool False when a write was skipped or failed (schema behind, backend unreachable, database error).
	 */
	public static function change( DefinitionKind $kind, array $put, array $remove = array() ): bool {
		self::all( $kind ); // The state is known after a read.
		if ( self::STATE_OK !== self::state() || self::schemaPending() ) {
			return false;
		}
		$store = self::store();
		$ok    = true;
		try {
			$legacy = self::legacy( $kind );
			if ( array() !== $legacy && array() === $store->all( $kind ) ) {
				$put   += array_diff_key( $legacy, array_flip( $remove ) );
				$remove = array_diff( $remove, array_keys( $legacy ) ); // These have no row yet: they are just not moved.
			}
			foreach ( $put as $key => $settings ) {
				$ok = $store->put( $kind, (string) $key, $settings, (bool) ( $settings['active'] ?? true ) ) && $ok;
			}
			foreach ( $ok ? $remove : array() as $key ) {
				$ok = $store->delete( $kind, (string) $key ) && $ok;
			}
		} catch ( PgsqlUnavailableException $e ) {
			self::forget();
			self::fallback( get_current_blog_id() );
			return false;
		}
		self::forget();
		if ( $ok ) {
			foreach ( array() !== $legacy ? self::LEGACY[ $kind->value ] : array() as $option ) {
				if ( '' !== $option ) {
					delete_option( $option );
				}
			}
		}
		self::refreshSnapshot();
		return $ok;
	}

	/**
	 * Answer the pending-schema check with a closure, or back to the real one with null. Forgets what was read.
	 *
	 * @param \Closure|null $check fn(): bool.
	 * @return void
	 */
	public static function useSchemaCheck( ?\Closure $check ): void {
		self::$pending = $check;
		self::forget();
	}

	/**
	 * Read through another store, or back to the default with null. Forgets what was read.
	 *
	 * @param DefinitionStore|null $store Store.
	 * @return void
	 */
	public static function useStore( ?DefinitionStore $store ): void {
		self::$store = $store;
		self::forget();
	}

	/**
	 * Drop what this request and the object cache hold, after a write or when a test changes the table directly.
	 *
	 * @return void
	 */
	public static function forget(): void {
		self::$active = array();
		self::$all    = array();
		self::$state  = array();
		wp_cache_delete( 'version', self::GROUP );
	}

	/**
	 * Whether PostgreSQL is configured but its tables have not been created. Reads then touch no table: there are no
	 * definitions yet, and the upgrade (activation, the admin button or `wp nfields upgrade`) is what creates them. The state
	 * stays `ok` so the legacy options of an earlier version are still read.
	 *
	 * @return bool
	 */
	private static function schemaPending(): bool {
		return null !== self::$pending ? (bool) ( self::$pending )() : Upgrader::pgsqlSchemaPending();
	}

	/**
	 * The store.
	 *
	 * @return DefinitionStore
	 */
	private static function store(): DefinitionStore {
		return self::$store ?? new DefinitionStore( nfields_db() );
	}

	/**
	 * Every active definition: from the object cache under the version token when there is one, else one query.
	 *
	 * @return array<string,array<string,array<string,mixed>>> By kind, then key: settings.
	 */
	private static function loadActive(): array {
		$blog = get_current_blog_id();
		if ( self::schemaPending() ) {
			return array();
		}
		try {
			$out = self::readActive();
		} catch ( PgsqlUnavailableException $e ) {
			return self::fallback( $blog );
		}
		self::$state[ $blog ] = self::STATE_OK;
		return $out;
	}

	/**
	 * Bring the last-good copy up to date from the database, or delete it where none is kept. Runs after a definitions
	 * write and after an upgrade; a read never writes it.
	 *
	 * @return void
	 */
	public static function refreshSnapshot(): void {
		if ( ! DefinitionSnapshot::enabled() ) {
			if ( false !== get_option( DefinitionSnapshot::OPTION, false ) ) {
				DefinitionSnapshot::delete();
			}
			return;
		}
		if ( ! Upgrader::isCurrent() || self::schemaPending() ) {
			return;
		}
		self::forget();
		try {
			DefinitionSnapshot::save( self::readActive() );
		} catch ( PgsqlUnavailableException $e ) {
			unset( $e ); // Down again: the copy stays as it was.
		}
		self::forget();
	}

	/**
	 * Where the definitions of the current site came from. Read after the first definitions read of the request.
	 *
	 * @return string One of the STATE_ constants.
	 */
	public static function state(): string {
		return self::$state[ get_current_blog_id() ] ?? self::STATE_OK;
	}

	/**
	 * The last-good copy, with the state set to say so.
	 *
	 * @param int $blog Blog id.
	 * @return array<string,array<string,array<string,mixed>>>
	 */
	private static function fallback( int $blog ): array {
		$copy                 = DefinitionSnapshot::load();
		self::$state[ $blog ] = null === $copy ? self::STATE_NONE : self::STATE_SNAPSHOT;
		$out                  = array();
		foreach ( $copy ?? array() as $kind => $rows ) {
			foreach ( $rows as $key => $settings ) {
				$out[ (string) $kind ][ (string) $key ] = $settings;
			}
		}
		return $out;
	}

	/**
	 * One read of every active definition.
	 *
	 * @return array<string,array<string,array<string,mixed>>>
	 * @throws PgsqlUnavailableException When the backend cannot be reached.
	 */
	private static function readActive(): array {
		$store      = self::store();
		$persistent = wp_using_ext_object_cache();
		$version    = '';
		if ( $persistent ) {
			$version = wp_cache_get( 'version', self::GROUP );
			if ( ! is_string( $version ) || '' === $version ) {
				$version = $store->version();
				wp_cache_set( 'version', $version, self::GROUP, HOUR_IN_SECONDS );
			}
			$hit = wp_cache_get( 'active:' . $version, self::GROUP );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}
		$out = array();
		foreach ( $store->allActive() as $kind => $rows ) {
			foreach ( $rows as $key => $row ) {
				$out[ $kind ][ $key ] = array( 'active' => true ) + $row['settings'];
			}
		}
		if ( $persistent && '' !== $version ) {
			wp_cache_set( 'active:' . $version, $out, self::GROUP, HOUR_IN_SECONDS );
		}
		return $out;
	}

	/**
	 * Definitions an earlier version kept in `wp_options`. Costs nothing once those options are gone: the compiled copy is
	 * autoloaded, so its absence is known without a query.
	 *
	 * @param DefinitionKind $kind Kind.
	 * @return array<string,array<string,mixed>> Settings by key.
	 */
	private static function legacy( DefinitionKind $kind ): array {
		$names = self::LEGACY[ $kind->value ];
		if ( '' !== $names[1] && ! array_key_exists( $names[1], wp_load_alloptions() ) ) {
			return array();
		}
		$raw = get_option( $names[0], array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $def ) {
			if ( is_array( $def ) ) {
				$out[ (string) $key ] = $def;
			}
		}
		return $out;
	}
}

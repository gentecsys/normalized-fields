<?php
/**
 * Stored values and the field map in the site's persistent object cache.
 *
 * @package NF
 */

namespace NFields\Storage;

use NFields\Backend\BackendInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps what Store::primeMany() and FieldMap read between requests, on sites with a persistent object cache only. The
 * tables stay the source: entries expire after an hour and can be dropped at any time.
 *
 * A write leaves a marker in the object's place after it committed. Entries are only ever added, never overwritten, so a
 * request that read the old value just before cannot put it back while the marker is there. Changes that touch many
 * objects at once give the site a new version, and an entry of another version counts as missing.
 */
final class ValueCache {

	private const GROUP = 'nfields_values';

	/**
	 * Seconds an entry is kept.
	 */
	private const TTL = 3600;

	/**
	 * Seconds nothing is added after a write: longer than the write's transaction and any request that began before it.
	 */
	private const HOLD = 60;

	/**
	 * What a write leaves in place of an entry.
	 */
	private const MARKER = 'changed';

	/**
	 * Site version by blog ID, as read this request.
	 *
	 * @var array<int,string>
	 */
	private static array $versions = array();

	/**
	 * The field map's entry when it came along with values: "blog|key" => entry.
	 *
	 * @var array<string,mixed>
	 */
	private static array $along = array();

	/**
	 * When this request last marked an entry: "blog|key" => time.
	 *
	 * @var array<string,int>
	 */
	private static array $marked = array();

	/**
	 * Whether values are kept between requests.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) || ! wp_using_ext_object_cache() ) {
			return false;
		}
		/**
		 * Whether NF keeps stored values and the field map in the persistent object cache.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'nfields/cache/values', true ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * The rows of `nfields_fields`.
	 *
	 * @param BackendInterface $db Backend.
	 * @return array<int,array<string,mixed>>|null Null when not cached.
	 */
	public static function fields( BackendInterface $db ): ?array {
		if ( ! self::enabled() ) {
			return null;
		}
		$key  = self::fieldsKey( $db );
		$memo = get_current_blog_id() . '|' . $key;
		if ( array_key_exists( $memo, self::$along ) ) {
			$entry = self::$along[ $memo ];
			unset( self::$along[ $memo ] );
		} else {
			$found = wp_cache_get_multiple( array( 'version', $key ), self::GROUP );
			$entry = $found[ $key ] ?? false;
			self::know( $found );
		}
		return self::open( $entry, $key );
	}

	/**
	 * Keep the rows of `nfields_fields`.
	 *
	 * @param BackendInterface               $db   Backend.
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @return void
	 */
	public static function keepFields( BackendInterface $db, array $rows ): void {
		if ( self::enabled() ) {
			self::add( self::fieldsKey( $db ), $rows );
		}
	}

	/**
	 * Stored rows of objects.
	 *
	 * @param BackendInterface $db   Backend.
	 * @param ObjectType       $type Object type.
	 * @param int[]            $ids  Object IDs.
	 * @return array<int,array<string,array<int,array<int,array<string,mixed>>>>> Rows by table and field ID, for the objects found.
	 */
	public static function values( BackendInterface $db, ObjectType $type, array $ids ): array {
		if ( array() === $ids || ! self::enabled() ) {
			return array();
		}
		$keys = array();
		foreach ( $ids as $id ) {
			$keys[ self::key( $db, $type, $id ) ] = $id;
		}
		$blog  = get_current_blog_id();
		$first = ! isset( self::$versions[ $blog ] ); // The first read of a request takes the version and the field map along.
		$field = self::fieldsKey( $db );
		$found = wp_cache_get_multiple( $first ? array( 'version', $field, ...array_keys( $keys ) ) : array_keys( $keys ), self::GROUP );
		if ( $first ) {
			self::know( $found );
			self::$along[ $blog . '|' . $field ] = $found[ $field ] ?? false;
			unset( $found['version'], $found[ $field ] );
		}
		$out = array();
		foreach ( $found as $key => $entry ) {
			$rows = self::open( $entry, (string) $key );
			if ( null !== $rows ) {
				$out[ $keys[ $key ] ] = $rows;
			}
		}
		return $out;
	}

	/**
	 * Keep the stored rows of an object just read from the database.
	 *
	 * @param BackendInterface                                        $db   Backend.
	 * @param ObjectType                                              $type Object type.
	 * @param int                                                     $id   Object ID.
	 * @param array<string,array<int,array<int,array<string,mixed>>>> $rows Rows by table and field ID.
	 * @return void
	 */
	public static function keepValues( BackendInterface $db, ObjectType $type, int $id, array $rows ): void {
		if ( self::enabled() ) {
			self::add( self::key( $db, $type, $id ), $rows );
		}
	}

	/**
	 * An object's values changed. Call it after the write.
	 *
	 * @param BackendInterface $db   Backend.
	 * @param ObjectType       $type Object type.
	 * @param int              $id   Object ID.
	 * @return void
	 */
	public static function changed( BackendInterface $db, ObjectType $type, int $id ): void {
		self::mark( self::key( $db, $type, $id ) );
	}

	/**
	 * A field was registered or renamed: the values stay as they are.
	 *
	 * @param BackendInterface $db Backend.
	 * @return void
	 */
	public static function fieldsChanged( BackendInterface $db ): void {
		self::mark( self::fieldsKey( $db ) );
	}

	/**
	 * Fields or values changed in bulk: drop everything of the site.
	 *
	 * @param BackendInterface $db Backend.
	 * @return void
	 */
	public static function reset( BackendInterface $db ): void {
		if ( self::enabled() ) {
			$version = bin2hex( random_bytes( 8 ) );
			wp_cache_set( 'version', $version, self::GROUP );
			self::$versions[ get_current_blog_id() ] = $version;
			self::mark( self::fieldsKey( $db ) );
		}
		/**
		 * Fires when values of many objects changed at once: a field changed type or was removed, the storage was upgraded
		 * or copied. A cache built from field values should be emptied.
		 */
		do_action( 'nfields/cache/reset' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Forget what this request knows (a new request scope).
	 *
	 * @return void
	 */
	public static function forget(): void {
		self::$versions = array();
		self::$marked   = array();
		self::$along    = array();
	}

	/**
	 * Take the site's version from what was read.
	 *
	 * @param array<string,mixed> $found Entries by key.
	 * @return void
	 */
	private static function know( array $found ): void {
		if ( is_string( $found['version'] ?? null ) ) {
			self::$versions[ get_current_blog_id() ] = $found['version'];
		}
	}

	/**
	 * The site's version, made when there is none.
	 *
	 * @return string
	 */
	private static function version(): string {
		$blog = get_current_blog_id();
		if ( ! isset( self::$versions[ $blog ] ) ) {
			$version = wp_cache_get( 'version', self::GROUP );
			if ( ! is_string( $version ) ) {
				$version = bin2hex( random_bytes( 8 ) );
				if ( ! wp_cache_add( 'version', $version, self::GROUP ) ) {
					$other   = wp_cache_get( 'version', self::GROUP, true ); // Another request was first.
					$version = is_string( $other ) ? $other : $version;
				}
			}
			self::$versions[ $blog ] = $version;
		}
		return self::$versions[ $blog ];
	}

	/**
	 * What an entry holds. One of another version is removed, so the next request can add a new one.
	 *
	 * @param mixed  $entry Entry, false when missing.
	 * @param string $key   Its key.
	 * @return array<mixed>|null Null when missing, marked or of another version.
	 */
	private static function open( mixed $entry, string $key ): ?array {
		if ( ! is_string( $entry ) || self::MARKER === $entry ) {
			return null;
		}
		$data = json_decode( $entry, true );
		if ( is_array( $data ) && self::version() === ( $data[0] ?? null ) && is_array( $data[1] ?? null ) ) {
			return $data[1];
		}
		wp_cache_delete( $key, self::GROUP );
		return null;
	}

	/**
	 * Add an entry, unless there is one or a marker.
	 *
	 * @param string       $key  Key.
	 * @param array<mixed> $rows Rows.
	 * @return void
	 */
	private static function add( string $key, array $rows ): void {
		$entry = wp_json_encode( array( self::version(), $rows ) );
		if ( is_string( $entry ) ) {
			wp_cache_add( $key, $entry, self::GROUP, self::TTL ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined
		}
	}

	/**
	 * Leave a marker in the place of an entry. Once is enough for a request's further writes while it lasts.
	 *
	 * @param string $key Key.
	 * @return void
	 */
	private static function mark( string $key ): void {
		if ( ! self::enabled() ) {
			return;
		}
		$memo = get_current_blog_id() . '|' . $key;
		unset( self::$along[ $memo ] );
		if ( time() - ( self::$marked[ $memo ] ?? 0 ) < self::HOLD / 2 ) {
			return;
		}
		wp_cache_set( $key, self::MARKER, self::GROUP, self::HOLD ); // phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.LowCacheTime
		self::$marked[ $memo ] = time();
	}

	/**
	 * Key of the field map.
	 *
	 * @param BackendInterface $db Backend.
	 * @return string
	 */
	private static function fieldsKey( BackendInterface $db ): string {
		return 'fields:' . $db->name();
	}

	/**
	 * Key of an object.
	 *
	 * @param BackendInterface $db   Backend.
	 * @param ObjectType       $type Object type.
	 * @param int              $id   Object ID.
	 * @return string
	 */
	private static function key( BackendInterface $db, ObjectType $type, int $id ): string {
		return $db->name() . ':' . $type->value . ':' . $id;
	}
}

<?php
/**
 * Definitions whose registration moved into theme or plugin code.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

use NFields\Admin\OptionsPageRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * One option holds a record per item (kind => key => record) that was exported as PHP and marked "Registered in code". NF keeps the stored
 * definition but stops registering it, so the type is never registered twice. When no code registered the item by the end of `init`, the
 * registrars register it themselves as a fallback and the item reports `missing`, so removing the theme code never loses a type.
 */
final class CodeRegistrations {

	/**
	 * Option holding the records.
	 */
	public const OPTION = 'nfields_code_registered';

	/**
	 * Option holding the exported snapshots (not autoloaded; only the report reads it).
	 */
	public const SNAPSHOTS = 'nfields_code_snapshots';

	/**
	 * Records read in this request.
	 *
	 * @var array<string,array<string,array<string,mixed>>>|null
	 */
	private static ?array $memo = null;

	/**
	 * Items a registrar had to register itself in this request, as `kind:key`.
	 *
	 * @var array<string,bool>
	 */
	private static array $fallback = array();

	/**
	 * Constructor.
	 *
	 * @param Bundle              $bundle Reads the stored definitions.
	 * @param OptionsPageRegistry $pages  Options pages, to see which were added in code.
	 */
	public function __construct( private readonly Bundle $bundle, private readonly OptionsPageRegistry $pages ) {}

	/**
	 * Whether an item is marked as registered in code.
	 *
	 * @param string $kind Bundle kind.
	 * @param string $key  Key or slug.
	 * @return bool
	 */
	public static function marked( string $kind, string $key ): bool {
		return isset( self::records()[ $kind ][ $key ] );
	}

	/**
	 * Forget what this request read or did (tests).
	 *
	 * @return void
	 */
	public static function forget(): void {
		self::$memo     = null;
		self::$fallback = array();
	}

	/**
	 * Note that a registrar registered a marked item because no code did.
	 *
	 * @param string $kind Bundle kind.
	 * @param string $key  Key.
	 * @return void
	 */
	public static function fellBack( string $kind, string $key ): void {
		self::$fallback[ $kind . ':' . $key ] = true;
	}

	/**
	 * Mark items as registered in code and keep a snapshot, so a later change shows as a difference.
	 *
	 * @param array<string,string[]> $selection Kind => keys; an empty list takes every item of the kind.
	 * @param string                 $domain    Text domain of the exported code.
	 * @return array<int,array{kind:string,key:string}> The items marked.
	 */
	public function mark( array $selection, string $domain ): array {
		$records   = self::records();
		$snapshots = self::snapshots();
		$moved     = array();
		foreach ( array_keys( Bundle::KINDS ) as $kind ) {
			if ( array() !== $selection && ! isset( $selection[ $kind ] ) ) {
				continue;
			}
			$exported = $this->bundle->export( array( $kind => (array) ( $selection[ $kind ] ?? array() ) ) );
			$name     = Bundle::KINDS[ $kind ];
			foreach ( (array) ( $exported[ $kind ] ?? array() ) as $item ) {
				$key = (string) ( $item[ $name ] ?? '' );
				if ( '' === $key ) {
					continue;
				}
				$records[ $kind ][ $key ]   = array(
					'since'  => time(),
					'by'     => get_current_user_id(),
					'domain' => $domain,
				);
				$snapshots[ $kind ][ $key ] = $item;
				$moved[]                    = array(
					'kind' => $kind,
					'key'  => $key,
				);
			}
		}
		if ( array() !== $moved ) {
			update_option( self::SNAPSHOTS, $snapshots, false );
			self::save( $records );
		}
		return $moved;
	}

	/**
	 * Let NF register items again.
	 *
	 * @param array<string,string[]> $selection Kind => keys.
	 * @return array<int,array{kind:string,key:string}> The items taken back.
	 */
	public function takeBack( array $selection ): array {
		$records   = self::records();
		$snapshots = self::snapshots();
		$back      = array();
		foreach ( $selection as $kind => $keys ) {
			foreach ( (array) $keys as $key ) {
				if ( isset( $records[ $kind ][ $key ] ) ) {
					unset( $records[ $kind ][ $key ], $snapshots[ $kind ][ $key ] );
					$back[] = array(
						'kind' => (string) $kind,
						'key'  => (string) $key,
					);
				}
			}
		}
		if ( array() !== $back ) {
			update_option( self::SNAPSHOTS, array_filter( $snapshots ), false );
			self::save( array_filter( $records ) );
		}
		return $back;
	}

	/**
	 * State of every marked item.
	 *
	 * `status` is `confirmed` (code registered it), `missing` (no code did; NF registers it as a fallback) or `unknown` (not registered, for
	 * example while the item is inactive). `changed` names the settings that differ from the exported code; `stored` is false when the
	 * definition was deleted.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function report(): array {
		$out       = array();
		$snapshots = self::snapshots();
		foreach ( self::records() as $kind => $items ) {
			foreach ( $items as $key => $record ) {
				$current = $this->bundle->item( (string) $kind, (string) $key );
				$out[]   = array(
					'kind'    => (string) $kind,
					'key'     => (string) $key,
					'status'  => $this->status( (string) $kind, (string) $key ),
					'since'   => (int) ( $record['since'] ?? 0 ),
					'by'      => (int) ( $record['by'] ?? 0 ),
					'domain'  => (string) ( $record['domain'] ?? '' ),
					'stored'  => null !== $current,
					'changed' => null === $current ? array() : Bundle::diff( (array) ( $snapshots[ $kind ][ $key ] ?? array() ), $current ),
				);
			}
		}
		return $out;
	}

	/**
	 * Whether code registered a marked item.
	 *
	 * @param string $kind Bundle kind.
	 * @param string $key  Key or slug.
	 * @return string `confirmed`, `missing` or `unknown`.
	 */
	public function status( string $kind, string $key ): string {
		if ( 'options_pages' === $kind ) {
			// A page added in code replaces the stored one, so nothing is registered twice either way.
			$page = $this->pages->all()[ $key ] ?? null;
			return null !== $page && 'code' === ( $page['source'] ?? '' ) ? 'confirmed' : 'missing';
		}
		if ( isset( self::$fallback[ $kind . ':' . $key ] ) ) {
			return 'missing';
		}
		$exists = 'post_types' === $kind ? post_type_exists( $key ) : taxonomy_exists( $key );
		return $exists ? 'confirmed' : 'unknown';
	}

	/**
	 * The records.
	 *
	 * @return array<string,array<string,array<string,mixed>>>
	 */
	private static function records(): array {
		if ( null === self::$memo ) {
			// From the autoloaded options: get_option() on a missing option costs a query per request without a persistent object cache.
			$loaded  = wp_load_alloptions();
			$records = $loaded[ self::OPTION ] ?? array();
			if ( is_string( $records ) ) {
				$records = is_serialized( $records ) ? @unserialize( trim( $records ), array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Arrays only, never objects.
			}
			self::$memo = is_array( $records ) ? $records : array();
		}
		return self::$memo;
	}

	/**
	 * The exported snapshots.
	 *
	 * @return array<string,array<string,array<string,mixed>>>
	 */
	private static function snapshots(): array {
		$snapshots = get_option( self::SNAPSHOTS, array() );
		return is_array( $snapshots ) ? $snapshots : array();
	}

	/**
	 * Save the records (autoloaded: the registrars read them on every request).
	 *
	 * @param array<string,array<string,array<string,mixed>>> $records Records.
	 * @return void
	 */
	private static function save( array $records ): void {
		self::$memo = $records;
		update_option( self::OPTION, $records, true );
	}
}

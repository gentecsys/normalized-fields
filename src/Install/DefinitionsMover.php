<?php
/**
 * Upgrade step: copy definitions out of `wp_options` into `nfields_definitions`.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Install;

use NFields\Backend\BackendInterface;
use NFields\Definitions\DefinitionKind;
use NFields\Definitions\DefinitionStore;

defined( 'ABSPATH' ) || exit;

/**
 * Moves the collections, post types, taxonomies and options pages that earlier versions kept in options.
 *
 * Every definition is copied, then read back and compared; only when all of them arrived are the options deleted
 * (the stored option, the compiled copy and the rewrite-flush flag). A failure throws, so the upgrade is recorded as
 * failed, the options stay and the next run starts again. A definition already in the table is kept as it is, so a
 * second run, or a run after a half-finished one, is safe.
 */
final class DefinitionsMover {

	/**
	 * Options of earlier versions, by kind: the stored definitions first, then what is deleted with them.
	 */
	private const OPTIONS = array(
		'collection'   => array( 'nfields_collections' ),
		'post_type'    => array( 'nfields_post_types', 'nfields_post_types_compiled', 'nfields_post_types_flush' ),
		'taxonomy'     => array( 'nfields_taxonomies', 'nfields_taxonomies_compiled', 'nfields_taxonomies_flush' ),
		'options_page' => array( 'nfields_options_pages' ),
	);

	/**
	 * Constructor.
	 *
	 * @param BackendInterface|null $db Backend; defaults to nfields_db().
	 */
	public function __construct( private ?BackendInterface $db = null ) {}

	/**
	 * Copy, verify, then delete the options.
	 *
	 * @return int Number of definitions copied into the table in this run.
	 * @throws \RuntimeException When a definition could not be written or does not read back the same.
	 */
	public function run(): int {
		// The schema version is still the old one while the upgrade runs, so the store must not refuse the write.
		$store  = new DefinitionStore( $this->db ?? nfields_db(), static fn(): bool => true );
		$copied = 0;
		$moved  = array();
		$keys   = array();
		foreach ( self::OPTIONS as $kind => $names ) {
			$legacy = $this->legacy( $names[0] );
			if ( array() === $legacy ) {
				continue;
			}
			$enum = DefinitionKind::from( $kind );
			$rows = $store->all( $enum );
			foreach ( $legacy as $key => $settings ) {
				$keys[ $kind ][ $key ] = true;
				if ( isset( $rows[ $key ] ) ) {
					continue; // Already in the table (an earlier run): the table is newer than the option.
				}
				if ( ! $store->put( $enum, $key, $settings, (bool) ( $settings['active'] ?? true ), 0 ) ) {
					throw new \RuntimeException( esc_html( sprintf( 'Could not move the %s definition "%s" into nfields_definitions.', $kind, $key ) ) );
				}
				$moved[ $kind ][ $key ] = $settings;
				++$copied;
			}
		}
		foreach ( $keys as $kind => $present ) {
			$rows = $store->all( DefinitionKind::from( $kind ) );
			foreach ( array_keys( $present ) as $key ) {
				if ( ! isset( $rows[ $key ] ) ) {
					throw new \RuntimeException( esc_html( sprintf( 'The %s definition "%s" is missing from nfields_definitions after the move.', $kind, $key ) ) );
				}
				if ( isset( $moved[ $kind ][ $key ] ) && wp_json_encode( $rows[ $key ]['settings'] ) !== wp_json_encode( $moved[ $kind ][ $key ] ) ) {
					throw new \RuntimeException( esc_html( sprintf( 'The %s definition "%s" does not read back the same from nfields_definitions.', $kind, $key ) ) );
				}
			}
		}
		foreach ( self::OPTIONS as $names ) {
			foreach ( $names as $name ) {
				delete_option( $name );
			}
		}
		\NFields\Definitions\DefinitionReader::forget();
		return $copied;
	}

	/**
	 * Whether any definition option is still stored.
	 *
	 * @return bool
	 */
	public static function pending(): bool {
		foreach ( self::OPTIONS as $names ) {
			if ( false !== get_option( $names[0], false ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Where each kind lives, for the Health screen.
	 *
	 * @return array<string,string[]> `table`: kinds with rows in the table; `options`: option names still holding definitions.
	 */
	public static function locations(): array {
		$out = array(
			'table'   => array(),
			'options' => array(),
		);
		foreach ( self::OPTIONS as $kind => $names ) {
			if ( false !== get_option( $names[0], false ) ) {
				$out['options'][] = $names[0];
			}
			try {
				if ( Upgrader::isCurrent() && array() !== ( new DefinitionStore( nfields_db() ) )->all( DefinitionKind::from( $kind ) ) ) {
					$out['table'][] = $kind;
				}
			} catch ( \NFields\Backend\Pgsql\PgsqlUnavailableException $e ) {
				break; // Backend down: Health reports it through the definitions source.
			}
		}
		return $out;
	}

	/**
	 * Definitions of one option, as arrays by key.
	 *
	 * @param string $option Option name.
	 * @return array<string,array<string,mixed>>
	 */
	private function legacy( string $option ): array {
		wp_cache_delete( $option, 'options' );
		$raw = get_option( $option, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $def ) {
			if ( is_array( $def ) ) {
				$out[ (string) $key ] = $def;
			}
		}
		return $out;
	}
}

<?php
/**
 * Finds the fields that theme and plugin code reads from wp_postmeta with raw SQL.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Raw SQL on `wp_postmeta` cannot be intercepted, so such code misses a value once NF stops writing meta rows. In every
 * file with raw SQL the strings are searched for field names. A name that only happens to be the same is reported too:
 * a needless question is better than a missed reader. Only reads files.
 */
final class PostmetaReaders {

	/**
	 * Transient holding the last result.
	 */
	public const CACHE = 'nfields_postmeta_readers';

	/**
	 * Field types whose values are kept under names that start with the field's own.
	 */
	private const COMPOSITE = array( 'repeater', 'group', 'clone' );

	/**
	 * Places listed per field, and files listed without a field.
	 */
	private const MAX_PLACES = 10;
	private const MAX_FILES  = 50;

	/**
	 * Constructor.
	 *
	 * @param array<string,string>|null $roots   Label => directory or file to search; null for the active theme and plugins.
	 * @param RawSqlScanner             $scanner Raw SQL scanner.
	 */
	public function __construct( private readonly ?array $roots = null, private readonly RawSqlScanner $scanner = new RawSqlScanner() ) {}

	/**
	 * Search the code for fields.
	 *
	 * @param array<string,string> $fields Field name => type, top-level fields only.
	 * @param bool                 $fresh  Search again instead of using a result of the last ten minutes.
	 * @return array{fields:array<string,string[]>,other:string[],other_total:int} Places ("file:line") per field name, and
	 *                                                                             files with raw SQL that name no field.
	 */
	public function find( array $fields, bool $fresh = false ): array {
		$roots  = $this->roots ?? self::activeCode();
		$hash   = md5( (string) wp_json_encode( array( $fields, $roots ) ) );
		$cached = $fresh ? false : get_transient( self::CACHE );
		if ( is_array( $cached ) && ( $cached['hash'] ?? '' ) === $hash ) {
			return $cached['found'];
		}
		$found = array();
		$other = array();
		foreach ( $roots as $label => $path ) {
			foreach ( $this->files( $path ) as $file => $lines ) {
				$name = '' === $file ? $label : $label . '/' . $file;
				$hits = array() === $lines ? array() : $this->names( '' === $file ? $path : $path . '/' . $file, $fields );
				foreach ( $hits as $field => $at ) {
					foreach ( $at as $line ) {
						$found[ $field ][] = $name . ':' . $line;
					}
				}
				if ( array() === $hits ) {
					$other[] = array() === $lines ? $name . ' (could not be read)' : $name . ':' . $lines[0];
				}
			}
		}
		$result = array(
			'fields'      => array_map( static fn( array $places ): array => array_slice( $places, 0, self::MAX_PLACES ), $found ),
			'other'       => array_slice( $other, 0, self::MAX_FILES ),
			'other_total' => count( $other ),
		);
		set_transient(
			self::CACHE,
			array(
				'hash'  => $hash,
				'found' => $result,
			),
			10 * MINUTE_IN_SECONDS
		);
		return $result;
	}

	/**
	 * The code that runs on this site: active theme, its parent, active plugins and must-use plugins. NF and ACF
	 * itself are left out.
	 *
	 * @return array<string,string> Label => directory or file.
	 */
	public static function activeCode(): array {
		$out = array();
		foreach ( array( get_stylesheet_directory(), get_template_directory() ) as $dir ) {
			$out[ 'themes/' . basename( $dir ) ] = $dir;
		}
		$plugins = wp_get_active_and_valid_plugins();
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, wp_get_active_network_plugins() );
		}
		foreach ( $plugins as $file ) {
			if ( in_array( basename( $file ), array( 'normalized-fields.php', 'acf.php', 'secure-custom-fields.php' ), true ) ) {
				continue;
			}
			$path = untrailingslashit( dirname( $file ) );
			if ( untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) ) === wp_normalize_path( $path ) ) {
				$path = $file; // A plugin of one file.
			}
			$out[ 'plugins/' . basename( $path ) ] = $path;
		}
		if ( is_dir( WPMU_PLUGIN_DIR ) ) {
			$out['mu-plugins'] = WPMU_PLUGIN_DIR;
		}
		return $out;
	}

	/**
	 * Files with raw SQL on postmeta.
	 *
	 * @param string $path Directory or file.
	 * @return array<string,int[]> Path below $path ('' for the file itself) => lines; no lines when it could not be read.
	 */
	private function files( string $path ): array {
		if ( is_file( $path ) ) {
			$code  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$lines = false === $code ? array() : $this->scanner->scanSource( $code );
			return false !== $code && array() === $lines ? array() : array( '' => $lines );
		}
		try {
			return $this->scanner->scanDirectory( $path );
		} catch ( \UnexpectedValueException $e ) {
			return array( '' => array() );
		}
	}

	/**
	 * Field names in the strings of a file.
	 *
	 * @param string               $path   File.
	 * @param array<string,string> $fields Field name => type.
	 * @return array<string,int[]> Field name => lines.
	 */
	private function names( string $path, array $fields ): array {
		$code = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$out  = array();
		foreach ( self::strings( $code ) as [ $text, $line ] ) {
			if ( ! preg_match_all( '/[A-Za-z0-9_-]+/', $text, $words, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $words[0] as [ $word, $offset ] ) {
				$field = self::match( $word, $fields );
				if ( null !== $field ) {
					$out[ $field ][] = $line + substr_count( $text, "\n", 0, $offset );
				}
			}
		}
		return array_map( static fn( array $lines ): array => array_values( array_unique( $lines ) ), $out );
	}

	/**
	 * The strings of a source file with their lines; the whole source where PHP has no tokenizer.
	 *
	 * @param string $code Source.
	 * @return array<int,array{0:string,1:int}>
	 */
	private static function strings( string $code ): array {
		if ( ! function_exists( 'token_get_all' ) ) {
			return array( array( $code, 1 ) );
		}
		$out = array();
		foreach ( token_get_all( $code ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ), true ) ) {
				$out[] = array( $token[1], $token[2] );
			}
		}
		return $out;
	}

	/**
	 * The field a word in a string stands for: its name, ACF's reference `_name`, or a name below a Series or group
	 * (`hours_0_day`, `hours_` before a placeholder).
	 *
	 * @param string               $word   Word.
	 * @param array<string,string> $fields Field name => type.
	 * @return string|null
	 */
	private static function match( string $word, array $fields ): ?string {
		foreach ( array_unique( array( $word, ltrim( $word, '_' ) ) ) as $name ) {
			if ( isset( $fields[ $name ] ) ) {
				return $name;
			}
			$cut = strrpos( $name, '_' );
			while ( false !== $cut && $cut > 0 ) {
				$name = substr( $name, 0, $cut );
				if ( in_array( $fields[ $name ] ?? '', self::COMPOSITE, true ) ) {
					return $name;
				}
				$cut = strrpos( $name, '_' );
			}
		}
		return null;
	}
}

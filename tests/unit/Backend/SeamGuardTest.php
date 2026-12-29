<?php
/**
 * Backend seam guard: NF tables are reached only through the backend adapter (ADR-0009).
 *
 * @package NF
 */

use PHPUnit\Framework\TestCase;

/**
 * Static scan of src/: no $wpdb statement outside the adapter names an NF table. A heuristic: it sees only statements that name the table themselves.
 */
class SeamGuardTest extends TestCase {

	/**
	 * Files that may use $wpdb on NF tables: the adapter, and the installer until the schema moves behind the adapter.
	 *
	 * @var string[]
	 */
	private const ALLOWED = array( 'Backend/', 'Install/Schema.php' );

	/**
	 * Every $wpdb statement in src/ outside the allowed files, as "file: statement".
	 *
	 * @return string[]
	 */
	private function wpdbStatements(): array {
		$root = dirname( __DIR__, 3 ) . '/src';
		$out  = array();
		$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			foreach ( self::ALLOWED as $allowed ) {
				if ( str_starts_with( $rel, $allowed ) ) {
					continue 2;
				}
			}
			$code = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( preg_match_all( '/\$wpdb\s*->\s*(?:prepare|get_results|get_var|get_col|get_row|query|insert|update|delete|replace)\b[^;]*;/s', $code, $m ) ) {
				foreach ( $m[0] as $statement ) {
					$out[] = $rel . ': ' . preg_replace( '/\s+/', ' ', $statement );
				}
			}
		}
		return $out;
	}

	/**
	 * No $wpdb statement names an NF table, asks the adapter for a table name, or uses the adapter.
	 */
	public function test_wpdb_never_touches_nfields_tables(): void {
		$found = $this->wpdbStatements();
		$this->assertNotEmpty( $found, 'The scan found no $wpdb statements, so it is not scanning.' );
		$bad = array_filter(
			$found,
			static fn( string $s ): bool => 1 === preg_match( '/\bnfields_[a-z_]+|->table\(|nfields_db\(\)|\$this->db\b|\$db->/', $s )
		);
		$this->assertSame( array(), array_values( $bad ) );
	}

	/**
	 * Folders whose files may hold any MySQL-only SQL text, with the reason.
	 *
	 * @var array<string,string>
	 */
	private const MYSQL_ONLY_DIRS = array(
		'Backend/' => 'the MySQL adapter and dialects',
	);

	/**
	 * Single MySQL-only constructs allowed in one file, as "file: construct", with the reason. The rest of the file is still checked.
	 *
	 * @var array<string,string>
	 */
	private const MYSQL_ONLY_USES = array(
		'Core/Jobs/JobRunner.php: INSERT IGNORE'    => 'core wp_options through $wpdb',
		'Query/QueryContext.php: SHOW FULL COLUMNS' => 'core posts collation through $wpdb, MySQL path only',
		'Install/Migrations/M005WidenDecimals.php: information_schema' => 'MySQL-only migration',
		'Install/Migrations/M011PivotKeysByObject.php: information_schema' => 'MySQL-only migration',
		'Install/PrefixMove.php: SHOW COLUMNS'      => 'MySQL side of the rename; PgsqlPrefixMove does the other',
		'Install/PrefixMove.php: SHOW TABLES'       => 'MySQL side of the rename; PgsqlPrefixMove does the other',
	);

	/**
	 * SQL text in string literals of src/ outside the dialect uses no MySQL-only construct.
	 */
	public function test_no_mysql_only_sql_outside_the_dialect(): void {
		$root    = dirname( __DIR__, 3 ) . '/src';
		$pattern = '/INSERT\s+IGNORE|ON\s+DUPLICATE\s+KEY|GROUP_CONCAT|\b(?:FORCE|USE|IGNORE)\s+INDEX\b|STRAIGHT_JOIN|SQL_CALC_FOUND_ROWS|FOUND_ROWS\s*\(|\bSHOW\s+(?:FULL\s+)?(?:COLUMNS|TABLES|INDEX|CREATE|VARIABLES|STATUS)|information_schema|REPLACE\s+INTO|GET_LOCK|RELEASE_LOCK|MAX_EXECUTION_TIME|(?-i:\bFIELD\s*\()|\bLIMIT\s+\d+\s*,\s*\d+|\bIFNULL\s*\(/i';
		$scanned = 0;
		$bad     = array();
		$used    = array();
		$it      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			foreach ( array_keys( self::MYSQL_ONLY_DIRS ) as $dir ) {
				if ( str_starts_with( $rel, $dir ) ) {
					continue 2;
				}
			}
			++$scanned;
			$tokens = token_get_all( (string) file_get_contents( $file->getPathname() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			foreach ( $tokens as $t ) {
				if ( ! is_array( $t ) || ! in_array( $t[0], array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ), true ) || ! preg_match_all( $pattern, $t[1], $m ) ) {
					continue;
				}
				foreach ( $m[0] as $construct ) {
					$use = $rel . ': ' . preg_replace( '/\s+/', ' ', $construct );
					if ( isset( self::MYSQL_ONLY_USES[ $use ] ) ) {
						$used[ $use ] = true;
						continue;
					}
					$bad[] = $rel . ':' . $t[2] . ': ' . $construct;
				}
			}
		}
		$this->assertGreaterThan( 50, $scanned, 'The scan is not scanning.' );
		foreach ( array_keys( self::MYSQL_ONLY_DIRS ) as $dir ) {
			$this->assertDirectoryExists( $root . '/' . $dir, "Allowed folder {$dir} does not exist." );
		}
		$this->assertSame( array(), array_values( array_diff( array_keys( self::MYSQL_ONLY_USES ), array_keys( $used ) ) ), 'Allowed uses no longer found: remove them.' );
		$this->assertSame( array(), $bad );
	}
}

<?php
/**
 * Backend seam guard: NF tables are reached only through the backend adapter (ADR-0009).
 *
 * @package NF
 */

use PHPUnit\Framework\TestCase;

/**
 * Static scan of src/: no $wpdb statement outside the adapter names an NF table.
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
			$code = (string) file_get_contents( $file->getPathname() );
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
	public function test_wpdb_never_touches_nf_tables(): void {
		$found = $this->wpdbStatements();
		$this->assertNotEmpty( $found, 'The scan found no $wpdb statements, so it is not scanning.' );
		$bad = array_filter(
			$found,
			static fn( string $s ): bool => 1 === preg_match( '/\bnf_[a-z_]+|->table\(|nf_db\(\)|\$this->db\b|\$db->/', $s )
		);
		$this->assertSame( array(), array_values( $bad ) );
	}

	/**
	 * The pivot's title collation is read through the adapter, not $wpdb.
	 */
	public function test_query_context_reads_the_pivot_through_the_adapter(): void {
		$code = (string) file_get_contents( dirname( __DIR__, 3 ) . '/src/Query/QueryContext.php' );
		$this->assertStringNotContainsString( "\$wpdb->get_row( \$wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', \$this->db->table", $code );
		$this->assertMatchesRegularExpression( "/function pivotTitleCollation[^}]*\\\$this->db->select\\(/s", $code );
	}
}

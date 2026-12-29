<?php
/**
 * Records every SQL statement WordPress sends, so a test can prove which tables a read touched.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NFields\Tests\Differential;

final class QueryLog {

	/**
	 * Captured statements.
	 *
	 * @var string[]
	 */
	private array $queries = array();

	/** @var callable */
	private $callback;

	public function __construct() {
		$this->callback = function ( $sql ) {
			$this->queries[] = (string) $sql;
			return $sql;
		};
	}

	public function start(): void {
		$this->queries = array();
		add_filter( 'query', $this->callback, 999 );
	}

	public function stop(): void {
		remove_filter( 'query', $this->callback, 999 );
	}

	/**
	 * Statements that read wp_postmeta and name one of the given meta keys (name, `_name` or a row key).
	 *
	 * @param string[] $names Field names.
	 * @return string[]
	 */
	public function postmeta_reads_of( array $names ): array {
		global $wpdb;
		$hits = array();
		foreach ( $this->queries as $sql ) {
			if ( false === stripos( $sql, $wpdb->postmeta ) || 0 !== stripos( ltrim( $sql ), 'select' ) ) {
				continue;
			}
			foreach ( $names as $name ) {
				if ( 1 === preg_match( '/meta_key\\s*(=|IN|LIKE)[^)]*\'_?' . preg_quote( $name, '/' ) . '/i', $sql ) ) {
					$hits[] = $sql;
					break;
				}
			}
		}
		return $hits;
	}

	/**
	 * All captured statements.
	 *
	 * @return string[]
	 */
	public function all(): array {
		return $this->queries;
	}
}

<?php
/**
 * The post type registration benchmark: keys, definitions and the median.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__, 3 ) . '/bench/src/PostTypeBenchmark.php';

use NF\Bench\PostTypeBenchmark;
use NF\PostTypes\PostTypeValidator;

/**
 * Keys are valid and unique; definitions pass NF's validator; the median is the middle value.
 */
class PostTypeBenchmarkTest extends WP_UnitTestCase {

	/**
	 * Fifty keys, each valid, none repeated.
	 *
	 * @return void
	 */
	public function test_keys_are_unique_and_short(): void {
		$keys = ( new PostTypeBenchmark( 50 ) )->keys();
		$this->assertCount( 50, $keys );
		$this->assertCount( 50, array_unique( $keys ) );
		foreach ( $keys as $key ) {
			$this->assertLessThanOrEqual( 20, strlen( $key ) );
			$this->assertMatchesRegularExpression( '/^[a-z0-9_]+$/', $key );
		}
	}

	/**
	 * A benchmark definition passes the validator.
	 *
	 * @return void
	 */
	public function test_definition_validates(): void {
		$def = PostTypeValidator::validate( PostTypeBenchmark::definition( 'nfb_pt_7' ) );
		$this->assertIsArray( $def );
		$this->assertSame( 'nfb_pt_7', $def['key'] );
	}

	/**
	 * Median of an odd and an empty list.
	 *
	 * @return void
	 */
	public function test_median(): void {
		$this->assertSame( 3.0, PostTypeBenchmark::median( array( 9.0, 1.0, 3.0 ) ) );
		$this->assertSame( 0.0, PostTypeBenchmark::median( array() ) );
	}
}

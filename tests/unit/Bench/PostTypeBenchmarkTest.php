<?php
/**
 * The post type registration benchmark: keys, definitions and the median.
 *
 * @package NF
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Definitions/ResetsDefinitions.php';

require_once dirname( __DIR__, 3 ) . '/bench/src/PostTypeBenchmark.php';

use NFields\Bench\PostTypeBenchmark;
use NFields\PostTypes\PostTypeValidator;

/**
 * Keys are valid and unique; definitions pass NF's validator; the median is the middle value.
 */
class PostTypeBenchmarkTest extends WP_UnitTestCase {

	use ResetsDefinitions;

	/**
	 * Empty the definitions table.
	 */
	public function tear_down(): void {
		$this->tear_down_definitions();
		parent::tear_down();
	}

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

	/**
	 * A run on NF registers every type and leaves the site's post type options as it found them.
	 *
	 * @return void
	 */
	public function test_nfields_run_leaves_no_options_behind(): void {
		$this->reset_definitions();
		delete_option( 'nfields_post_types_flush' );
		$result = ( new PostTypeBenchmark( 3, 2 ) )->run();
		$this->assertSame( 'nfields', $result['side'] ?? null, wp_json_encode( $result ) );
		$this->assertSame( 3, $result['registered'] );
		$this->assertSame( array(), \NFields\Definitions\DefinitionReader::all( \NFields\Definitions\DefinitionKind::PostType ) );
		$this->assertFalse( get_option( 'nfields_post_types_flush' ) );
		$this->assertFalse( post_type_exists( 'nfb_pt_1' ) );
	}

	/**
	 * A run keeps the types a site already has.
	 *
	 * @return void
	 */
	public function test_nfields_run_keeps_existing_types(): void {
		$this->reset_definitions();
		$registry = new \NFields\PostTypes\PostTypeRegistry();
		$this->assertTrue( ! is_wp_error( $registry->save( PostTypeBenchmark::definition( 'nfields_keep_me' ) ) ) );
		$before = $registry->all();
		( new PostTypeBenchmark( 2, 1 ) )->run();
		$this->assertSame( $before, $registry->all() );
		$registry->delete( 'nfields_keep_me' );
	}
}

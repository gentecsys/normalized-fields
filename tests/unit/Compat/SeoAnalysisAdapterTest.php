<?php
/**
 * SEO analysis adapter.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing

use NFields\Compat\SeoAnalysisAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Detection of Yoast and Rank Math and the settings handed to the editor script.
 *
 * @covers \NFields\Compat\SeoAnalysisAdapter
 */
class SeoAnalysisAdapterTest extends TestCase {

	public function test_inactive_without_seo_plugin(): void {
		$adapter = new SeoAnalysisAdapter( array( 'woocommerce/woocommerce.php' ) );
		$this->assertFalse( $adapter->targetActive() );
		$this->assertSame( 'seo-analysis', $adapter->id() );
	}

	public function test_yoast_only(): void {
		$adapter = new SeoAnalysisAdapter( array( 'wordpress-seo/wp-seo.php' ) );
		$this->assertTrue( $adapter->targetActive() );
		$this->assertSame(
			array(
				'yoast'    => true,
				'rankMath' => false,
			),
			$adapter->settings()
		);
	}

	public function test_rank_math_only(): void {
		$adapter = new SeoAnalysisAdapter( array( 'seo-by-rank-math/rank-math.php' ) );
		$this->assertTrue( $adapter->targetActive() );
		$this->assertSame(
			array(
				'yoast'    => false,
				'rankMath' => true,
			),
			$adapter->settings()
		);
	}

	public function test_yoast_acf_addon_leaves_yoast_to_the_addon(): void {
		$adapter = new SeoAnalysisAdapter( array( 'wordpress-seo-premium/wp-seo-premium.php', 'acf-content-analysis-for-yoast-seo/yoast-acf-analysis.php' ) );
		$this->assertTrue( $adapter->targetActive() );
		$this->assertFalse( $adapter->settings()['yoast'] );
	}

	public function test_folder_must_match_exactly(): void {
		$adapter = new SeoAnalysisAdapter( array( 'wordpress-seo-extras/x.php' ) );
		$this->assertFalse( $adapter->targetActive() );
	}
}

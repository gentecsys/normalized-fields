<?php
/**
 * Early guard and query profile (WP 3.9d). Pure PHP: no WordPress needed.
 *
 * @package NF
 */

// phpcs:disable Squiz.Commenting.FunctionComment.Missing, WordPress.Arrays.ArrayDeclarationSpacing, WordPress.Arrays.MultipleStatementAlignment, Universal.Arrays.MixedKeyedUnkeyedArray, WordPress.WP.AlternativeFunctions

declare(strict_types=1);

use NFields\Rest\Guard;
use NFields\Rest\Profile;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/src/Rest/Guard.php';
require_once dirname( __DIR__, 3 ) . '/src/Rest/Profile.php';

/**
 * Guard decisions, canonical URLs and profile checks.
 *
 * @covers \NFields\Rest\Guard
 * @covers \NFields\Rest\Profile
 */
class GuardProfileTest extends TestCase {

	private const BASE = '/wp-json/nfields/v1/query/event';

	public function test_other_routes_and_methods_pass(): void {
		$this->assertNull( Guard::inspect( 'GET', '/wp-json/wp/v2/posts?x=1' ) );
		$this->assertNull( Guard::inspect( 'POST', self::BASE . '?_method=DELETE' ) );
	}

	public function test_unknown_and_dangerous_params_are_refused(): void {
		foreach ( array( 'foo=1', '_method=PUT', '_envelope=1', '_jsonp=x', 'callback=x' ) as $qs ) {
			$r = Guard::inspect( 'GET', self::BASE . '?' . $qs );
			$this->assertSame( 400, $r['status'], $qs );
			$this->assertSame( 'nfields_rest_query_not_allowed', $r['code'] );
		}
	}

	public function test_rest_route_form_is_refused(): void {
		$r = Guard::inspect( 'GET', '/?rest_route=/nfields/v1/facets/event&facets=a' );
		$this->assertSame( 400, $r['status'] );
	}

	public function test_case_and_encoding_variants_do_not_bypass(): void {
		foreach ( array( '/wp-json/NFIELDS/v1/Query/event?x=1', '/wp-json/nfields/v1/%71uery/event?x=1', '/wp-json//nfields/v1/query/event?x=1' ) as $uri ) {
			$this->assertSame( 400, Guard::inspect( 'GET', $uri )['status'], $uri );
		}
		$this->assertSame( 400, Guard::inspect( 'GET', '/?rest_route=/NFIELDS/v1/query/event' )['status'] );
	}

	public function test_redirect_never_leaves_the_site(): void {
		foreach ( array( '//evil.example/wp-json/nfields/v1/query/x?per_page=10', '/\\evil.example/wp-json/nfields/v1/query/x?page=1' ) as $uri ) {
			$r = Guard::inspect( 'GET', $uri );
			$this->assertSame( 308, $r['status'] );
			$this->assertStringStartsWith( '/', $r['location'] );
			$this->assertStringStartsNotWith( '//', $r['location'] );
		}
	}

	public function test_long_url_is_refused(): void {
		$r = Guard::inspect( 'GET', self::BASE . '?search=' . str_repeat( 'a', 2100 ) );
		$this->assertSame( 400, $r['status'] );
	}

	public function test_mode_off_refuses_and_mode_open_still_redirects(): void {
		$this->assertSame( 400, Guard::inspect( 'GET', self::BASE, 'off' )['status'] );
		$this->assertSame( 308, Guard::inspect( 'GET', self::BASE . '?page=1', 'open' )['status'] );
	}

	public function test_non_canonical_url_redirects_once(): void {
		$r = Guard::inspect( 'GET', self::BASE . '?per_page=10&order=desc&count=capped&orderby=date' );
		$this->assertSame( 308, $r['status'] );
		$this->assertSame( self::BASE . '?order=desc&orderby=date', $r['location'] );
		$this->assertNull( Guard::inspect( 'GET', (string) $r['location'] ) );
	}

	public function test_canonical_url_passes_and_nested_keys_sort(): void {
		$this->assertNull( Guard::inspect( 'GET', self::BASE ) );
		$qs = Guard::canonical( array( 'where' => array( 'b' => '1', 'a' => array( 'lt' => '2' ) ), 'per_page' => '20' ) );
		$this->assertSame( 'per_page=20&where%5Ba%5D%5Blt%5D=2&where%5Bb%5D=1', $qs );
		$this->assertNull( Guard::inspect( 'GET', self::BASE . '?' . $qs ) );
	}

	public function test_empty_profile_allows_only_the_default_list(): void {
		$this->assertNull( Profile::check( array(), array() )['error'] );
		$this->assertNull( Profile::check( array(), array( 'per_page' => '10' ) )['error'] );
		foreach ( array(
			array( 'where' => array( 'city' => 'x' ) ),
			array( 'search' => 'x' ),
			array( 'orderby' => 'date' ),
			array( 'per_page' => '50' ),
			array( 'fields' => 'id,city' ),
			array( 'facets' => 'city' ),
		) as $params ) {
			$this->assertNotNull( Profile::check( array(), $params )['error'], json_encode( $params ) );
		}
	}

	public function test_declared_filters_sorts_and_lists(): void {
		$profile = array(
			'fields'     => array(
				'city'  => array( 'ops' => array( 'eq', 'in' ) ),
				'price' => array( 'ops' => array( 'between', 'gte' ), 'buckets' => array( 0, 50, 100, 200 ) ),
			),
			'sorts'      => array( 'date', 'price' ),
			'per_page'   => array( '20' ),
			'projection' => array( 'id,title,price' ),
			'facets'     => array( 'city' ),
		);
		$ok      = array(
			'where'    => array( 'city' => array( 'in' => 'a,b' ) ),
			'orderby'  => 'date,price',
			'per_page' => '20',
			'fields'   => 'id,title,price',
			'facets'   => 'city',
		);
		$this->assertNull( Profile::check( $profile, $ok )['error'] );
		$this->assertNotNull( Profile::check( $profile, array( 'where' => array( 'city' => array( 'ne' => 'a' ) ) ) )['error'] );
		$this->assertNotNull( Profile::check( $profile, array( 'orderby' => 'title' ) )['error'] );
		$this->assertNotNull( Profile::check( $profile, array( 'where' => array( 'city' => 'a,b,c' ) ), 2 )['error'] );
		$this->assertNotNull( Profile::check( $profile, array( 'facets' => 'city,price' ) )['error'] );
	}

	public function test_ranges_snap_to_buckets(): void {
		$profile = array( 'fields' => array( 'price' => array( 'ops' => array( 'between', 'gte', 'lt' ), 'buckets' => array( 0, 50, 100, 200 ) ) ) );
		$r       = Profile::check( $profile, array( 'where' => array( 'price' => array( 'between' => '60,120' ) ) ) );
		$this->assertSame( '50,200', $r['params']['where']['price']['between'] );
		$r = Profile::check( $profile, array( 'where' => array( 'price' => array( 'gte' => '75', 'lt' => '75' ) ) ) );
		$this->assertSame( '50', $r['params']['where']['price']['gte'] );
		$this->assertSame( '100', $r['params']['where']['price']['lt'] );
		$this->assertNotNull( Profile::check( $profile, array( 'where' => array( 'price' => array( 'gte' => 'x' ) ) ) )['error'] );
	}

	public function test_range_without_buckets_is_refused(): void {
		$profile = array( 'fields' => array( 'price' => array( 'ops' => array( 'gte' ) ) ) );
		$this->assertNotNull( Profile::check( $profile, array( 'where' => array( 'price' => array( 'gte' => '5' ) ) ) )['error'] );
	}
}

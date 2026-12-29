<?php
/**
 * GroupPortJob tests.
 *
 * @package NF
 */

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, Generic.CodeAnalysis.UnusedFunctionParameter -- Closure doubles must match the reader signatures.

use NFields\Migration\GroupPortJob;
use NFields\Migration\PortVerifier;

require_once __DIR__ . '/class-nfields-test-port-source.php';
require_once __DIR__ . '/class-nfields-test-port-copier.php';

/**
 * The walk over the real core tables, with doubles for ACF.
 */
class GroupPortJobTest extends WP_UnitTestCase {

	/**
	 * Copier double.
	 *
	 * @var NFIELDS_Test_Port_Copier
	 */
	private NFIELDS_Test_Port_Copier $copier;

	/**
	 * Run a job to its end.
	 *
	 * @param string $action PORT or VERIFY.
	 * @param string $group  Group argument.
	 * @param bool   $acf    Whether ACF is active.
	 * @return array<string,mixed> State.
	 */
	private function run_job( string $action, string $group, bool $acf = true ): array {
		$source         = new NFIELDS_Test_Port_Source();
		$source->loaded = $acf;
		$field          = static fn( string $key, string $name, string $type = 'text' ): array => array( 'key' => $key, 'name' => $name, 'type' => $type );
		$source->data   = array(
			array( 'key' => 'group_a', 'title' => 'A', 'fields' => array( $field( 'field_1', 'one' ), $field( 'field_none', 'never' ) ) ),
			array( 'key' => 'group_b', 'title' => 'B', 'fields' => array( $field( 'field_2', 'two' ) ) ),
			array( 'key' => 'group_f', 'title' => 'F', 'fields' => array( $field( 'field_3', 'flex', 'flexible_content' ) ) ),
		);
		$this->copier   = new NFIELDS_Test_Port_Copier();
		$job            = new GroupPortJob( $action, $source, $this->copier, new PortVerifier( null, null, static fn( $id, $f ) => array( true, 'a' ), static fn( $id, $f ) => 'options' === $id ? 'a' : 'b' ) );
		$state          = $job->init( array( 'group' => $group, 'chunk' => 2 ) );
		for ( $i = 0; $i < 30 && ! $state['done']; $i++ ) {
			$state = $job->step( $state );
		}
		$this->assertTrue( $state['done'] );
		return $state;
	}

	/**
	 * Only objects with a reference are visited, across chunks, with ACF's IDs; a group's port leaves the others alone.
	 */
	public function test_walks_objects_with_values(): void {
		$posts = self::factory()->post->create_many( 6 );
		foreach ( array( 0, 2, 3, 5 ) as $i ) {
			add_post_meta( $posts[ $i ], '_one', 'field_1' );
		}
		add_post_meta( $posts[1], '_two', 'field_2' );
		wp_update_post( array( 'ID' => $posts[5], 'post_type' => 'page' ) );
		$term = self::factory()->term->create();
		add_term_meta( $term, '_one', 'field_1' );

		$state = $this->run_job( GroupPortJob::PORT, 'group_a' );
		$this->assertSame( array( "{$posts[0]}:one", "{$posts[2]}:one", "{$posts[3]}:one", "{$posts[5]}:one", "term_{$term}:one", 'options:one' ), $this->copier->calls );
		$this->assertSame( array( 'post' => 4, 'term' => 1, 'option' => 1 ), $state['counts'] );
		$this->assertSame( 6, $state['objects'] );

		$this->run_job( GroupPortJob::PORT, GroupPortJob::ALL );
		$this->assertContains( "{$posts[1]}:two", $this->copier->calls );
		$this->assertNotContains( "{$posts[1]}:flex", $this->copier->calls );
	}

	/**
	 * A verify writes nothing and lists what differs.
	 */
	public function test_verify_lists_mismatches(): void {
		$post = self::factory()->post->create();
		add_post_meta( $post, '_one', 'field_1' );
		$state = $this->run_job( GroupPortJob::VERIFY, 'group_a' );
		$this->assertSame( array( 1, array( $post ) ), array( $state['mismatches'], array_column( $state['list'], 'object' ) ) );
		$this->assertSame( array( array(), 0 ), array( $this->copier->calls, $this->copier->flushes ) );
	}

	/**
	 * No ACF, a group that is gone and one that cannot be ported end with an error.
	 */
	public function test_errors(): void {
		$this->assertSame( 'acf_unavailable', $this->run_job( GroupPortJob::PORT, 'group_a', false )['error'] );
		$this->assertSame( 'no_group', $this->run_job( GroupPortJob::PORT, 'group_gone' )['error'] );
		$this->assertSame( 'no_group', $this->run_job( GroupPortJob::PORT, 'group_f' )['error'] );
		$this->assertSame( array(), $this->copier->calls );
	}
}

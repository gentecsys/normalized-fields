<?php
/**
 * Write scenario for ID-valued field types (post object, user, relationship, taxonomy): values written as ints, numeric
 * strings, objects with an ID and edit-form strings, on a post, a term and a user, then read back formatted and raw.
 *
 * @package NormalizedFields
 */

declare(strict_types=1);

namespace NF\Tests\Differential;

final class RawIdTypesScenario implements ScenarioInterface {

	public const GROUP_KEY = 'group_nfbench_rawid';

	/** First fixed ID used for terms, users and target posts (artists use 999990+). */
	public const BASE_ID = 999900;

	/**
	 * @param array{post:int,posts:int[],terms:int[],users:int[]} $fixtures Objects from create_fixtures().
	 */
	public function __construct( private readonly array $fixtures ) {}

	public function name(): string {
		return 'raw-id-types';
	}

	/**
	 * ACF field group holding one field per ID type.
	 *
	 * @return array<string,mixed>
	 */
	public static function group(): array {
		$f            = static fn( string $name, string $type, array $extra = array() ): array => array_merge(
			array(
				'key'           => 'field_nfbench_' . $name,
				'label'         => $name,
				'name'          => $name,
				'type'          => $type,
				'return_format' => 'id',
			),
			$extra
		);
		$tax_checkbox = array(
			'taxonomy'   => 'category',
			'field_type' => 'checkbox',
		);
		$tax_load     = array(
			'taxonomy'   => 'category',
			'field_type' => 'checkbox',
			'load_terms' => 1,
			'save_terms' => 1,
		);
		$tax_select   = array(
			'taxonomy'   => 'category',
			'field_type' => 'select',
		);
		$tax_multi    = array(
			'taxonomy'   => 'category',
			'field_type' => 'multi_select',
		);
		return array(
			'key'      => self::GROUP_KEY,
			'title'    => 'NF raw id types',
			'fields'   => array(
				$f( 'rid_post_single', 'post_object', array( 'multiple' => 0 ) ),
				$f( 'rid_post_multi', 'post_object', array( 'multiple' => 1 ) ),
				$f( 'rid_user_single', 'user', array( 'multiple' => 0 ) ),
				$f( 'rid_user_multi', 'user', array( 'multiple' => 1 ) ),
				$f( 'rid_rel', 'relationship' ),
				$f( 'rid_image', 'image' ),
				$f( 'rid_file', 'file' ),
				$f( 'rid_tax_checkbox', 'taxonomy', $tax_checkbox ),
				$f( 'rid_tax_multi', 'taxonomy', $tax_multi ),
				$f( 'rid_tax_select', 'taxonomy', $tax_select ),
				$f( 'rid_tax_load', 'taxonomy', $tax_load ),
				$f(
					'rid_series',
					'repeater',
					array(
						'layout'     => 'table',
						'sub_fields' => array(
							array(
								'key'   => 'field_nfbench_rid_series_label',
								'label' => 'rid_label',
								'name'  => 'rid_label',
								'type'  => 'text',
							),
							array(
								'key'           => 'field_nfbench_rid_series_post',
								'label'         => 'rid_post',
								'name'          => 'rid_post',
								'type'          => 'post_object',
								'return_format' => 'id',
								'multiple'      => 0,
							),
							array(
								'key'        => 'field_nfbench_rid_series_term',
								'label'      => 'rid_term',
								'name'       => 'rid_term',
								'type'       => 'taxonomy',
								'taxonomy'   => 'category',
								'field_type' => 'select',
							),
						),
					)
				),
				$f(
					'rid_group',
					'group',
					array(
						'layout'     => 'block',
						'sub_fields' => array(
							array(
								'key'           => 'field_nfbench_rid_group_post',
								'label'         => 'rid_gpost',
								'name'          => 'rid_gpost',
								'type'          => 'post_object',
								'return_format' => 'id',
								'multiple'      => 0,
							),
							array(
								'key'        => 'field_nfbench_rid_group_term',
								'label'      => 'rid_gterm',
								'name'       => 'rid_gterm',
								'type'       => 'taxonomy',
								'taxonomy'   => 'category',
								'field_type' => 'select',
							),
						),
					)
				),
			),
			'location' => array(
				array(
					array(
						'param'    => 'post_type',
						'operator' => '==',
						'value'    => 'post',
					),
				),
			),
		);
	}

	/**
	 * Second field group declaring a field with the same name as one in group(), so a by-name write has two candidates.
	 *
	 * @return array<string,mixed>
	 */
	public static function shared_name_group(): array {
		$group           = self::group();
		$group['key']    = self::GROUP_KEY . '_shared';
		$group['title']  = 'NF raw id shared name';
		$group['fields'] = array(
			array(
				'key'           => 'field_nfbench_rid_shared_b',
				'label'         => 'rid_shared',
				'name'          => 'rid_shared',
				'type'          => 'user',
				'return_format' => 'id',
				'multiple'      => 0,
			),
		);
		return $group;
	}

	/**
	 * Create the target posts, terms and users with fixed IDs, so a recording and its replay see the same IDs.
	 *
	 * @param int $host_post Existing post used as the post host.
	 * @return array{post:int,posts:int[],terms:int[],users:int[]}
	 */
	public static function create_fixtures( int $host_post ): array {
		global $wpdb;
		$posts = array();
		$terms = array();
		$users = array();
		for ( $n = 0; $n < 3; $n++ ) {
			$posts[] = (int) wp_insert_post(
				array(
					'import_id'   => self::BASE_ID + $n,
					'post_title'  => 'Rid post ' . $n,
					'post_status' => 'publish',
				)
			);
			$term_id = self::BASE_ID + 10 + $n;
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->terms,
				array(
					'term_id' => $term_id,
					'name'    => 'Rid term ' . $n,
					'slug'    => 'rid-term-' . $n,
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->term_taxonomy,
				array(
					'term_taxonomy_id' => $term_id,
					'term_id'          => $term_id,
					'taxonomy'         => 'category',
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_term_cache( $term_id, 'category' );
			$terms[] = $term_id;
			$users[] = (int) wp_insert_user(
				array(
					'import_id'  => self::BASE_ID + 20 + $n,
					'user_login' => 'rid_user_' . $n,
					'user_pass'  => wp_generate_password(),
				)
			);
		}
		wp_cache_flush();
		return array(
			'post'  => $host_post,
			'posts' => $posts,
			'terms' => $terms,
			'users' => $users,
		);
	}

	/**
	 * Delete what create_fixtures() made.
	 *
	 * @param array{post:int,posts:int[],terms:int[],users:int[]} $fixtures Fixtures.
	 */
	public static function delete_fixtures( array $fixtures ): void {
		global $wpdb;
		foreach ( $fixtures['posts'] as $id ) {
			wp_delete_post( $id, true );
		}
		foreach ( $fixtures['terms'] as $id ) {
			$wpdb->delete( $wpdb->term_taxonomy, array( 'term_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $wpdb->terms, array( 'term_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_term_cache( $id, 'category' );
		}
		foreach ( $fixtures['users'] as $id ) {
			wp_delete_user( $id );
		}
	}

	public function steps(): array {
		$w = __NAMESPACE__ . '\\write_read_delete';
		$s = __NAMESPACE__ . '\\save_form_read_delete';
		$x = $this->fixtures;

		$kinds  = array(
			'rid_post_single'  => $x['posts'],
			'rid_user_single'  => $x['users'],
			'rid_post_multi'   => $x['posts'],
			'rid_user_multi'   => $x['users'],
			'rid_rel'          => $x['posts'],
			'rid_image'        => $x['posts'],
			'rid_file'         => $x['posts'],
			'rid_tax_checkbox' => $x['terms'],
			'rid_tax_multi'    => $x['terms'],
			'rid_tax_select'   => $x['terms'],
			'rid_tax_load'     => $x['terms'],
		);
		$single = array( 'rid_post_single', 'rid_user_single', 'rid_tax_select', 'rid_image', 'rid_file' );

		$hosts = array(
			'post' => $x['post'],
			'term' => 'term_' . $x['terms'][0],
			'user' => 'user_' . $x['users'][0],
		);

		$steps = array();
		foreach ( $hosts as $host => $post_id ) {
			foreach ( $kinds as $field => $ids ) {
				if ( 'post' !== $host && ! in_array( $field, array( 'rid_post_single', 'rid_post_multi', 'rid_user_single', 'rid_tax_multi', 'rid_image', 'rid_file' ), true ) ) {
					continue;
				}
				$is_single = in_array( $field, $single, true );
				$forms     = array(
					'int'    => $is_single ? $ids[0] : array( $ids[0], $ids[1] ),
					'string' => $is_single ? (string) $ids[0] : array( (string) $ids[0], (string) $ids[1] ),
					'object' => $is_single ? array( 'ID' => $ids[0] ) : array( array( 'ID' => $ids[0] ), array( 'ID' => $ids[1] ) ),
				);
				if ( str_starts_with( $field, 'rid_tax' ) ) {
					// ACF casts an array element to 1 (intval of an array); NF resolves the ID. Not a scenario.
					unset( $forms['object'] );
				}
				foreach ( $forms as $form => $value ) {
					$steps[] = new Step( $w, array( $field, $post_id, $value ), "rid:{$host}:{$field}:{$form}" );
				}
				$steps[] = new Step( $s, array( $field, $post_id, $is_single ? (string) $ids[1] : array( (string) $ids[1], (string) $ids[2] ) ), "rid:{$host}:{$field}:form" );
			}
		}
		// load_terms reads the terms back in stored order: write them reversed.
		$steps[] = new Step( $w, array( 'rid_tax_load', $hosts['post'], array( $x['terms'][1], $x['terms'][0] ) ), 'rid:post:rid_tax_load:reversed' );
		// A stored 'null' string in a single post object or user field: ACF reads it back as false.
		foreach ( $hosts as $host => $post_id ) {
			foreach ( array( 'rid_post_single', 'rid_user_single' ) as $field ) {
				$steps[] = new Step( $w, array( $field, $post_id, 'null' ), "rid:{$host}:{$field}:null" );
			}
		}
		// Writes by field name on an object with no stored reference, on every host.
		$by_name = __NAMESPACE__ . '\\write_by_name_read_delete';
		foreach ( $hosts as $host => $post_id ) {
			foreach ( array( 'rid_post_single', 'rid_post_multi', 'rid_rel', 'rid_tax_multi', 'rid_tax_select' ) as $field ) {
				if ( 'post' !== $host && ! in_array( $field, array( 'rid_post_single', 'rid_post_multi', 'rid_tax_multi', 'rid_tax_select' ), true ) ) {
					continue;
				}
				$ids     = $kinds[ $field ];
				$value   = in_array( $field, $single, true ) ? $ids[0] : array( $ids[0], $ids[1] );
				$steps[] = new Step( $by_name, array( $field, $post_id, $value ), "rid:name:{$host}:{$field}" );
			}
		}
		// Series rows added and updated by field and sub-field name on an object with no stored reference.
		$rows = __NAMESPACE__ . '\\add_update_row_by_name_read_delete';
		foreach ( array( 'post', 'term', 'user' ) as $host ) {
			$steps[] = new Step( $rows, array( 'rid_series', $hosts[ $host ], $x['posts'], $x['terms'] ), "rid:rows:{$host}" );
		}
		// A Group with a post object and a taxonomy select child, written by key as ints and as numeric strings.
		$group = __NAMESPACE__ . '\\group_write_read_delete';
		foreach ( $hosts as $host => $post_id ) {
			$steps[] = new Step( $group, array( 'rid_group', $post_id, $x['posts'][0], $x['terms'][0] ), "rid:group:{$host}:int" );
			$steps[] = new Step( $group, array( 'rid_group', $post_id, (string) $x['posts'][1], (string) $x['terms'][1] ), "rid:group:{$host}:string" );
		}
		// Two local fields sharing the name rid_shared (post object, then user): a by-name write on a bare post.
		// The post ID written to the user-typed duplicate is deliberate: ACF maps it through acf_idval either way.
		$steps[] = new Step( $by_name, array( 'rid_shared', $hosts['post'], $x['posts'][0] ), 'rid:shared:post:post-id' );
		$steps[] = new Step( $by_name, array( 'rid_shared', $hosts['post'], $x['users'][0] ), 'rid:shared:post:user-id' );
		return $steps;
	}
}

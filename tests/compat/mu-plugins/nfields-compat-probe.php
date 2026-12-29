<?php
/**
 * Compatibility run only: a field collection, and an admin-ajax probe that writes and reads a value in-process.
 *
 * @package NormalizedFields
 */

if ( ! defined( 'SAVEQUERIES' ) ) {
	define( 'SAVEQUERIES', true );
}

add_action(
	'init',
	static function (): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}
		acf_add_local_field_group(
			array(
				'key'      => 'group_nfcompat',
				'title'    => 'Compat probe',
				'fields'   => array(
					array(
						'key'   => 'field_nfcompat_note',
						'label' => 'Note',
						'name'  => 'compat_note',
						'type'  => 'text',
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
			)
		);
	}
);

add_action(
	'wp_ajax_nfields_compat_probe',
	static function (): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		$mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : 'create'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$id   = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'create' === $mode ) {
			$id = (int) wp_insert_post(
				array(
					'post_title'   => 'Compat probe',
					'post_content' => 'Compat probe body',
					'post_status'  => 'publish',
				)
			);
			update_field( 'compat_note', 'hello compat', $id );
		}
		// Cold cache, so the read really reaches storage and the audit can see it.
		wp_cache_flush();
		$wpdb->queries = array();
		$value         = get_field( 'compat_note', $id );
		apply_filters( 'the_content', get_post_field( 'post_content', $id ) );
		$queries = array_map( static fn( $row ) => (string) $row[0], (array) $wpdb->queries );

		require_once WP_PLUGIN_DIR . '/normalized-fields/tests/compat/lib/QueryLogAudit.php';
		$violations = NFields\Tests\Compat\QueryLogAudit::violations( $queries, array( 'compat_note', '_compat_note' ) );

		wp_send_json(
			array(
				'post'       => $id,
				'value'      => $value,
				'link'       => get_permalink( $id ),
				'acf'        => in_array( 'secure-custom-fields/secure-custom-fields.php', (array) get_option( 'active_plugins' ), true ),
				'violations' => $violations,
			)
		);
	}
);

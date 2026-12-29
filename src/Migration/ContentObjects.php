<?php
/**
 * Identity of WordPress objects for a content package (WP 4.6d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Lists posts, terms, users and comments in ID order with what identifies each on another site. Reads WordPress core
 * tables only.
 */
final class ContentObjects {

	/**
	 * Objects of one type above an ID.
	 *
	 * @param string $type  post, term, user, comment or option.
	 * @param int    $after Last ID seen.
	 * @param int    $limit Maximum objects.
	 * @return array<int,array{id:int,ref:array<string,mixed>}>
	 */
	public static function list( string $type, int $after, int $limit ): array {
		global $wpdb;
		$after = max( 0, $after );
		$limit = max( 1, $limit );
		switch ( $type ) {
			case 'post':
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID AS id, guid, post_name AS slug, post_type AS type, post_status AS status FROM {$wpdb->posts} WHERE ID > %d AND post_status <> 'auto-draft' AND post_type <> 'revision' ORDER BY ID ASC LIMIT %d", $after, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				break;
			case 'term':
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id AS id, t.slug, x.taxonomy AS type FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} x ON x.term_id = t.term_id WHERE t.term_id > %d ORDER BY t.term_id ASC LIMIT %d", $after, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				break;
			case 'user':
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID AS id, user_login AS login FROM {$wpdb->users} WHERE ID > %d ORDER BY ID ASC LIMIT %d", $after, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				break;
			case 'comment':
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT comment_ID AS id, comment_post_ID AS post, comment_date_gmt AS date FROM {$wpdb->comments} WHERE comment_ID > %d ORDER BY comment_ID ASC LIMIT %d", $after, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				break;
			case 'option':
				// Every options page shares one object (ID 0); it is listed once.
				return 0 === $after ? array(
					array(
						'id'  => 0,
						'ref' => array( 'page' => 'options' ),
					),
				) : array();
			default:
				return array();
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['id'];
			unset( $row['id'] );
			if ( isset( $row['post'] ) ) {
				$row['post'] = (int) $row['post'];
			}
			$out[] = array(
				'id'  => $id,
				'ref' => $row,
			);
		}
		return $out;
	}
}

<?php
/**
 * Finds the local object a content package entry stands for (WP 4.6e).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Matches an exported manifest entry to an object on this site by what identifies it: a post by GUID, then by slug and
 * post type; a term by slug and taxonomy; a user by login; a comment by its (already matched) post and date. Reads
 * WordPress core tables only.
 */
final class ContentResolver {

	/**
	 * Local ID for a manifest entry.
	 *
	 * @param string              $type post, term, user or comment.
	 * @param array<string,mixed> $ref  Identity fields of the manifest line. For a comment, `post` is already the local post ID.
	 * @return int 0 when nothing matches.
	 */
	public static function find( string $type, array $ref ): int {
		global $wpdb;
		switch ( $type ) {
			case 'post':
				$guid = (string) ( $ref['guid'] ?? '' );
				$pt   = (string) ( $ref['type'] ?? '' );
				$slug = (string) ( $ref['slug'] ?? '' );
				if ( '' !== $slug && '' !== $pt ) {
					// The slug is indexed; the GUID only picks between posts that share it.
					$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, guid FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status <> 'auto-draft' ORDER BY ID ASC LIMIT 20", $slug, $pt ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					if ( is_array( $rows ) && array() !== $rows ) {
						foreach ( $rows as $row ) {
							if ( '' !== $guid && $row->guid === $guid ) {
								return (int) $row->ID;
							}
						}
						// No same-slug post has the package's GUID: a GUID match elsewhere is a renamed post and wins over a
						// different post that merely shares the slug.
						if ( '' !== $guid ) {
							$by_guid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE guid = %s AND post_type = %s ORDER BY ID ASC LIMIT 1", $guid, $pt ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
							if ( $by_guid > 0 ) {
								return $by_guid;
							}
						}
						return (int) $rows[0]->ID;
					}
				}
				if ( '' === $guid || '' === $pt ) {
					return 0;
				}
				// No post with that slug here: the post may have been renamed, so fall back to the GUID.
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE guid = %s AND post_type = %s ORDER BY ID ASC LIMIT 1", $guid, $pt ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			case 'term':
				$term = get_term_by( 'slug', (string) ( $ref['slug'] ?? '' ), (string) ( $ref['type'] ?? '' ) );
				return $term instanceof \WP_Term ? (int) $term->term_id : 0;
			case 'user':
				$user = get_user_by( 'login', (string) ( $ref['login'] ?? '' ) );
				return $user instanceof \WP_User ? (int) $user->ID : 0;
			case 'comment':
				$post = absint( $ref['post'] ?? 0 );
				$date = (string) ( $ref['date'] ?? '' );
				if ( $post <= 0 || '' === $date ) {
					return 0;
				}
				return (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_date_gmt = %s ORDER BY comment_ID ASC LIMIT 1", $post, $date ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		return 0;
	}
}

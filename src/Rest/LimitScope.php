<?php
/**
 * Who the visitor limits apply to, and what a limited request may not see.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Rest;

/**
 * Limited requests are anonymous ones and those of accounts without the exempt capability (filter
 * `nf/rest/exempt_capability`, default `edit_posts`; an empty string exempts every logged-in user).
 */
final class LimitScope {

	/**
	 * Default most password-protected IDs left out of a limited query (filter `nf/rest/max_protected`).
	 */
	private const MAX_PROTECTED = 1000;

	/**
	 * Whether the visitor limits (profiles, filterable fields, publish only, rate limits, slots, timeout) apply.
	 *
	 * @return bool
	 */
	public static function limited(): bool {
		if ( ! is_user_logged_in() ) {
			return true;
		}
		$cap = apply_filters( 'nf/rest/exempt_capability', 'edit_posts' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$cap = is_string( $cap ) ? $cap : 'edit_posts';
		return '' !== $cap && ! current_user_can( $cap );
	}

	/**
	 * IDs of published, password-protected posts of a type. A limited query leaves them out, so filters, counts and
	 * facets cannot be used to guess their values. A core table, so `$wpdb` and no join with NF tables.
	 *
	 * @param string $post_type Post type.
	 * @return int[]|null Null when there are more than the cap: the query then fails closed.
	 */
	public static function protectedIds( string $post_type ): ?array {
		$max = max( 1, (int) apply_filters( 'nf/rest/max_protected', self::MAX_PROTECTED ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$key = 'protected_' . $post_type . '_' . $max;
		$ids = wp_cache_get( $key, 'nf_rest' );
		if ( is_array( $ids ) && wp_cache_get( $key . '_v', 'nf_rest' ) === wp_cache_get_last_changed( 'posts' ) ) {
			return array( 'over' ) === $ids ? null : array_map( 'intval', $ids );
		}
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_password <> '' ORDER BY ID LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_type,
				$max + 1
			)
		);
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );
		$ids = count( $ids ) > $max ? array( 'over' ) : $ids;
		wp_cache_set( $key, $ids, 'nf_rest', 300 );
		wp_cache_set( $key . '_v', wp_cache_get_last_changed( 'posts' ), 'nf_rest', 300 );
		return array( 'over' ) === $ids ? null : $ids;
	}
}

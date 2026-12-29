<?php
/**
 * Keeps collection location rules in step with a post type key.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\PostTypes;

use NFields\Collections\CollectionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites `post_type` rules that name one key so they name another.
 */
final class LocationRules {

	/**
	 * Constructor.
	 *
	 * @param CollectionRepository $collections Stored collections.
	 */
	public function __construct( private readonly CollectionRepository $collections ) {}

	/**
	 * Rewrite the location rules of every stored collection.
	 *
	 * @param string $from Old post type key.
	 * @param string $to   New post type key.
	 * @return string[] Keys of the collections that changed.
	 */
	public function rename( string $from, string $to ): array {
		$changed = array();
		foreach ( $this->collections->all() as $key => $group ) {
			$location = $group['location'] ?? null;
			if ( ! is_array( $location ) ) {
				continue;
			}
			$hit = false;
			foreach ( $location as $i => $and ) {
				foreach ( is_array( $and ) ? $and : array() as $j => $rule ) {
					if ( is_array( $rule ) && 'post_type' === ( $rule['param'] ?? '' ) && ( $rule['value'] ?? '' ) === $from ) {
						$location[ $i ][ $j ]['value'] = $to;
						$hit                           = true;
					}
				}
			}
			if ( $hit ) {
				$group['location'] = $location;
				$this->collections->save( $group );
				$changed[] = (string) $key;
			}
		}
		return $changed;
	}
}

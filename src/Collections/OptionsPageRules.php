<?php
/**
 * Keeps options page location rules in step with a renamed page.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Collections;

defined( 'ABSPATH' ) || exit;

/**
 * When a stored options page gets a new menu slug, every stored collection whose location rules name the old slug is
 * pointed at the new one, so its fields stay on the page.
 */
final class OptionsPageRules {

	/**
	 * Create the service.
	 *
	 * @param CollectionRepository $repository Database store.
	 */
	public function __construct( private readonly CollectionRepository $repository ) {}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'nf/options_pages/renamed', array( $this, 'rename' ), 10, 2 );
	}

	/**
	 * Point rules at the new slug.
	 *
	 * @param mixed $old Old slug.
	 * @param mixed $new New slug.
	 * @return int Collections changed.
	 */
	public function rename( mixed $old, mixed $new ): int {
		if ( ! is_string( $old ) || ! is_string( $new ) || '' === $old || '' === $new || $old === $new ) {
			return 0;
		}
		$changed = 0;
		foreach ( $this->repository->all() as $group ) {
			$hit   = false;
			$rules = is_array( $group['location'] ?? null ) ? $group['location'] : array();
			foreach ( $rules as $i => $and ) {
				foreach ( is_array( $and ) ? $and : array() as $j => $rule ) {
					if ( is_array( $rule ) && 'options_page' === ( $rule['param'] ?? '' ) && $old === ( $rule['value'] ?? null ) ) {
						$rules[ $i ][ $j ]['value'] = $new;
						$hit                        = true;
					}
				}
			}
			if ( $hit ) {
				$group['location'] = $rules;
				$this->repository->save( $group );
				++$changed;
			}
		}
		return $changed;
	}
}

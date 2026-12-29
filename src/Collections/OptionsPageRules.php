<?php
/**
 * Keeps options page location rules in step with a renamed page.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Collections;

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
		add_action( 'nfields/options_pages/renamed', array( $this, 'onRenamed' ), 10, 2 );
	}

	/**
	 * Follow a renamed page.
	 *
	 * @param mixed $from Old slug.
	 * @param mixed $to   New slug.
	 * @return void
	 */
	public function onRenamed( mixed $from, mixed $to ): void {
		if ( is_string( $from ) && is_string( $to ) ) {
			$this->rename( $from, $to );
		}
	}

	/**
	 * Point rules at the new slug.
	 *
	 * @param string $from Old slug.
	 * @param string $to   New slug.
	 * @return int Collections changed.
	 */
	public function rename( string $from, string $to ): int {
		if ( '' === $from || '' === $to || $from === $to ) {
			return 0;
		}
		$changed = 0;
		foreach ( $this->repository->all() as $group ) {
			$hit   = false;
			$rules = is_array( $group['location'] ?? null ) ? $group['location'] : array();
			foreach ( $rules as $i => $and ) {
				foreach ( is_array( $and ) ? $and : array() as $j => $rule ) {
					if ( is_array( $rule ) && 'options_page' === ( $rule['param'] ?? '' ) && is_scalar( $rule['value'] ?? null ) && sanitize_key( (string) $rule['value'] ) === $from ) {
						$rules[ $i ][ $j ]['value'] = $to;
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

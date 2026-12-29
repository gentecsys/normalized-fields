<?php
/**
 * Term relationships of Taxonomy fields in standalone mode.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- filter signatures.

/**
 * `load_terms` and `save_terms` of the taxonomy field: the value is read from, and written to, the post's term
 * relationships, as ACF does. Only posts have terms; other objects keep the stored value.
 */
final class TaxonomyTerms {

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'acf/load_value/type=taxonomy', array( $this, 'load' ), 10, 3 );
		add_filter( 'acf/update_value/type=taxonomy', array( $this, 'save' ), 10, 3 );
	}

	/**
	 * Replace the raw value with the post's terms in the field's taxonomy.
	 *
	 * @param mixed               $value   Raw value.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed
	 */
	public function load( mixed $value, mixed $post_id, array $field ): mixed {
		if ( empty( $field['load_terms'] ) ) {
			return $value;
		}
		$id = self::postId( $post_id );
		if ( null === $id ) {
			return $value;
		}
		$terms = wp_get_object_terms(
			$id,
			sanitize_key( (string) ( $field['taxonomy'] ?? '' ) ),
			array(
				'fields'  => 'ids',
				'orderby' => 'none',
			)
		);
		return is_wp_error( $terms ) ? false : $terms;
	}

	/**
	 * Set the post's terms in the field's taxonomy to the saved value.
	 *
	 * @param mixed               $value   Value being saved.
	 * @param mixed               $post_id ACF post ID.
	 * @param array<string,mixed> $field   Field.
	 * @return mixed The value, unchanged.
	 */
	public function save( mixed $value, mixed $post_id, array $field ): mixed {
		if ( empty( $field['save_terms'] ) ) {
			return $value;
		}
		$id = self::postId( $post_id );
		if ( null === $id ) {
			return $value;
		}
		$ids = array();
		if ( $value ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $value ) ) ) );
		}
		wp_set_object_terms( $id, $ids, sanitize_key( (string) ( $field['taxonomy'] ?? '' ) ), false );
		return $value;
	}

	/**
	 * The post a decoded ACF post ID stands for, null for any other object.
	 *
	 * @param mixed $post_id ACF post ID.
	 * @return int|null
	 */
	private static function postId( mixed $post_id ): ?int {
		$decoded = PostId::decode( $post_id );
		return 'post' === $decoded['type'] && (int) $decoded['id'] > 0 ? (int) $decoded['id'] : null;
	}
}

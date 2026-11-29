<?php
/**
 * Describes fields by name for the eager loader.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NF\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Answers `nf/loading/describe_field` from the local field registry, so `with( 'author.avatar' )` finds each step's
 * key and type, and wires thumbnail priming to `get_post_thumbnail_id()`.
 */
final class FieldDescriber {

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry                 $registry Local registry.
	 * @param \NF\Loading\Primer            $primer   Primer.
	 * @param \NF\Loading\ResultSetRegistry $sets     Result sets.
	 */
	public function __construct( private LocalRegistry $registry, private \NF\Loading\Primer $primer, private \NF\Loading\ResultSetRegistry $sets ) {}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'nf/loading/describe_field', array( $this, 'describe' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_filter( 'get_post_metadata', array( $this, 'thumbnail' ), 5, 4 );
	}

	/**
	 * Find a field by name at the top level, or inside a Series.
	 *
	 * @param mixed                            $field Field so far.
	 * @param array{name:string,parent:string} $query Name and parent key.
	 * @return mixed
	 */
	public function describe( mixed $field, array $query ): mixed {
		if ( null !== $field ) {
			return $field;
		}
		$name = $query['name'];
		if ( '' === $query['parent'] ) {
			$found = $this->registry->field( $name );
			if ( false !== $found && (string) $found['name'] !== $name ) {
				$found = false;
			}
		} else {
			$found = false;
			foreach ( $this->registry->fields( $query['parent'] ) as $candidate ) {
				if ( (string) $candidate['name'] === $name ) {
					$found = $candidate;
					break;
				}
			}
		}
		return false === $found ? null : array(
			'key'  => (string) $found['key'],
			'type' => (string) $found['type'],
		);
	}

	/**
	 * Prime featured images for the whole result set the first time a post's `_thumbnail_id` is read.
	 *
	 * @param mixed  $value    Short-circuit value.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @param bool   $single   Single value.
	 * @return mixed
	 */
	public function thumbnail( mixed $value, mixed $post_id, mixed $meta_key, mixed $single ): mixed {
		if ( '_thumbnail_id' !== $meta_key ) {
			return $value;
		}
		$ids = $this->sets->batchFor( (int) $post_id, '_thumbnail_id' );
		if ( count( $ids ) > 1 ) {
			$this->primer->primeThumbnails( $ids );
			$this->sets->markLoaded( '_thumbnail_id', $ids );
		}
		return $value;
	}
}

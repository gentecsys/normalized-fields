<?php
/**
 * Describes fields by name for the eager loader.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Acf;

defined( 'ABSPATH' ) || exit;

/**
 * Answers `nfields/loading/describe_field` from the local field registry, so `with( 'author.avatar' )` finds each step's
 * key and type, and wires thumbnail priming to `get_post_thumbnail_id()`.
 */
final class FieldDescriber {

	/**
	 * Constructor.
	 *
	 * @param LocalRegistry                      $registry Local registry.
	 * @param \NFields\Loading\Primer            $primer   Primer.
	 * @param \NFields\Loading\ResultSetRegistry $sets     Result sets.
	 */
	public function __construct( private LocalRegistry $registry, private \NFields\Loading\Primer $primer, private \NFields\Loading\ResultSetRegistry $sets ) {}

	/**
	 * Add the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'nfields/loading/describe_field', array( $this, 'describe' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_filter( 'get_post_metadata', array( $this, 'thumbnail' ), 5, 3 );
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
			$found = false;
			foreach ( $this->registry->groups() as $group ) {
				foreach ( $this->registry->fields( (string) $group['key'] ) as $candidate ) {
					if ( (string) $candidate['name'] === $name ) {
						$found = $candidate;
						break 2;
					}
				}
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
	 * @return mixed
	 */
	public function thumbnail( mixed $value, int $post_id, string $meta_key ): mixed {
		if ( '_thumbnail_id' !== $meta_key || null !== $value || $this->priming ) {
			return $value;
		}
		$this->priming = true;
		try {
			$ids = $this->sets->batchFor( $post_id, '_thumbnail_id' );
			if ( count( $ids ) > 1 ) {
				$this->sets->markLoaded( '_thumbnail_id', $ids );
				$this->primer->primeThumbnails( $ids );
			}
		} finally {
			$this->priming = false;
		}
		return $value;
	}

	/**
	 * Re-entrancy guard: priming reads `_thumbnail_id` itself.
	 *
	 * @var bool
	 */
	private bool $priming = false;
}

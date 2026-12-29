<?php
/**
 * Target primers for relation, media and thumbnail fields (WP 3.5c).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Loading;

defined( 'ABSPATH' ) || exit;

/**
 * Warms WordPress caches for the objects a batch of field values points at, so reading them later costs no
 * extra queries: one batched call per target kind. Each target ID is primed once per request.
 */
final class Primer {

	/**
	 * Field types whose values are post IDs.
	 */
	private const POST_TYPES = array( 'post_object', 'relationship', 'page_link' );

	/**
	 * Field types whose values are attachment IDs.
	 */
	private const MEDIA_TYPES = array( 'image', 'file', 'gallery' );

	/**
	 * Field types whose values point to something that can be loaded ahead.
	 */
	private const TARGETS = array( ...self::POST_TYPES, ...self::MEDIA_TYPES, 'user', 'taxonomy' );

	/**
	 * Posts whose meta is loaded when the first of their group is asked for: post ID => group.
	 *
	 * @var array<int,int>
	 */
	private array $later = array();

	/**
	 * The groups of $later.
	 *
	 * @var array<int,int[]>
	 */
	private array $groups = array();

	/**
	 * IDs already primed this request, by kind.
	 *
	 * @var array<string,array<int,true>>
	 */
	private array $done = array();

	/**
	 * Prime the targets of a batch of values of one field type.
	 *
	 * @param string           $type   ACF field type.
	 * @param array<int,mixed> $values Values of any shape (usually by post ID); IDs are found recursively.
	 * @param bool             $terms  Load the terms of posts too.
	 * @return void
	 */
	public function prime( string $type, array $values, bool $terms = true ): void {
		if ( ! in_array( $type, self::TARGETS, true ) ) {
			return;
		}
		$ids = self::ids( $values );
		if ( array() === $ids ) {
			return;
		}
		if ( in_array( $type, self::POST_TYPES, true ) ) {
			$this->primePosts( $ids, $terms );
		} elseif ( in_array( $type, self::MEDIA_TYPES, true ) ) {
			$this->primeMedia( $ids );
		} elseif ( 'user' === $type ) {
			$this->primeUsers( $ids );
		} elseif ( 'taxonomy' === $type ) {
			$this->primeTerms( $ids );
		}
	}

	/**
	 * Prime featured images for a set of posts.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return void
	 */
	public function primeThumbnails( array $post_ids ): void {
		$ids = $this->fresh( 'thumb', array_map( 'intval', $post_ids ) );
		if ( array() === $ids ) {
			return;
		}
		// Loads _thumbnail_id meta for the set and primes the attachment posts and their meta.
		update_meta_cache( 'post', $ids );
		$thumbs = array();
		foreach ( $ids as $id ) {
			$thumb = (int) get_post_meta( $id, '_thumbnail_id', true );
			if ( $thumb > 0 ) {
				$thumbs[] = $thumb;
			}
		}
		$this->primeMedia( $thumbs );
	}

	/**
	 * Forget what was primed (new request scope, or after a flush).
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->done   = array();
		$this->later  = array();
		$this->groups = array();
	}

	/**
	 * `get_post_metadata` callback, hooked while meta is waiting: load the meta of the post's whole group in one query, so
	 * core finds it in its cache.
	 *
	 * @param mixed $check   Short-circuit value.
	 * @param mixed $post_id Post ID.
	 * @return mixed Unchanged.
	 */
	public function onMetaRead( mixed $check, mixed $post_id ): mixed {
		$group = null === $check ? ( $this->later[ (int) $post_id ] ?? null ) : null;
		if ( null !== $group ) {
			$ids = $this->groups[ $group ];
			unset( $this->groups[ $group ] );
			foreach ( $ids as $id ) {
				unset( $this->later[ $id ] );
			}
			update_meta_cache( 'post', $ids );
		}
		return $check;
	}

	/**
	 * Flatten values into unique positive integer IDs.
	 *
	 * @param mixed $values Scalar, ID list or nested arrays.
	 * @return int[]
	 */
	public static function ids( mixed $values ): array {
		$out  = array();
		$walk = static function ( mixed $v ) use ( &$walk, &$out ): void {
			if ( is_array( $v ) ) {
				foreach ( $v as $item ) {
					$walk( $item );
				}
			} elseif ( ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) ) ) && (int) $v > 0 ) {
				$out[ (int) $v ] = (int) $v;
			}
		};
		$walk( $values );
		return array_values( $out );
	}

	/**
	 * Post targets: post cache and their terms. Their meta waits until one of them is asked for it: a list of titles and
	 * links never does.
	 *
	 * @param int[] $ids   Post IDs.
	 * @param bool  $terms Load their terms.
	 * @return void
	 */
	private function primePosts( array $ids, bool $terms ): void {
		$ids = $this->fresh( $terms ? 'post' : 'post-meta', $ids );
		if ( array() !== $ids ) {
			_prime_post_caches( $ids, $terms, false );
			do_action( 'nfields/loading/register', $ids ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			$group                  = array_key_last( $this->groups );
			$group                  = null === $group ? 0 : $group + 1;
			$this->groups[ $group ] = $ids;
			foreach ( $ids as $id ) {
				$this->later[ $id ] = $group;
			}
			add_filter( 'get_post_metadata', array( $this, 'onMetaRead' ), 99, 2 ); // After NF's own answers.
		}
	}

	/**
	 * Attachments: posts plus their meta (file, sizes).
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return void
	 */
	private function primeMedia( array $ids ): void {
		$ids = $this->fresh( 'media', $ids );
		if ( array() !== $ids ) {
			_prime_post_caches( $ids, false, true );
		}
	}

	/**
	 * Users in one query.
	 *
	 * @param int[] $ids User IDs.
	 * @return void
	 */
	private function primeUsers( array $ids ): void {
		$ids = $this->fresh( 'user', $ids );
		if ( array() !== $ids ) {
			cache_users( $ids );
			update_meta_cache( 'user', $ids );
		}
	}

	/**
	 * Terms in one query.
	 *
	 * @param int[] $ids Term IDs.
	 * @return void
	 */
	private function primeTerms( array $ids ): void {
		$ids = $this->fresh( 'term', $ids );
		if ( array() !== $ids ) {
			_prime_term_caches( $ids );
		}
	}

	/**
	 * Keep only IDs not primed yet, and mark them.
	 *
	 * @param string $kind Target kind.
	 * @param int[]  $ids  IDs.
	 * @return int[]
	 */
	private function fresh( string $kind, array $ids ): array {
		$new = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $this->done[ $kind ][ $id ] ) ) {
				$this->done[ $kind ][ $id ] = true;
				$new[]                      = $id;
			}
		}
		return $new;
	}
}

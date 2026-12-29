<?php
/**
 * Remove NF data when WordPress deletes the object it belongs to.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Storage;

use NFields\Backend\BackendInterface;
use NFields\Install\Upgrader;
use NFields\Pivot\Pivot;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes an object's values, Series rows, pivot row and archive snapshots after WordPress deleted the post,
 * term, comment or user, so nothing is left behind (found on nf-dev: `wp_delete_post()` left every NF row).
 *
 * Runs whatever deleted the object (admin, REST, WP-CLI, or cron emptying the trash): it removes data of an
 * object that no longer exists. While the schema is behind it does nothing (the tables may be missing) and
 * fires `nfields/lifecycle/schema_behind`.
 */
final class Lifecycle {

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db     Backend.
	 * @param FieldMap         $fields Field map.
	 * @param Store            $store  Store.
	 */
	public function __construct( private BackendInterface $db, private FieldMap $fields, private Store $store ) {}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'after_delete_post', array( $this, 'onPostDeleted' ), 10, 2 );
		add_action( 'delete_term', array( $this, 'onTermDeleted' ), 10, 3 );
		add_action( 'deleted_comment', array( $this, 'onCommentDeleted' ), 10, 1 );
		// User values are network-wide on multisite (ADR-0011): only a network deletion removes them.
		add_action( is_multisite() ? 'wpmu_delete_user' : 'deleted_user', array( $this, 'onUserDeleted' ), 10, 1 );
	}

	/**
	 * A post (or revision) was deleted.
	 *
	 * @param int           $id   Post ID.
	 * @param \WP_Post|null $post Post as it was.
	 * @return void
	 */
	public function onPostDeleted( int $id, $post = null ): void {
		$this->purge(
			ObjectType::Post,
			$id,
			function () use ( $id, $post ): void {
				$archive = new Archive( $this->db, $this->fields, $this->store );
				$archive->delete( ObjectType::Post, $id );
				$archive->deleteForParent( ObjectType::Post, $id );
				if ( $post instanceof \WP_Post ) {
					$pivot = new Pivot( $this->db, $this->fields, $this->store );
					$set   = $pivot->findSetId( ObjectType::Post, $post->post_type );
					if ( null !== $set ) {
						$pivot->remove( $set, $id );
					}
				}
			}
		);
	}

	/**
	 * A term was deleted.
	 *
	 * @param int    $id       Term ID.
	 * @param int    $ttId     Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function onTermDeleted( int $id, int $ttId = 0, string $taxonomy = '' ): void {
		unset( $ttId );
		$this->purge( ObjectType::Term, $id, $this->pivotRemoval( ObjectType::Term, (string) $taxonomy, $id ) );
	}

	/**
	 * A comment was deleted.
	 *
	 * @param int|string $id Comment ID.
	 * @return void
	 */
	public function onCommentDeleted( int|string $id ): void {
		$this->purge( ObjectType::Comment, (int) $id );
	}

	/**
	 * A user was deleted.
	 *
	 * @param int $id User ID.
	 * @return void
	 */
	public function onUserDeleted( int $id ): void {
		$this->purge( ObjectType::User, $id, $this->pivotRemoval( ObjectType::User, '', $id ) );
	}

	/**
	 * Callback that removes an object's nfields_pivot and nfields_row_pivot rows from its set, if it has one.
	 *
	 * @param ObjectType $type    Object type.
	 * @param string     $subtype Taxonomy or ''.
	 * @param int        $id      Object ID.
	 * @return callable
	 */
	private function pivotRemoval( ObjectType $type, string $subtype, int $id ): callable {
		return function () use ( $type, $subtype, $id ): void {
			$pivot = new Pivot( $this->db, $this->fields, $this->store );
			$set   = $pivot->findSetId( $type, $subtype );
			if ( null !== $set ) {
				$pivot->remove( $set, $id );
			}
		};
	}

	/**
	 * Delete an object's NF data.
	 *
	 * @param ObjectType    $type  Object type.
	 * @param int           $id    Object ID.
	 * @param callable|null $extra More to delete (archive, pivot).
	 * @return void
	 */
	private function purge( ObjectType $type, int $id, ?callable $extra = null ): void {
		if ( $id <= 0 ) {
			return;
		}
		if ( ! Upgrader::isCurrent() ) {
			do_action( 'nfields/lifecycle/schema_behind', $type, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return;
		}
		try {
			$this->store->deleteObject( $type, $id );
			if ( null !== $extra ) {
				$extra();
			}
		} catch ( \Throwable $e ) {
			do_action( 'nfields/lifecycle/error', $e, $type, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
	}
}

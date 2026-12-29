<?php
/**
 * Pivot write-through on value writes and object saves (WP 3.20).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Pivot;

use NFields\Install\Upgrader;
use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps nfields_pivot (and nfields_row_pivot) in step with the typed tables and core. An object is marked when the store
 * changes it (`nfields/store/changed`: interceptor, bridge, standalone API, REST) or when core saves it (post, term,
 * user: new objects, title, status, author, dates, order). Each marked object is synced once, before NF answers
 * its next query in the request (`nfields/query/before`) and at shutdown.
 *
 * Never writes on an anonymous GET or HEAD (D-18) or while the schema is behind. Past MAX_OBJECTS in one request
 * (a bulk import) the remaining sets get a `pivot_rebuild` job instead of row-by-row syncs.
 *
 * During a WordPress (WXR) import (`import_start` to `import_end`) nothing is synced: objects are only marked, and the
 * sync runs once when the import ends, so a big import costs one rebuild job per set, not one sync per post.
 */
final class PivotSync {

	public const MAX_OBJECTS = 500;

	/**
	 * Objects to sync, keyed "type|id".
	 *
	 * @var array<string,array{0:ObjectType,1:int}>
	 */
	private array $pending = array();

	/**
	 * Set ids by "type|subtype" for this request.
	 *
	 * @var array<string,int|null>
	 */
	private array $sets = array();

	/**
	 * Re-entrancy guard (a sync reads the store, which may fire actions).
	 *
	 * @var bool
	 */
	private bool $flushing = false;

	/**
	 * Whether an import is running (syncs wait for its end).
	 *
	 * @var bool
	 */
	private bool $bulk = false;

	/**
	 * Constructor.
	 *
	 * @param Pivot         $pivot     Pivot.
	 * @param \Closure|null $rebuild   Queues a rebuild of a set: fn( int $pivotId ): void. Defaults to the job runner.
	 * @param \Closure|null $anonymous Whether this request is an anonymous read: fn(): bool.
	 * @param int           $max       Objects synced one by one per request before sets are rebuilt instead.
	 */
	public function __construct( private Pivot $pivot, private ?\Closure $rebuild = null, private ?\Closure $anonymous = null, private int $max = self::MAX_OBJECTS ) {}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'nfields/store/changed', array( $this, 'onStoreChanged' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'save_post', array( $this, 'onPostSaved' ), 20, 1 );
		add_action( 'created_term', array( $this, 'onTermSaved' ), 20, 1 );
		add_action( 'edited_term', array( $this, 'onTermSaved' ), 20, 1 );
		add_action( 'user_register', array( $this, 'onUserSaved' ), 20, 1 );
		add_action( 'profile_update', array( $this, 'onUserSaved' ), 20, 1 );
		add_action( 'nfields/query/before', array( $this, 'flush' ), 10, 0 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'shutdown', array( $this, 'onShutdown' ), 1, 0 );
		add_action( 'import_start', array( $this, 'beginBulk' ), 10, 0 );
		add_action( 'import_end', array( $this, 'endBulk' ), 20, 0 ); // After the reference remap (priority 10) so its writes are included.
		add_action( 'nfields/post_types/posts_moved', array( $this, 'onPostsMoved' ), 10, 3 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'nfields/upgraded', array( $this, 'onUpgraded' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * After an upgrade from before schema 10: rebuild the post sets once, which lists the same-name fields in use
	 * (Pivot::isBorrowed()).
	 *
	 * @param mixed $from Schema version before the upgrade.
	 * @return void
	 */
	public function onUpgraded( mixed $from ): void {
		if ( (int) $from < 10 ) {
			foreach ( $this->pivot->postSets() as $set ) {
				$this->queueRebuild( $set );
			}
		}
	}

	/**
	 * Action `import_start`: hold every sync until the import ends.
	 *
	 * @return void
	 */
	public function beginBulk(): void {
		$this->bulk = true;
	}

	/**
	 * Action `import_end`: sync the imported objects once (one rebuild job per set past the per-request cap).
	 *
	 * @return void
	 */
	public function endBulk(): void {
		$this->bulk = false;
		$this->flush( true );
	}

	/**
	 * Action `shutdown`: an import that stopped before `import_end` still gets its sync.
	 *
	 * @return void
	 */
	public function onShutdown(): void {
		$bulk       = $this->bulk;
		$this->bulk = false;
		$this->flush( $bulk );
	}

	/**
	 * Store changed an object.
	 *
	 * @param mixed $object_type Object type value.
	 * @param mixed $object_id   Object id.
	 * @return void
	 */
	public function onStoreChanged( mixed $object_type, mixed $object_id ): void {
		$type = ObjectType::tryFrom( (int) $object_type );
		if ( null !== $type ) {
			$this->mark( $type, (int) $object_id );
		}
	}

	/**
	 * Core saved a post.
	 *
	 * @param mixed $post_id Post id.
	 * @return void
	 */
	public function onPostSaved( mixed $post_id ): void {
		$this->mark( ObjectType::Post, (int) $post_id );
	}

	/**
	 * A chunk of posts changed post type. Their rows sit in the pivot set of the old type, so both sets are rebuilt
	 * (a rebuild that is already queued or running is not started twice).
	 *
	 * @param mixed $ids  Post ids moved.
	 * @param mixed $from Previous post type.
	 * @param mixed $to   New post type.
	 * @return void
	 */
	public function onPostsMoved( mixed $ids, mixed $from, mixed $to ): void {
		unset( $ids );
		if ( ! Upgrader::isCurrent() ) {
			return;
		}
		foreach ( array( (string) $from, (string) $to ) as $subtype ) {
			$set = '' === $subtype ? null : $this->pivot->findSetId( ObjectType::Post, $subtype );
			if ( null !== $set ) {
				$this->queueRebuild( $set );
			}
		}
		$this->sets = array(); // A set may have been created or dropped meanwhile.
	}

	/**
	 * Core created or edited a term.
	 *
	 * @param mixed $term_id Term id.
	 * @return void
	 */
	public function onTermSaved( mixed $term_id ): void {
		$this->mark( ObjectType::Term, (int) $term_id );
	}

	/**
	 * Core created or updated a user.
	 *
	 * @param mixed $user_id User id.
	 * @return void
	 */
	public function onUserSaved( mixed $user_id ): void {
		$this->mark( ObjectType::User, (int) $user_id );
	}

	/**
	 * Mark an object for a sync. Only posts, terms and users have pivot sets.
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object id.
	 * @return void
	 */
	public function mark( ObjectType $type, int $id ): void {
		if ( $id > 0 && in_array( $type, array( ObjectType::Post, ObjectType::Term, ObjectType::User ), true ) ) {
			$this->pending[ $type->value . '|' . $id ] = array( $type, $id );
		}
	}

	/**
	 * Number of objects waiting for a sync.
	 *
	 * @return int
	 */
	public function pending(): int {
		return count( $this->pending );
	}

	/**
	 * Sync every marked object (or queue rebuilds past the cap).
	 *
	 * @param bool $bulk The end of an import: past the cap every set gets a rebuild at once, since the rebuild redoes
	 *                   any row synced before it.
	 * @return void
	 */
	public function flush( bool $bulk = false ): void {
		if ( array() === $this->pending || $this->flushing || $this->bulk ) {
			return;
		}
		if ( $this->isAnonymousRead() || ! Upgrader::isCurrent() ) {
			// D-18: an anonymous read never writes. A schema that is behind has no tables to write to.
			$this->pending = array();
			return;
		}
		$this->flushing = true;
		$queue          = $this->pending;
		$this->pending  = array();
		$done           = $bulk && count( $queue ) > $this->max ? $this->max : 0;
		$rebuild        = array();
		try {
			foreach ( $queue as [ $type, $id ] ) {
				$set = $this->setOf( $type, $id );
				if ( null === $set ) {
					continue;
				}
				if ( $done >= $this->max ) {
					$rebuild[ $set ] = true;
					continue;
				}
				try {
					$this->pivot->syncObject( $set, $id );
				} catch ( \Throwable $e ) {
					// A failed sync costs a rebuild, never data: the typed tables stay the source of truth.
					$rebuild[ $set ] = true;
					do_action( 'nfields/pivot/sync_error', $e, $type->value, $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				}
				++$done;
			}
			foreach ( array_keys( $rebuild ) as $set ) {
				$this->queueRebuild( (int) $set );
			}
		} finally {
			$this->flushing = false;
		}
	}

	/**
	 * The pivot set of an object, or null when it has none (or no longer exists).
	 *
	 * @param ObjectType $type Object type.
	 * @param int        $id   Object id.
	 * @return int|null
	 */
	private function setOf( ObjectType $type, int $id ): ?int {
		$subtype = match ( $type ) {
			ObjectType::Post => (string) get_post_type( $id ),
			ObjectType::Term => $this->taxonomyOf( $id ),
			default          => '',
		};
		if ( '' === $subtype && ObjectType::User !== $type ) {
			return null;
		}
		// The generation changes when a set is created, so "no set" is not remembered past that.
		$memo = Pivot::generation() . '|' . $type->value . '|' . $subtype;
		if ( ! array_key_exists( $memo, $this->sets ) ) {
			$this->sets[ $memo ] = $this->pivot->findSetId( $type, $subtype );
		}
		return $this->sets[ $memo ];
	}

	/**
	 * Taxonomy of a term id ('' when unknown).
	 *
	 * @param int $id Term id.
	 * @return string
	 */
	private function taxonomyOf( int $id ): string {
		$term = get_term( $id );
		return $term instanceof \WP_Term ? $term->taxonomy : '';
	}

	/**
	 * Queue a rebuild of a set.
	 *
	 * @param int $pivotId Pivot set id.
	 * @return void
	 */
	private function queueRebuild( int $pivotId ): void {
		if ( null !== $this->rebuild ) {
			( $this->rebuild )( $pivotId );
			return;
		}
		\NFields\Plugin::jobs()->start( 'pivot_rebuild', array( 'pivot_id' => $pivotId ) );
	}

	/**
	 * Whether this request is an anonymous GET or HEAD (WP-CLI and cron are trusted).
	 *
	 * @return bool
	 */
	private function isAnonymousRead(): bool {
		if ( null !== $this->anonymous ) {
			return (bool) ( $this->anonymous )();
		}
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || is_user_logged_in() ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		return in_array( $method, array( 'GET', 'HEAD' ), true );
	}
}

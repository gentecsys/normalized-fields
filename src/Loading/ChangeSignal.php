<?php
/**
 * Tells WordPress and other plugins that stored values changed.
 *
 * @package NF
 */

namespace NFields\Loading;

use NFields\Backend\BackendInterface;
use NFields\Storage\ObjectType;
use NFields\Storage\ValueCache;

defined( 'ABSPATH' ) || exit;

/**
 * A write to NF's tables touches nothing core knows about, so caches built on core's signals would keep the old page or
 * query. Each object written is announced once per request, after its writes: through core's own `clean_post_cache()`,
 * `clean_term_cache()`, `clean_user_cache()` or `clean_comment_cache()`, which also drop core's caches of it, and the
 * action `nfields/cache/changed`. Changes to many objects at once fire `nfields/cache/reset`.
 *
 * It works the other way too: when anything cleans an object with those functions, NF drops what it cached of it.
 */
final class ChangeSignal {

	/**
	 * Objects held before they are announced early, so a long import doesn't collect them all.
	 */
	private const MAX_HELD = 200;

	/**
	 * Objects written and not announced yet: "blog|type|id" => blog ID, type, ID.
	 *
	 * @var array<string,array{0:int,1:ObjectType,2:int}>
	 */
	private array $pending = array();

	/**
	 * Depth of muted() calls.
	 *
	 * @var int
	 */
	private int $muted = 0;

	/**
	 * Constructor.
	 *
	 * @param BackendInterface $db Backend.
	 */
	public function __construct( private BackendInterface $db ) {}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'nfields/store/changed', array( $this, 'onStoreChanged' ), 50, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'nfields/cache/reset', array( $this, 'onReset' ), 1, 0 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'clean_post_cache', array( $this, 'onPostCleaned' ), 1, 1 );
		add_action( 'clean_term_cache', array( $this, 'onTermsCleaned' ), 1, 1 );
		add_action( 'clean_user_cache', array( $this, 'onUserCleaned' ), 1, 1 );
		add_action( 'clean_comment_cache', array( $this, 'onCommentCleaned' ), 1, 1 );
		add_action( 'shutdown', array( $this, 'flush' ), 5, 0 ); // After the pivot sync, before page caches purge.
	}

	/**
	 * Run writes that change nothing a visitor sees (values copied from post meta) without announcing them.
	 *
	 * @param \Closure $callback Writes.
	 * @return mixed What it returns.
	 */
	public function muted( \Closure $callback ): mixed {
		++$this->muted;
		try {
			return $callback();
		} finally {
			--$this->muted;
		}
	}

	/**
	 * Action `nfields/store/changed`.
	 *
	 * @param mixed $object_type Object type value.
	 * @param mixed $object_id   Object ID.
	 * @return void
	 */
	public function onStoreChanged( mixed $object_type, mixed $object_id ): void {
		$type = ObjectType::tryFrom( (int) $object_type );
		if ( null === $type || $this->muted > 0 ) {
			return;
		}
		$blog = get_current_blog_id();

		$this->pending[ $blog . '|' . $type->value . '|' . (int) $object_id ] = array( $blog, $type, (int) $object_id );
		if ( count( $this->pending ) >= self::MAX_HELD ) {
			$this->flush();
		}
	}

	/**
	 * Announce the objects written so far.
	 *
	 * @return void
	 */
	public function flush(): void {
		$pending       = $this->pending;
		$this->pending = array();
		foreach ( $pending as list( $blog, $type, $id ) ) {
			$switch = get_current_blog_id() !== $blog;
			if ( $switch ) {
				switch_to_blog( $blog );
			}
			match ( $type ) {
				ObjectType::Post    => clean_post_cache( $id ),
				ObjectType::Term    => clean_term_cache( $id, '', false ),
				ObjectType::User    => clean_user_cache( $id ),
				ObjectType::Comment => clean_comment_cache( $id ),
				default             => null,
			};
			/**
			 * Fires once per request for an object whose NF values changed, after core's cache of it was cleaned. Options
			 * pages have no core signal, so a page cache that shows their values can purge here.
			 *
			 * @param string $type 'post', 'term', 'user', 'comment' or 'option'.
			 * @param int    $id   Object ID; 0 for options.
			 */
			do_action( 'nfields/cache/changed', strtolower( $type->name ), $id ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Action `nfields/cache/reset`: queries cached by core may have used the values too.
	 *
	 * @return void
	 */
	public function onReset(): void {
		foreach ( array( 'posts', 'terms', 'users', 'comment' ) as $group ) {
			wp_cache_set( 'last_changed', microtime(), $group );
		}
	}

	/**
	 * Action `clean_post_cache`.
	 *
	 * @param mixed $id Post ID.
	 * @return void
	 */
	public function onPostCleaned( mixed $id ): void {
		ValueCache::changed( $this->db, ObjectType::Post, (int) $id );
	}

	/**
	 * Action `clean_term_cache`.
	 *
	 * @param mixed $ids Term IDs.
	 * @return void
	 */
	public function onTermsCleaned( mixed $ids ): void {
		foreach ( (array) $ids as $id ) {
			ValueCache::changed( $this->db, ObjectType::Term, (int) $id );
		}
	}

	/**
	 * Action `clean_user_cache`.
	 *
	 * @param mixed $id User ID.
	 * @return void
	 */
	public function onUserCleaned( mixed $id ): void {
		ValueCache::changed( $this->db, ObjectType::User, (int) $id );
	}

	/**
	 * Action `clean_comment_cache`.
	 *
	 * @param mixed $id Comment ID.
	 * @return void
	 */
	public function onCommentCleaned( mixed $id ): void {
		ValueCache::changed( $this->db, ObjectType::Comment, (int) $id );
	}
}

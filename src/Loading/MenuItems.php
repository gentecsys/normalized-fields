<?php
/**
 * Whether NF holds anything for navigation menu items.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Loading;

use NFields\Install\Upgrader;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Core asks every menu item of every page for meta such as `type` and `description`. Where a field has one of those
 * names, each menu was loaded from the typed tables only to find nothing, as few sites put fields on menu items.
 * The answer is kept in an autoloaded option: worked out in the admin, and corrected by the first write to a menu item.
 * No option means not known, and menu items load as any other post.
 */
final class MenuItems {

	/**
	 * Option: '1' when a menu item may hold an NF value, '0' when none does.
	 */
	public const OPTION = 'nfields_menu_items_hold';

	/**
	 * Post type of a menu item.
	 */
	private const TYPE = 'nav_menu_item';

	/**
	 * Most menu items checked; a site with more is taken to hold values.
	 */
	private const LIMIT = 5000;

	/**
	 * Constructor.
	 *
	 * @param Store $store Store.
	 */
	public function __construct( private Store $store ) {}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'nfields/store/changed', array( $this, 'onStoreChanged' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'nfields/upgraded', array( $this, 'check' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'admin_init', array( $this, 'checkOnce' ) );
	}

	/**
	 * Whether a post is a menu item and no menu item holds an NF value.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function holdsNothing( int $post_id ): bool {
		// The type first: it is in memory, while an option that was never stored costs a query.
		return self::TYPE === get_post_type( $post_id ) && '0' === get_option( self::OPTION );
	}

	/**
	 * A store write happened: from the first one to a menu item, menu items load again.
	 *
	 * @param mixed $object_type Object type value.
	 * @param mixed $object_id   Object ID.
	 * @return void
	 */
	public function onStoreChanged( mixed $object_type, mixed $object_id ): void {
		if ( ObjectType::Post->value === $object_type && self::TYPE === get_post_type( (int) $object_id ) && '1' !== get_option( self::OPTION ) ) {
			update_option( self::OPTION, '1', true );
		}
	}

	/**
	 * Work the answer out when it isn't known yet (admin requests).
	 *
	 * @return void
	 */
	public function checkOnce(): void {
		if ( false === get_option( self::OPTION ) && Upgrader::isCurrent() ) {
			$this->check();
		}
	}

	/**
	 * Work the answer out and store it.
	 *
	 * @return void
	 */
	public function check(): void {
		$holds = $this->any();
		update_option( self::OPTION, $holds ? '1' : '0', true );
		if ( ! $holds && $this->any() ) {
			update_option( self::OPTION, '1', true ); // Written by another request between the check and the option.
		}
	}

	/**
	 * Whether any menu item holds an NF value.
	 *
	 * @return bool
	 */
	private function any(): bool {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT %d", self::TYPE, self::LIMIT + 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( count( $ids ) > self::LIMIT ) {
			return true;
		}
		foreach ( array_chunk( array_map( 'intval', $ids ), ResultSetRegistry::BATCH_CAP ) as $chunk ) {
			if ( array() !== array_filter( $this->store->topLevelWithValuesMany( ObjectType::Post, $chunk ) ) ) {
				return true;
			}
		}
		return false;
	}
}

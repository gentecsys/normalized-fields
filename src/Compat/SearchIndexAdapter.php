<?php
/**
 * Relevanssi: index NF text fields and reindex when NF values change.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

use NFields\Install\Upgrader;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Relevanssi builds its index from post content and `wp_postmeta`, so NF-only values are missing from it. This adapter
 * adds the post's text and textarea values (top level, inside groups and inside Series rows) to the content Relevanssi indexes, and asks it to reindex a post
 * once, at shutdown, after NF changed that post's values. Reads only; it never writes an NF table.
 *
 * It follows Relevanssi's custom field setting (`relevanssi_index_fields`), as Relevanssi does for values in
 * `wp_postmeta`: none (the default) adds nothing, `all` and `visible` add every NF text field, and a comma-separated
 * list adds only the fields named in it.
 */
final class SearchIndexAdapter implements AdapterInterface {

	/**
	 * Most posts reindexed at shutdown in one request; Relevanssi's own batch indexer covers the rest.
	 */
	private const MAX_REINDEX = 50;

	/**
	 * Posts whose NF values changed in this request.
	 *
	 * @var array<int,true>
	 */
	private array $queued = array();

	/**
	 * Constructor.
	 *
	 * @param Store         $store   Value store.
	 * @param \Closure      $fields  Returns every field row (`FieldMap::rows()` shape).
	 * @param \Closure|null $reindex Reindexes one post; null calls Relevanssi.
	 * @param string[]|null $plugins Active plugin files, or null to read them.
	 */
	public function __construct( private Store $store, private \Closure $fields, private ?\Closure $reindex = null, private ?array $plugins = null ) {}

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'search-index';
	}

	/**
	 * Whether Relevanssi (free or Premium) is active.
	 */
	public function targetActive(): bool {
		return $this->has( 'relevanssi' ) || $this->has( 'relevanssi-premium' );
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'relevanssi_content_to_index', array( $this, 'content' ), 10, 2 );
		add_action( 'nfields/store/changed', array( $this, 'onStoreChanged' ), 30, 2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		add_action( 'shutdown', array( $this, 'flush' ), 5, 0 );
	}

	/**
	 * Filter: append NF text values to the content Relevanssi indexes.
	 *
	 * @param mixed $content Content to index.
	 * @param mixed $post    Post being indexed.
	 * @return mixed
	 */
	public function content( mixed $content, mixed $post ): mixed {
		$id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : 0;
		if ( $id < 1 || ! is_string( $content ) || ! Upgrader::isCurrent() ) {
			return $content;
		}
		$text = $this->text( $id );
		return '' === $text ? $content : $content . ' ' . $text;
	}

	/**
	 * Action: NF changed an object's values.
	 *
	 * @param mixed $objectType Object type value.
	 * @param mixed $objectId   Object ID.
	 */
	public function onStoreChanged( mixed $objectType, mixed $objectId ): void {
		if ( ObjectType::Post->value === (int) $objectType && (int) $objectId > 0 ) {
			$this->queued[ (int) $objectId ] = true;
		}
	}

	/**
	 * Reindex the changed posts once.
	 */
	public function flush(): void {
		$ids          = array_slice( array_keys( $this->queued ), 0, self::MAX_REINDEX );
		$this->queued = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->reindex ) {
				( $this->reindex )( $id );
			} elseif ( function_exists( 'relevanssi_insert_edit' ) ) {
				relevanssi_insert_edit( $id );
			}
		}
	}

	/**
	 * Text and textarea values of a post's top-level fields, joined by spaces.
	 *
	 * @param int $id Post ID.
	 */
	public function text( int $id ): string {
		$names = $this->indexedNames();
		if ( array() === $names ) {
			return '';
		}
		$parts = array();
		foreach ( ( new SearchableText( $this->store, $this->fields ) )->values( $id ) as $entry ) {
			if ( null === $names || isset( $names[ $entry['name'] ] ) ) {
				$parts[] = $entry['value'];
			}
		}
		return implode( ' ', $parts );
	}

	/**
	 * Field names Relevanssi's custom field setting asks for: null for every field, an empty array for none.
	 *
	 * @return array<string,true>|null
	 */
	private function indexedNames(): ?array {
		$setting = trim( (string) get_option( 'relevanssi_index_fields', '' ) );
		if ( '' === $setting || 'none' === $setting ) {
			return array();
		}
		if ( 'all' === $setting || 'visible' === $setting ) {
			return null;
		}
		$names = array();
		foreach ( explode( ',', $setting ) as $name ) {
			$name = trim( $name );
			if ( '' !== $name ) {
				$names[ $name ] = true;
			}
		}
		return $names;
	}

	/**
	 * Whether a plugin folder is among the active plugins.
	 *
	 * @param string $folder Plugin folder.
	 */
	private function has( string $folder ): bool {
		$plugins = $this->plugins ?? array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		foreach ( $plugins as $file ) {
			if ( str_starts_with( $file, $folder . '/' ) ) {
				return true;
			}
		}
		return false;
	}
}

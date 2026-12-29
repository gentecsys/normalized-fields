<?php
/**
 * SearchWP: supply NF text values for the custom fields an engine indexes.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

use NFields\Install\Upgrader;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * SearchWP indexes the custom fields (meta keys) each engine source lists, reading `wp_postmeta`. For a listed key that
 * has no postmeta value, this adapter supplies the NF text under that field name: a top-level text field, or all the
 * text inside a group or Series of that name. Only keys the engine lists are served, so SearchWP's own field settings
 * decide what is indexed. Reads only; it never writes an NF table.
 */
final class SearchWpAdapter implements AdapterInterface {

	/**
	 * Shared collector.
	 *
	 * @var SearchableText|null
	 */
	private ?SearchableText $text = null;

	/**
	 * Constructor.
	 *
	 * @param Store         $store   Value store.
	 * @param \Closure      $fields  Returns every field row (`FieldMap::rows()` shape).
	 * @param string[]|null $plugins Active plugin files, or null to read them.
	 */
	public function __construct( private Store $store, private \Closure $fields, private ?array $plugins = null ) {}

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'searchwp-index';
	}

	/**
	 * Whether SearchWP is active.
	 */
	public function targetActive(): bool {
		$plugins = $this->plugins ?? array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		foreach ( $plugins as $file ) {
			if ( str_starts_with( $file, 'searchwp/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'searchwp\source\post\attributes\meta', array( $this, 'meta' ), 10, 2 );
		add_action( 'nfields/store/changed', array( $this, 'forget' ), 30, 0 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * Drop the values read so far (NF changed a value).
	 */
	public function forget(): void {
		$this->text = null;
	}

	/**
	 * Filter: the value SearchWP indexes for one meta key of a post.
	 *
	 * @param mixed $value Value read from `wp_postmeta`.
	 * @param mixed $args  SearchWP arguments: the `post` (object or ID) and the `meta_key`.
	 * @return mixed
	 */
	public function meta( mixed $value, mixed $args ): mixed {
		if ( ! is_array( $args ) || ! $this->empty( $value ) || ! Upgrader::isCurrent() ) {
			return $value;
		}
		$post = $args['post'] ?? ( $args['post_id'] ?? 0 );
		$id   = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : (int) $post;
		$key  = isset( $args['meta_key'] ) ? (string) $args['meta_key'] : '';
		if ( $id < 1 || '' === $key ) {
			return $value;
		}
		$parts = array();
		foreach ( $this->text()->values( $id ) as $entry ) {
			if ( $entry['name'] === $key ) {
				$parts[] = $entry['value'];
			}
		}
		return array() === $parts ? $value : implode( ' ', $parts );
	}

	/**
	 * The collector, kept so one post's values are read once for all the keys SearchWP asks for.
	 */
	private function text(): SearchableText {
		if ( null === $this->text ) {
			$this->text = new SearchableText( $this->store, $this->fields );
		}
		return $this->text;
	}

	/**
	 * Whether SearchWP found nothing in postmeta.
	 *
	 * @param mixed $value Value.
	 */
	private function empty( mixed $value ): bool {
		return null === $value || '' === $value || array() === $value;
	}
}

<?php
/**
 * Translation adapter (Polylang, WPML): copies NF field values between translations.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Compat;

use NFields\Install\Upgrader;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;
use NFields\Storage\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Applies each field's translation mode when a translation plugin creates, synchronises or duplicates a post.
 *
 * Plugins copy `wp_postmeta` rows, which hold nothing for NF fields, so NF copies its own values: scalar and
 * multi-valued fields, and Series rows. Modes: `copy` (on creation and on every sync), `copy_once` (on creation
 * only), `translate` (copied only when WPML duplicates the post, as a starting point for the translator), `ignore`
 * (never). Group fields are not copied yet. Writes nothing while the schema is behind.
 */
final class TranslationAdapter implements AdapterInterface {

	public const CONTEXT_SYNC      = 'sync';
	public const CONTEXT_CREATE    = 'create';
	public const CONTEXT_DUPLICATE = 'duplicate';

	/**
	 * Modes applied per context.
	 *
	 * @var array<string,TranslationMode[]>
	 */
	private const APPLIES = array(
		self::CONTEXT_SYNC      => array( TranslationMode::Copy ),
		self::CONTEXT_CREATE    => array( TranslationMode::Copy, TranslationMode::CopyOnce ),
		self::CONTEXT_DUPLICATE => array( TranslationMode::Copy, TranslationMode::CopyOnce, TranslationMode::Translate ),
	);

	/**
	 * Constructor.
	 *
	 * @param Store         $store     Value store.
	 * @param FieldMap      $fields    Field map.
	 * @param \Closure      $fieldsFor Top-level field definitions of a post: fn( int ): array<int,array<string,mixed>>.
	 * @param string[]|null $plugins   Active plugin files, or null to read them.
	 */
	public function __construct( private Store $store, private FieldMap $fields, private \Closure $fieldsFor, private ?array $plugins = null ) {}

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'translation';
	}

	/**
	 * Whether Polylang or WPML is active.
	 */
	public function targetActive(): bool {
		foreach ( array( 'polylang', 'polylang-pro', 'sitepress-multilingual-cms' ) as $folder ) {
			if ( $this->has( $folder ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Add the hooks.
	 */
	public function register(): void {
		add_filter( 'pll_copy_post_metas', array( $this, 'onPolylangCopy' ), 10, 5 );
		add_action( 'icl_make_duplicate', array( $this, 'onWpmlDuplicate' ), 10, 4 );
	}

	/**
	 * Polylang copies its post meta keys: copy NF's values alongside, and return the keys unchanged.
	 *
	 * @param mixed $keys Meta keys Polylang copies.
	 * @param mixed $sync True when synchronising an existing translation, false when creating one.
	 * @param mixed $from Source post ID.
	 * @param mixed $to   Target post ID.
	 * @param mixed $lang Target language (unused).
	 * @return mixed
	 */
	public function onPolylangCopy( mixed $keys, mixed $sync = false, mixed $from = 0, mixed $to = 0, mixed $lang = '' ): mixed {
		unset( $lang );
		$this->copy( (int) $from, (int) $to, $sync ? self::CONTEXT_SYNC : self::CONTEXT_CREATE );
		return $keys;
	}

	/**
	 * WPML made a duplicate of a post.
	 *
	 * @param mixed $master Source post ID.
	 * @param mixed $lang   Target language (unused).
	 * @param mixed $post   Post data (unused).
	 * @param mixed $id     New post ID.
	 */
	public function onWpmlDuplicate( mixed $master, mixed $lang = '', mixed $post = null, mixed $id = 0 ): void {
		unset( $lang, $post );
		$this->copy( (int) $master, (int) $id, self::CONTEXT_DUPLICATE );
	}

	/**
	 * Copy the fields whose mode applies in this context from one post to another.
	 *
	 * @param int    $from    Source post ID.
	 * @param int    $to      Target post ID.
	 * @param string $context One of the CONTEXT_ constants.
	 * @return string[] Keys of the fields written.
	 */
	public function copy( int $from, int $to, string $context ): array {
		if ( $from < 1 || $to < 1 || $from === $to || ! isset( self::APPLIES[ $context ] ) ) {
			return array();
		}
		if ( ! Upgrader::isCurrent() ) {
			if ( false === get_option( Upgrader::NEEDS_RESYNC ) ) {
				update_option( Upgrader::NEEDS_RESYNC, 1, false );
			}
			do_action( 'nfields/compat/translation_schema_behind', $from, $to ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return array();
		}
		$written = array();
		foreach ( ( $this->fieldsFor )( $from ) as $field ) {
			$key = (string) ( $field['key'] ?? '' );
			/**
			 * The translation mode of a field (`ignore`, `copy`, `copy_once` or `translate`).
			 *
			 * @param string              $mode  Mode taken from the field definition.
			 * @param array<string,mixed> $field Field definition.
			 * @param string              $context `create`, `sync` or `duplicate`.
			 */
			$mode = TranslationMode::tryFrom( (string) apply_filters( 'nfields/compat/translation_mode', TranslationMode::fromField( $field )->value, $field, $context ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			if ( '' === $key || null === $mode || ! in_array( $mode, self::APPLIES[ $context ], true ) ) {
				continue;
			}
			try {
				if ( $this->copyField( $from, $to, $key, TranslationMode::CopyOnce === $mode ) ) {
					$written[] = $key;
				}
			} catch ( \Throwable $e ) {
				// A field NF cannot copy (for example a nested Series) must not break the translation plugin's save.
				do_action( 'nfields/meta/error', $e, $key, $to ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			}
		}
		if ( array() !== $written ) {
			do_action( 'nfields/compat/translation_copied', $from, $to, $written ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		}
		return $written;
	}

	/**
	 * Copy one field. A source with no value clears the target, except for copy-once fields, which never overwrite.
	 *
	 * @param int    $from Source post ID.
	 * @param int    $to   Target post ID.
	 * @param string $key  Field key.
	 * @param bool   $once Only write when the target holds nothing.
	 * @return bool Whether the target was written.
	 */
	private function copyField( int $from, int $to, string $key, bool $once ): bool {
		$def = $this->fields->byKey( $key );
		if ( null === $def || $def->parentId > 0 || DataTable::None === $def->table ) {
			return false;
		}
		$post = ObjectType::Post;
		if ( DataTable::Rows === $def->table ) {
			$names = array();
			foreach ( $this->fields->children( $def->id ) as $sub ) {
				$names[ $sub->name ] = true;
			}
			$rows = array_map( static fn( array $row ): array => array_intersect_key( $row, $names ), $this->store->getStoredRows( $post, $from, $key ) );
			$have = $this->store->getStoredRows( $post, $to, $key );
			if ( $once && array() !== $have ) {
				return false;
			}
			$same = array_map( static fn( array $row ): array => array_intersect_key( $row, $names ), $have );
			if ( $same === $rows ) {
				return false;
			}
			$this->store->setRows( $post, $to, $key, $rows );
			return true;
		}
		$value = $this->store->get( $post, $from, $key );
		$have  = $this->store->get( $post, $to, $key );
		$empty = static fn( mixed $v ): bool => null === $v || array() === $v;
		if ( $once && ! $empty( $have ) ) {
			return false;
		}
		if ( $value === $have || ( $empty( $value ) && $empty( $have ) ) ) {
			return false;
		}
		if ( $empty( $value ) ) {
			$this->store->delete( $post, $to, $key );
		} else {
			$this->store->set( $post, $to, $key, $value );
		}
		return true;
	}

	/**
	 * Whether a plugin folder is among the active plugins.
	 *
	 * @param string $folder Plugin folder.
	 */
	private function has( string $folder ): bool {
		$plugins = $this->plugins;
		if ( null === $plugins ) {
			$plugins = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
			if ( is_multisite() ) {
				$plugins = array_merge( $plugins, array_map( 'strval', array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
			}
		}
		foreach ( $plugins as $file ) {
			if ( str_starts_with( $file, $folder . '/' ) ) {
				return true;
			}
		}
		return false;
	}
}

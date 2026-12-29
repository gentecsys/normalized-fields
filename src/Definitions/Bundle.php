<?php
/**
 * Export and import of post type, taxonomy and options page definitions as NF JSON.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Definitions;

use NFields\Admin\OptionsPageRegistry;
use NFields\PostTypes\PostTypeRegistry;
use NFields\PostTypes\PostTypeValidator;
use NFields\Taxonomies\TaxonomyRegistry;
use NFields\Taxonomies\TaxonomyValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a bundle from the stored definitions, previews what an import would change, and applies it with a choice per item.
 * Every item to be written is validated before the first write, so one bad item changes nothing.
 */
final class Bundle {

	/**
	 * Bundle key => the field that names an item.
	 */
	public const KINDS = array(
		'post_types'    => 'key',
		'taxonomies'    => 'key',
		'options_pages' => 'slug',
	);

	/**
	 * Most items one bundle may hold.
	 */
	public const MAX_ITEMS = 500;

	/**
	 * Format version of the bundle.
	 */
	public const VERSION = 1;

	/**
	 * Constructor.
	 *
	 * @param PostTypeRegistry    $types      Post types.
	 * @param TaxonomyRegistry    $taxonomies Taxonomies.
	 * @param OptionsPageRegistry $pages      Options pages.
	 */
	public function __construct(
		private readonly PostTypeRegistry $types,
		private readonly TaxonomyRegistry $taxonomies,
		private readonly OptionsPageRegistry $pages
	) {}

	/**
	 * Export stored definitions.
	 *
	 * @param array<string,string[]> $selection Kind => keys. An empty list takes every item of the kind; a kind that is not named is left out. An empty selection exports everything.
	 * @return array<string,mixed> The bundle. Options pages added in code are not stored, so they are not exported.
	 */
	public function export( array $selection = array() ): array {
		$out = array(
			'nfields_schema_version' => self::VERSION,
			'exported'               => gmdate( 'c' ),
			'collections'            => array(),
		);
		foreach ( array_keys( self::KINDS ) as $kind ) {
			if ( array() !== $selection && ! isset( $selection[ $kind ] ) ) {
				continue;
			}
			$want  = array_map( 'strval', (array) ( $selection[ $kind ] ?? array() ) );
			$items = array();
			foreach ( $this->stored( $kind ) as $key => $def ) {
				if ( array() === $want || in_array( (string) $key, $want, true ) ) {
					$items[] = $def;
				}
			}
			if ( array() !== $items ) {
				$out[ $kind ] = $items;
			}
		}
		return $out;
	}

	/**
	 * One stored definition.
	 *
	 * @param string $kind Bundle kind (`post_types`, `taxonomies`, `options_pages`).
	 * @param string $key  Key or slug.
	 * @return array<string,mixed>|null
	 */
	public function item( string $kind, string $key ): ?array {
		return $this->stored( $kind )[ $key ] ?? null;
	}

	/**
	 * Say what importing the bundle would do, item by item.
	 *
	 * @param array<string,mixed> $bundle   Decoded bundle.
	 * @param string[]            $takeOver `kind:key` of items that something else has registered and NF takes over, so that registration is no clash.
	 * @return array{items:array<int,array<string,mixed>>,valid:bool}|\WP_Error
	 */
	public function preview( array $bundle, array $takeOver = array() ): array|\WP_Error {
		$plan = $this->plan( $bundle, array(), $takeOver );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$items = array();
		$valid = true;
		foreach ( $plan as $row ) {
			unset( $row['def'], $row['raw'], $row['take'] );
			$valid   = $valid && ( 'skip' === $row['action'] || array() === $row['errors'] );
			$items[] = $row;
		}
		return array(
			'items' => $items,
			'valid' => $valid,
		);
	}

	/**
	 * Import the bundle.
	 *
	 * @param array<string,mixed> $bundle  Decoded bundle.
	 * @param array<string,mixed> $choices `kind:key` => `skip`, `replace` or `new_key`, with `key` for the new key.
	 *                                     An item that is new is created; one that is identical or changed is skipped unless a choice says otherwise.
	 * @param string[]            $takeOver `kind:key` of items that something else has registered and NF takes over.
	 * @return array{saved:string[],skipped:string[],errors:array<string,string[]>}|\WP_Error Nothing is written when `errors` is not empty.
	 */
	public function apply( array $bundle, array $choices, array $takeOver = array() ): array|\WP_Error {
		$plan = $this->plan( $bundle, $choices, $takeOver );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$errors = array();
		foreach ( $plan as $row ) {
			if ( 'skip' !== $row['action'] && array() !== $row['errors'] ) {
				$errors[ $row['kind'] . ':' . $row['key'] ] = array_values( $row['errors'] );
			}
		}
		if ( array() !== $errors ) {
			return array(
				'saved'   => array(),
				'skipped' => array(),
				'errors'  => $errors,
			);
		}
		$saved   = array();
		$skipped = array();
		foreach ( $plan as $row ) {
			$id = $row['kind'] . ':' . $row['target'];
			if ( 'skip' === $row['action'] ) {
				$skipped[] = $row['kind'] . ':' . $row['key'];
				continue;
			}
			$existing = 'replace' === $row['action'] && 'new' !== $row['status'] ? $row['target'] : '';
			$result   = $this->save( $row['kind'], $row['def'], $existing, ! empty( $row['take'] ) );
			if ( is_wp_error( $result ) ) {
				$errors[ $id ] = array( $result->get_error_message() );
				continue;
			}
			$saved[] = $id;
		}
		return array(
			'saved'   => $saved,
			'skipped' => $skipped,
			'errors'  => $errors,
		);
	}

	/**
	 * Work out, for every item of a bundle, its status, its choice and its validated form.
	 *
	 * @param array<string,mixed> $bundle  Decoded bundle.
	 * @param array<string,mixed> $choices  Choices by `kind:key`.
	 * @param string[]            $takeOver `kind:key` of items another registration already holds.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private function plan( array $bundle, array $choices, array $takeOver = array() ): array|\WP_Error {
		if ( self::VERSION !== ( $bundle['nfields_schema_version'] ?? null ) ) {
			return new \WP_Error( 'nfields_bundle_version', __( 'This file is not an NF export, or comes from a newer version.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		$count = 0;
		foreach ( array_keys( self::KINDS ) as $kind ) {
			if ( isset( $bundle[ $kind ] ) && ! is_array( $bundle[ $kind ] ) ) {
				return new \WP_Error( 'nfields_bundle_invalid', __( 'The file is not valid.', 'normalized-fields' ), array( 'status' => 400 ) );
			}
			$count += count( (array) ( $bundle[ $kind ] ?? array() ) );
		}
		if ( $count > self::MAX_ITEMS ) {
			return new \WP_Error( 'nfields_bundle_too_large', __( 'The file holds too many items.', 'normalized-fields' ), array( 'status' => 413 ) );
		}
		$rows = array();
		// Keys the batch will hold, per kind, so two items cannot take the same key.
		$claimed = array();
		foreach ( self::KINDS as $kind => $field ) {
			$stored = $this->stored( $kind );
			foreach ( array_values( (array) ( $bundle[ $kind ] ?? array() ) ) as $i => $raw ) {
				$raw = is_array( $raw ) ? $raw : array();
				$key = sanitize_key( (string) ( $raw[ $field ] ?? '' ) );
				$row = array(
					'kind'    => $kind,
					'key'     => '' === $key ? (string) $i : $key,
					'target'  => $key,
					'status'  => 'new',
					'action'  => 'import',
					'changes' => array(),
					'errors'  => array(),
					'def'     => array(),
				);
				$id  = $kind . ':' . $row['key'];
				if ( '' === $key ) {
					$row['status']   = 'invalid';
					$row['action']   = 'skip';
					$row['errors'][] = __( 'The item has no key.', 'normalized-fields' );
					$rows[]          = $row;
					continue;
				}
				$choice = is_array( $choices[ $id ] ?? null ) ? $choices[ $id ] : array( 'action' => (string) ( $choices[ $id ] ?? '' ) );
				$exists = isset( $stored[ $key ] );
				if ( $exists ) {
					$validated = $this->validate( $kind, $raw, $this->taken( $kind, $key, $claimed ), true );
					if ( is_wp_error( $validated ) ) {
						$row['status'] = 'invalid';
						$row['errors'] = array_merge( $row['errors'], self::messages( $validated ) );
					} else {
						$row['changes'] = self::diff( $stored[ $key ], $validated );
						$row['status']  = array() === $row['changes'] ? 'identical' : 'changed';
					}
					$row['action'] = 'skip';
				}
				$action = (string) ( $choice['action'] ?? '' );
				if ( in_array( $action, array( 'skip', 'replace', 'new_key' ), true ) ) {
					$row['action'] = $action;
				} elseif ( ! $exists ) {
					$row['action'] = 'import';
				}
				if ( 'new_key' === $row['action'] ) {
					$row['target'] = sanitize_key( (string) ( $choice['key'] ?? '' ) );
					if ( '' === $row['target'] ) {
						$row['errors'][] = __( 'Enter the new key.', 'normalized-fields' );
					} else {
						$raw[ $field ] = $row['target'];
					}
				}
				if ( 'skip' !== $row['action'] && array() === $row['errors'] ) {
					$own         = 'replace' === $row['action'] && $exists ? $key : '';
					$row['take'] = ! $exists && $row['target'] === $key && in_array( $id, $takeOver, true );
					$validated   = $this->validate( $kind, $raw, $this->taken( $kind, $own, $claimed ), '' !== $own || $row['take'] );
					if ( is_wp_error( $validated ) ) {
						$row['errors'] = array_merge( $row['errors'], self::messages( $validated ) );
					} elseif ( 'options_pages' === $kind && ! isset( $stored[ $validated['slug'] ] ) && OptionsPageRegistry::clashesWithAdmin( $validated['slug'] ) ) {
						$row['errors'][] = __( 'This menu slug clashes with an existing admin page.', 'normalized-fields' );
					} else {
						$row['def']                               = $validated;
						$claimed[ $kind ][ $validated[ $field ] ] = true;
					}
				}
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * Keys a new or renamed item may not take: every stored key except the one being replaced, plus keys the batch already holds.
	 *
	 * @param string                           $kind    Kind.
	 * @param string                           $own     Key being replaced, or ''.
	 * @param array<string,array<string,bool>> $claimed Keys claimed by earlier items.
	 * @return string[]
	 */
	private function taken( string $kind, string $own, array $claimed ): array {
		$keys = array_map( 'strval', array_keys( 'options_pages' === $kind ? $this->pages->all() : $this->stored( $kind ) ) );
		$keys = array_merge( $keys, array_map( 'strval', array_keys( $claimed[ $kind ] ?? array() ) ) );
		return array_values( array_diff( $keys, array( $own ) ) );
	}

	/**
	 * What a validator refused: its message per setting when it gives them, else its one message.
	 *
	 * @param \WP_Error $error Validator error.
	 * @return string[]
	 */
	private static function messages( \WP_Error $error ): array {
		$data   = $error->get_error_data();
		$fields = is_array( $data ) && is_array( $data['errors'] ?? null ) ? array_filter( $data['errors'], 'is_string' ) : array();
		return array() === $fields ? array( $error->get_error_message() ) : array_values( $fields );
	}

	/**
	 * Run the kind's validator.
	 *
	 * @param string              $kind  Kind.
	 * @param array<string,mixed> $raw   Raw item.
	 * @param string[]            $taken Keys that are taken.
	 * @param bool                $own   Whether an existing definition is being replaced.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function validate( string $kind, array $raw, array $taken, bool $own ): array|\WP_Error {
		return match ( $kind ) {
			'post_types'    => PostTypeValidator::validate( $raw, $taken, $this->types->lookups( $raw, $own ) ),
			'taxonomies'    => TaxonomyValidator::validate( $raw, $taken, $this->taxonomies->lookups( $own ) ),
			default         => OptionsPageRegistry::validate( $raw, $taken ),
		};
	}

	/**
	 * Write one validated item.
	 *
	 * @param string              $kind     Kind.
	 * @param array<string,mixed> $def      Validated definition.
	 * @param string              $existing Key being replaced, or '' to create.
	 * @param bool                $takeOver Whether something else has registered the key and NF takes it over.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function save( string $kind, array $def, string $existing, bool $takeOver = false ): array|\WP_Error {
		return match ( $kind ) {
			'post_types' => $this->types->save( $def, $existing, $takeOver ),
			'taxonomies' => $this->taxonomies->save( $def, $existing, $takeOver ),
			default      => $this->pages->save( $def, $existing ),
		};
	}

	/**
	 * Stored items of a kind.
	 *
	 * @param string $kind Kind.
	 * @return array<string,array<string,mixed>>
	 */
	private function stored( string $kind ): array {
		$all = match ( $kind ) {
			'post_types' => $this->types->all(),
			'taxonomies' => $this->taxonomies->all(),
			default      => $this->pages->stored(),
		};
		$out = array();
		foreach ( $all as $key => $def ) {
			$out[ (string) $key ] = $def;
		}
		return $out;
	}

	/**
	 * Top-level settings whose value differs.
	 *
	 * @param array<string,mixed> $old Stored.
	 * @param array<string,mixed> $incoming Incoming, validated.
	 * @return string[]
	 */
	public static function diff( array $old, array $incoming ): array {
		$out = array();
		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $incoming ) ) ) as $name ) {
			if ( wp_json_encode( self::sorted( $old[ $name ] ?? null ) ) !== wp_json_encode( self::sorted( $incoming[ $name ] ?? null ) ) ) {
				$out[] = (string) $name;
			}
		}
		return $out;
	}

	/**
	 * Sort array keys recursively so the order of settings does not count as a difference.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function sorted( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$value = array_map( array( self::class, 'sorted' ), $value );
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		return $value;
	}
}

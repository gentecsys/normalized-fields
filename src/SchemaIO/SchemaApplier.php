<?php
/**
 * Schema import apply (WP 4.5d).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\SchemaIO;

use NFields\Collections\CollectionRepository;
use NFields\Acf\FieldRegistrar;
use NFields\Collections\CollectionSanitizer;
use NFields\Install\Upgrader;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the collections of a read file to the site: create, update, replace or skip, per collection.
 *
 * - create: only when the collection is new; an existing one is skipped.
 * - update: the file wins for every setting it holds; settings it leaves out, and fields it does not list, stay.
 * - replace: the collection becomes what the file says; what it leaves out is dropped.
 * - skip: nothing.
 *
 * Field keys are kept as the file has them (the sanitiser would give a key with capital letters a new one, which
 * would cut it off from its stored values). A collection whose field keys collide with another collection, or whose
 * fields change type in a way that moves data, or move into or out of a Series or group, is refused unless the
 * caller allows data changes. All collections are written with one option update.
 */
final class SchemaApplier {

	public const MODES = array( 'create', 'update', 'replace', 'skip' );

	/**
	 * Constructor.
	 *
	 * @param CollectionRepository $repository Where collections are stored.
	 * @param callable|null        $counter    Stored value count for a field key (see {@see SchemaDiff::compare()}).
	 */
	public function __construct( private readonly CollectionRepository $repository, private $counter = null ) {}

	/**
	 * Apply (or, with $dryRun, plan) an import.
	 *
	 * @param array<int,array<string,mixed>> $incoming Collections of a {@see SchemaReader} result.
	 * @param array<string,string>           $modes    Mode per collection key; others use $fallback.
	 * @param string                         $fallback Mode for collections not in $modes.
	 * @param bool                           $dryRun   Report only; write nothing.
	 * @param bool                           $allowDataChanges Allow type changes that move data and moves between parents.
	 * @throws \RuntimeException When the collections cannot be stored.
	 * @throws \Throwable When the data step fails; the old definitions are restored first.
	 * @return array{results:array<int,array<string,mixed>>,written:int,diff:array<string,mixed>}|\WP_Error The diff it worked from, and each result: key, title, action
	 *         (created, updated, replaced, unchanged, skipped, refused), reasons (string[]).
	 */
	public function apply( array $incoming, array $modes = array(), string $fallback = 'update', bool $dryRun = false, bool $allowDataChanges = false ): array|\WP_Error {
		if ( ! in_array( $fallback, self::MODES, true ) ) {
			return new \WP_Error( 'nfields_schema_mode', __( 'The mode must be create, update, replace or skip.', 'normalized-fields' ), array( 'status' => 400 ) );
		}
		if ( ! Plugin::standalone() ) {
			return new \WP_Error( 'nfields_schema_acf', __( 'ACF holds the collections on this site. Import works when ACF is not active.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		if ( ! $dryRun && ! Upgrader::isCurrent() ) {
			return new \WP_Error( 'nfields_schema_behind', __( 'The database needs an update first. Update the NF database, then import again.', 'normalized-fields' ), array( 'status' => 409 ) );
		}
		$site  = $this->repository->all();
		$diff  = SchemaDiff::compare( $incoming, $site, $this->counter );
		$byKey = array();
		foreach ( $diff['collections'] as $entry ) {
			$byKey[ (string) $entry['key'] ] = $entry;
		}
		$collide = array();
		foreach ( $diff['collisions'] as $hit ) {
			$collide[ $hit['file'] ][] = $hit['field'] . ' (' . $hit['site'] . ')';
		}
		$results = array();
		$write   = array();
		foreach ( $incoming as $group ) {
			$key  = (string) ( $group['key'] ?? '' );
			$mode = $modes[ $key ] ?? $fallback;
			$out  = array(
				'key'     => $key,
				'title'   => (string) ( $group['title'] ?? '' ),
				'action'  => 'skipped',
				'reasons' => array(),
			);
			if ( ! in_array( $mode, self::MODES, true ) ) {
				$out['action']    = 'refused';
				$out['reasons'][] = 'mode';
			} elseif ( 'skip' === $mode ) {
				$out['reasons'][] = 'skip';
			} elseif ( isset( $site[ $key ] ) && 'create' === $mode ) {
				$out['reasons'][] = 'exists';
			} elseif ( 'update' === $mode && 'unchanged' === ( $byKey[ $key ]['status'] ?? '' ) ) {
				$out['action'] = 'unchanged';
			} else {
				$reasons = $this->blockers( $byKey[ $key ] ?? array(), $collide[ $key ] ?? array(), $allowDataChanges );
				if ( array() !== $reasons ) {
					$out['action']  = 'refused';
					$out['reasons'] = $reasons;
				} else {
					$merged = isset( $site[ $key ] ) && 'update' === $mode ? self::merge( $group, $site[ $key ] ) : $group;
					$clean  = $this->clean( $merged, $key );
					if ( $clean instanceof \WP_Error ) {
						$out['action']    = 'refused';
						$out['reasons'][] = $clean->get_error_message();
					} else {
						$out['action'] = ! isset( $site[ $key ] ) ? 'created' : ( 'replace' === $mode ? 'replaced' : 'updated' );
						$write[ $key ] = $clean;
					}
				}
			}
			$results[] = $out;
		}
		if ( ! $dryRun && array() !== $write ) {
			$before = $this->repository->all();
			$all    = $before;
			foreach ( $write as $key => $clean ) {
				$all[ $key ] = $clean;
			}
			if ( ! $this->repository->replaceAll( $all ) ) {
				throw new \RuntimeException( 'The collections could not be stored.' );
			}
			try {
				nfields_db()->transaction(
					function () use ( $write, $byKey ): bool {
						foreach ( $write as $key => $clean ) {
							self::retype( $clean, (array) ( $byKey[ $key ]['type_changes'] ?? array() ) );
							self::rename( (array) ( $clean['fields'] ?? array() ) );
						}
						return true;
					}
				);
				\NFields\Storage\ValueCache::reset( nfields_db() ); // Once more, now that the changes are committed.
			} catch ( \Throwable $e ) {
				// The data step rolled back: put the old definitions back, so they still match the stored values.
				$this->repository->replaceAll( $before );
				throw $e;
			}
			foreach ( $write as $clean ) {
				/** This action is documented in src/Collections/CollectionRepository.php. */
				do_action( 'nfields/collections/saved', $clean ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			}
		}
		return array(
			'results' => $results,
			'written' => $dryRun ? 0 : count( $write ),
			'diff'    => $diff,
		);
	}

	/**
	 * Why a collection cannot be applied.
	 *
	 * @param array<string,mixed> $entry     Its diff entry (empty for a new collection).
	 * @param string[]            $collisions Field keys owned by other collections.
	 * @param bool                $allow      Data changes allowed.
	 * @return string[] Reason codes: key_collision, type_change, field_moved.
	 */
	private function blockers( array $entry, array $collisions, bool $allow ): array {
		$out = array();
		if ( array() !== $collisions ) {
			$out[] = 'key_collision: ' . implode( ', ', $collisions );
		}
		if ( ! $allow ) {
			$retyped = array_filter( (array) ( $entry['type_changes'] ?? array() ), static fn( array $t ): bool => ! empty( $t['moves_data'] ) );
			if ( array() !== $retyped ) {
				$out[] = 'type_change: ' . implode( ', ', array_column( $retyped, 'key' ) );
			}
		}
		if ( array() !== ( $entry['moved'] ?? array() ) ) { // No data step yet: always refused.
			$out[] = 'field_moved: ' . implode( ', ', array_column( (array) $entry['moved'], 'key' ) );
		}
		return $out;
	}

	/**
	 * Merge a file's collection over the site's: the file wins where it speaks.
	 *
	 * @param array<string,mixed> $file Incoming.
	 * @param array<string,mixed> $site On the site.
	 * @return array<string,mixed>
	 */
	public static function merge( array $file, array $site ): array {
		$fields = self::mergeFields( (array) ( $file['fields'] ?? array() ), (array) ( $site['fields'] ?? array() ) );
		$moved  = array_flip( self::keys( (array) ( $file['fields'] ?? array() ) ) );
		$nf     = self::nfields( $site, $file );
		return array_merge( $site, $file, null === $nf ? array() : array( 'nfields' => $nf ), array( 'fields' => self::dropMoved( $fields, $moved, (array) ( $file['fields'] ?? array() ) ) ) );
	}

	/**
	 * The `nfields` settings of a field or collection: the file's, over the site's.
	 *
	 * @param array<string,mixed> $site Site.
	 * @param array<string,mixed> $file File.
	 * @return array<string,mixed>|null Null when neither holds any.
	 */
	private static function nfields( array $site, array $file ): ?array {
		if ( ! is_array( $site['nfields'] ?? null ) || ! is_array( $file['nfields'] ?? null ) ) {
			return null; // One side alone: the plain merge gives the right result.
		}
		return array_merge( $site['nfields'], $file['nfields'] );
	}

	/**
	 * Fields in the file's order, each over the site's field of the same key; site fields the file omits follow.
	 *
	 * @param array<mixed> $file Incoming fields.
	 * @param array<mixed> $site Site fields.
	 * @return array<int,array<string,mixed>>
	 */
	private static function mergeFields( array $file, array $site ): array {
		$have = array();
		foreach ( $site as $field ) {
			if ( is_array( $field ) && isset( $field['key'] ) ) {
				$have[ (string) $field['key'] ] = $field;
			}
		}
		$out  = array();
		$used = array();
		foreach ( $file as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$key = (string) ( $field['key'] ?? '' );
			if ( isset( $have[ $key ] ) ) {
				$before = $have[ $key ];
				$subs   = self::mergeFields( (array) ( $field['sub_fields'] ?? array() ), (array) ( $before['sub_fields'] ?? array() ) );
				unset( $before['sub_fields'], $field['sub_fields'] );
				$nf    = self::nfields( $before, $field );
				$field = array_merge( $before, $field );
				if ( null !== $nf ) {
					$field['nfields'] = $nf;
				}
				if ( array() !== $subs ) {
					$field['sub_fields'] = $subs;
				}
				$used[ $key ] = true;
			}
			$out[] = $field;
		}
		foreach ( $have as $key => $field ) {
			if ( ! isset( $used[ $key ] ) ) {
				$out[] = $field;
			}
		}
		return $out;
	}

	/**
	 * Remove site fields kept from another place when the file lists the same key elsewhere (a moved field).
	 *
	 * @param array<int,array<string,mixed>> $fields Merged fields.
	 * @param array<string,int>              $listed Keys the file lists, anywhere.
	 * @param array<mixed>                   $file   The file's fields at this level.
	 * @return array<int,array<string,mixed>>
	 */
	private static function dropMoved( array $fields, array $listed, array $file ): array {
		$here = array_flip( array_column( array_filter( $file, 'is_array' ), 'key' ) );
		$out  = array();
		foreach ( $fields as $field ) {
			$key = (string) ( $field['key'] ?? '' );
			if ( isset( $listed[ $key ] ) && ! isset( $here[ $key ] ) ) {
				continue; // Kept from the site, but the file puts it under another parent.
			}
			if ( ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
				$mine = array();
				foreach ( $file as $f ) {
					if ( is_array( $f ) && ( $f['key'] ?? null ) === $key ) {
						$mine = (array) ( $f['sub_fields'] ?? array() );
					}
				}
				$field['sub_fields'] = self::dropMoved( $field['sub_fields'], $listed, $mine );
				if ( array() === $field['sub_fields'] ) {
					unset( $field['sub_fields'] );
				}
			}
			$out[] = $field;
		}
		return $out;
	}

	/**
	 * Every field key in a field list, through sub fields.
	 *
	 * @param array<mixed> $fields Fields.
	 * @return string[]
	 */
	private static function keys( array $fields ): array {
		return CollectionSanitizer::fieldKeys( array( 'fields' => $fields ) );
	}

	/**
	 * Sanitise a collection and give every key back as the file had it.
	 *
	 * @param array<string,mixed> $group Merged collection.
	 * @param string              $key   Collection key.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function clean( array $group, string $key ): array|\WP_Error {
		$clean = ( new CollectionSanitizer() )->sanitize( $group, 'group_nfimport' );
		if ( $clean instanceof \WP_Error ) {
			return $clean;
		}
		$clean['key'] = $key;
		if ( ! self::restore( (array) $clean['fields'], (array) ( $group['fields'] ?? array() ), $restored ) ) {
			return new \WP_Error( 'nfields_schema_fields', __( 'The fields could not be read.', 'normalized-fields' ) );
		}
		$clean['fields'] = $restored;
		return $clean;
	}

	/**
	 * Put the original field keys back on sanitised fields (same order, same nesting).
	 *
	 * @param array<mixed> $clean    Sanitised fields.
	 * @param array<mixed> $original Fields before sanitising.
	 * @param mixed        $out      Result.
	 * @return bool False when the two lists do not line up.
	 */
	private static function restore( array $clean, array $original, mixed &$out ): bool {
		$original = array_values( array_filter( $original, 'is_array' ) );
		$clean    = array_values( $clean );
		if ( count( $clean ) !== count( $original ) ) {
			return false;
		}
		foreach ( $clean as $i => $field ) {
			$field['key'] = (string) $original[ $i ]['key'];
			if ( isset( $field['sub_fields'] ) ) {
				if ( ! self::restore( (array) $field['sub_fields'], (array) ( $original[ $i ]['sub_fields'] ?? array() ), $subs ) ) {
					return false;
				}
				$field['sub_fields'] = $subs;
			}
			$clean[ $i ] = $field;
		}
		$out = $clean;
		return true;
	}

	/**
	 * Clear the values of fields whose storage changed and register them under the new type, as an editor's type change does.
	 *
	 * @param array<string,mixed>            $group   Saved collection.
	 * @param array<int,array<string,mixed>> $changes Type changes of the diff.
	 * @return void
	 */
	private static function retype( array $group, array $changes ): void {
		$moving = array_column( array_filter( $changes, static fn( array $c ): bool => ! empty( $c['moves_data'] ) ), 'key' );
		if ( array() === $moving ) {
			return;
		}
		$registrar = new FieldRegistrar( Plugin::fields() );
		$flag      = array();
		foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
			if ( is_array( $field ) ) {
				$registrar->conflicts( $field, $flag );
			}
		}
		$types = array_column( $changes, null, 'key' );
		foreach ( $moving as $key ) {
			// Turning multiple on or off keeps the values: ensure() below converts them.
			if ( isset( $flag[ $key ] ) && $types[ $key ]['from'] === $types[ $key ]['to'] ) {
				continue;
			}
			$def = Plugin::fields()->byKey( (string) $key );
			if ( null !== $def ) {
				Plugin::retype()->clear( $def );
			}
		}
		foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
			if ( is_array( $field ) && array() !== $registrar->conflicts( $field ) ) {
				$registrar->ensure( $field );
			}
		}
	}

	/**
	 * Give registered fields their new names (values stay: they belong to the field id).
	 *
	 * @param array<mixed> $fields Saved fields, through sub fields.
	 * @return void
	 */
	private static function rename( array $fields ): void {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$name = (string) ( $field['name'] ?? '' );
			$def  = Plugin::fields()->byKey( (string) $field['key'] );
			if ( null !== $def && '' !== $name && $def->name !== $name ) {
				Plugin::fields()->rename( $def->key, $name );
			}
			self::rename( (array) ( $field['sub_fields'] ?? array() ) );
		}
	}
}

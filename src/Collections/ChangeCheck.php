<?php
/**
 * Checks a collection save for field key clashes and lossy field type changes.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Collections;

use NFields\Acf\FieldRegistrar;
use NFields\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by the collection editor (REST) and the JSON file sync, so both apply the same rules.
 */
final class ChangeCheck {

	/**
	 * Create the check.
	 *
	 * @param CollectionRepository $repository Database store.
	 */
	public function __construct( private readonly CollectionRepository $repository ) {}

	/**
	 * Whether a field key of the collection is already used by another stored collection.
	 *
	 * @param array<string,mixed> $group Sanitised collection.
	 * @return bool
	 */
	public function keyTaken( array $group ): bool {
		$mine = CollectionSanitizer::fieldKeys( $group );
		foreach ( $this->repository->all() as $key => $other ) {
			if ( $key !== $group['key'] && array() !== array_intersect( $mine, CollectionSanitizer::fieldKeys( $other ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Field types by key, through sub-fields.
	 *
	 * @param array<int,mixed> $fields Fields.
	 * @return array<string,array{type:string,label:string}>
	 */
	private static function typesByKey( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$label                         = (string) ( $field['label'] ?? '' );
			$out[ (string) $field['key'] ] = array(
				'type'  => (string) ( $field['type'] ?? '' ),
				'label' => '' !== $label ? $label : (string) ( $field['name'] ?? $field['key'] ),
			);
			$out                          += self::typesByKey( (array) ( $field['sub_fields'] ?? array() ) );
		}
		return $out;
	}

	/**
	 * Fields whose type changed: against the stored collection, and any whose registered storage no longer fits.
	 * Each comes with the values it holds now, which the save removes.
	 *
	 * @param array<string,mixed>      $group    Sanitised collection.
	 * @param array<string,mixed>|null $existing Stored collection before the save (null when new).
	 * @return array<string,array{label:string,values:int,flag:bool}> Field key => label and saved values.
	 */
	public function typeChanges( array $group, ?array $existing ): array {
		$registrar = new FieldRegistrar( Plugin::fields() );
		$retype    = Plugin::retype();
		$new       = self::typesByKey( (array) ( $group['fields'] ?? array() ) );
		$old       = null === $existing ? array() : self::typesByKey( (array) ( $existing['fields'] ?? array() ) );
		$labels    = array();
		foreach ( $new as $key => $f ) {
			if ( isset( $old[ $key ] ) && $old[ $key ]['type'] !== $f['type'] ) {
				$labels[ $key ] = $f['label'];
			}
		}
		$flag = array();
		foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
			if ( is_array( $field ) ) {
				$labels += $registrar->conflicts( $field, $flag );
			}
		}
		$out = array();
		foreach ( $labels as $key => $label ) {
			$def = Plugin::fields()->byKey( (string) $key );
			// A change of the multi flag alone keeps the values: only a list losing its later items counts.
			$flag_only   = isset( $flag[ $key ] ) && ( ! isset( $old[ $key ] ) || ! isset( $new[ $key ] ) || $old[ $key ]['type'] === $new[ $key ]['type'] );
			$out[ $key ] = array(
				'label'  => $label,
				'values' => null === $def ? 0 : ( $flag_only ? $retype->extraValues( $def ) : $retype->valueCount( $def ) ),
				'flag'   => $flag_only,
			);
		}
		return $out;
	}

	/**
	 * The type changes that remove saved values.
	 *
	 * @param array<string,mixed>      $group    Sanitised collection.
	 * @param array<string,mixed>|null $existing Stored collection before the save.
	 * @return array<string,array{label:string,values:int,flag:bool}>
	 */
	public function lossy( array $group, ?array $existing ): array {
		return array_filter( $this->typeChanges( $group, $existing ), static fn( array $c ): bool => $c['values'] > 0 );
	}

	/**
	 * Clear the values of fields whose type changed, and move fields whose storage changed, now.
	 *
	 * @param array<string,mixed>      $group    Saved collection.
	 * @param array<string,mixed>|null $existing Stored collection before the save.
	 * @return void
	 */
	public function apply( array $group, ?array $existing = null ): void {
		$changes = $this->typeChanges( $group, $existing );
		if ( array() === $changes ) {
			return;
		}
		$retype = Plugin::retype();
		foreach ( $changes as $key => $change ) {
			$def = Plugin::fields()->byKey( (string) $key );
			if ( null !== $def && ! $change['flag'] ) {
				$retype->clear( $def );
			}
		}
		$registrar = new FieldRegistrar( Plugin::fields() );
		foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
			if ( is_array( $field ) && array() !== $registrar->conflicts( $field ) ) {
				$registrar->ensure( $field );
			}
		}
	}
}

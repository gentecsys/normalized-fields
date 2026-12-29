<?php
/**
 * Field exposure rules for the nfields/v1 REST API (contracts/rest.md, "Conventions").
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * A field appears in a response only with `show_in_rest`, and in a filter, sort or facet only with
 * `rest_filterable` as well. Both default to false.
 */
final class Exposure {

	/**
	 * Whether a field may appear in any response.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return bool
	 */
	public function isExposed( array $field ): bool {
		return ! empty( $field['show_in_rest'] );
	}

	/**
	 * Whether a field may be used in a filter, sort or facet. Needs `show_in_rest` too.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return bool
	 */
	public function isFilterable( array $field ): bool {
		if ( ! $this->isExposed( $field ) ) {
			return false;
		}
		$nf = $field['nfields'] ?? null;
		return is_array( $nf ) && ! empty( $nf['rest_filterable'] );
	}

	/**
	 * The public description of a field, or null when it is not exposed. Sub-fields are filtered the same way.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @return array<string,mixed>|null
	 */
	public function describeField( array $field ): ?array {
		if ( ! $this->isExposed( $field ) ) {
			return null;
		}
		$out = array(
			'key'        => (string) ( $field['key'] ?? '' ),
			'name'       => (string) ( $field['name'] ?? '' ),
			'label'      => (string) ( $field['label'] ?? '' ),
			'type'       => (string) ( $field['type'] ?? '' ),
			'required'   => ! empty( $field['required'] ),
			'filterable' => $this->isFilterable( $field ),
		);
		foreach ( array( 'return_format', 'choices' ) as $optional ) {
			if ( isset( $field[ $optional ] ) ) {
				$out[ $optional ] = $field[ $optional ];
			}
		}
		if ( isset( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
			$subs = array();
			foreach ( $field['sub_fields'] as $sub ) {
				$described = is_array( $sub ) ? $this->describeField( $sub ) : null;
				if ( null !== $described ) {
					$subs[] = $described;
				}
			}
			$out['sub_fields'] = $subs;
		}
		return $out;
	}

	/**
	 * The public description of a collection, or null when none of its fields is exposed (its existence stays hidden).
	 *
	 * @param array<string,mixed>            $collection Group definition (key, title, location).
	 * @param array<int,array<string,mixed>> $fields     Its top-level fields, with `sub_fields` filled in.
	 * @return array<string,mixed>|null
	 */
	public function describeCollection( array $collection, array $fields ): ?array {
		$out = array();
		foreach ( $fields as $field ) {
			$described = $this->describeField( $field );
			if ( null !== $described ) {
				$out[] = $described;
			}
		}
		if ( array() === $out ) {
			return null;
		}
		$described = array(
			'key'   => (string) ( $collection['key'] ?? '' ),
			'title' => (string) ( $collection['title'] ?? '' ),
		);
		// Location rules show how the site is built; only people who can edit content see them.
		if ( current_user_can( 'edit_posts' ) ) {
			$described['location'] = is_array( $collection['location'] ?? null ) ? $collection['location'] : array();
		}
		$described['fields'] = $out;
		return $described;
	}

	/**
	 * Strip hidden sub-fields from a container's value, keeping only the requested ones when a projection is given.
	 *
	 * @param array<string,mixed> $field Field definition.
	 * @param mixed               $value Raw value.
	 * @param string[]            $only  Sub-field names to keep; empty keeps every exposed one.
	 * @return mixed
	 */
	public function project( array $field, mixed $value, array $only ): mixed {
		if ( ! is_array( $value ) || ! is_array( $field['sub_fields'] ?? null ) ) {
			return $value;
		}
		$subs = array();
		foreach ( $field['sub_fields'] as $sub ) {
			if ( is_array( $sub ) && $this->isExposed( $sub ) && ( array() === $only || in_array( (string) $sub['name'], $only, true ) ) ) {
				$subs[ (string) $sub['name'] ] = $sub;
			}
		}
		$clean = function ( array $row ) use ( $subs ): array {
			$out = array();
			foreach ( $subs as $name => $sub ) {
				// Raw rows are keyed by sub-field key, formatted ones by name: accept both.
				$key = (string) ( $sub['key'] ?? '' );
				if ( array_key_exists( $name, $row ) ) {
					$out[ $name ] = $this->project( $sub, $row[ $name ], array() );
				} elseif ( '' !== $key && array_key_exists( $key, $row ) ) {
					$out[ $name ] = $this->project( $sub, $row[ $key ], array() );
				}
			}
			return $out;
		};
		if ( 'repeater' === ( $field['type'] ?? '' ) ) {
			return array_map( $clean, array_values( array_filter( $value, 'is_array' ) ) );
		}
		return (object) $clean( $value );
	}
}

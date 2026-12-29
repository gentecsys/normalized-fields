<?php
/**
 * Query profile check for anonymous requests (collection setting `rest_profiles`).
 *
 * A profile declares what anonymous requests may use, so the URL space is finite:
 * `fields` => name => `ops` (eq, ne, in, nin, null, any, all, related, plus the range ops lt, lte, gt, gte, between)
 * and `buckets` (range values snap to them), `sorts`, `per_page`, `projection`, `embed`, `facets`, `search`, `row`.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Rest;

/**
 * Pure validation and bucket snapping, no WordPress calls.
 */
final class Profile {

	private const RANGE = array( 'lt', 'lte', 'gt', 'gte', 'between' );

	/**
	 * Check request parameters against a profile.
	 *
	 * @param array<string,mixed> $profile    Merged profile (empty when none is declared).
	 * @param array<string,mixed> $params     Query parameters.
	 * @param int                 $max_values Longest allowed list value.
	 * @return array{error:?string,params:array<string,mixed>} Error text, or the parameters with ranges snapped.
	 */
	public static function check( array $profile, array $params, int $max_values = 20 ): array {
		foreach ( array( 'search', 'orderby', 'per_page', 'fields', 'embed', 'facets' ) as $scalar ) {
			if ( isset( $params[ $scalar ] ) && ! is_string( $params[ $scalar ] ) ) {
				return self::fail( 'Malformed parameter.' );
			}
		}
		$fields = isset( $profile['fields'] ) && is_array( $profile['fields'] ) ? $profile['fields'] : array();

		foreach ( array( 'where', 'any', 'all', 'related', 'tax' ) as $kind ) {
			if ( ! isset( $params[ $kind ] ) ) {
				continue;
			}
			if ( ! is_array( $params[ $kind ] ) ) {
				return self::fail( 'Malformed filter.' );
			}
			foreach ( $params[ $kind ] as $name => $spec ) {
				$key  = 'tax' === $kind ? 'tax:' . $name : (string) $name;
				$decl = $fields[ $key ] ?? null;
				if ( ! is_array( $decl ) ) {
					return self::fail( 'Filter not in the profile.' );
				}
				$ops = isset( $decl['ops'] ) && is_array( $decl['ops'] ) ? array_map( 'strval', $decl['ops'] ) : array( 'eq' );
				if ( 'where' !== $kind ) {
					$ops_needed = array( $kind );
					$specs      = array( $kind => $spec );
				} else {
					$specs      = is_array( $spec ) ? $spec : array( 'eq' => $spec );
					$ops_needed = array_keys( $specs );
				}
				foreach ( $ops_needed as $op ) {
					if ( ! in_array( (string) $op, $ops, true ) ) {
						return self::fail( 'Operator not in the profile.' );
					}
				}
				foreach ( $specs as $op => $value ) {
					if ( is_array( $value ) ) {
						return self::fail( 'Malformed filter.' );
					}
					$list = explode( ',', (string) $value );
					if ( count( $list ) > $max_values ) {
						return self::fail( 'Too many values.' );
					}
					if ( in_array( (string) $op, self::RANGE, true ) ) {
						$buckets = isset( $decl['buckets'] ) && is_array( $decl['buckets'] ) ? array_values( $decl['buckets'] ) : array();
						if ( array() === $buckets ) {
							return self::fail( 'Range filters need declared buckets.' );
						}
						$snapped = self::snap( (string) $op, $list, $buckets );
						if ( null === $snapped ) {
							return self::fail( 'Range value is not numeric.' );
						}
						if ( 'where' === $kind ) {
							$params['where'][ $name ][ $op ] = $snapped;
						}
					}
				}
			}
		}

		if ( isset( $params['row'] ) && true !== ( $profile['row'] ?? false ) ) {
			return self::fail( 'Row filters are not in the profile.' );
		}
		if ( isset( $params['search'] ) && true !== ( $profile['search'] ?? false ) ) {
			return self::fail( 'Search is not in the profile.' );
		}
		if ( isset( $params['orderby'] ) && ! self::listed( $profile['sorts'] ?? array(), (string) $params['orderby'], true ) ) {
			return self::fail( 'Sort not in the profile.' );
		}
		if ( isset( $params['per_page'] ) && '10' !== (string) $params['per_page'] && ! self::listed( $profile['per_page'] ?? array(), (string) $params['per_page'] ) ) {
			return self::fail( 'per_page not in the profile.' );
		}
		if ( isset( $params['fields'] ) && 'id,title,link' !== $params['fields'] && ! self::listed( $profile['projection'] ?? array(), (string) $params['fields'] ) ) {
			return self::fail( 'Projection not in the profile.' );
		}
		if ( isset( $params['embed'] ) && ! self::listed( $profile['embed'] ?? array(), (string) $params['embed'] ) ) {
			return self::fail( 'Embed not in the profile.' );
		}
		if ( isset( $params['facets'] ) ) {
			$allowed = isset( $profile['facets'] ) && is_array( $profile['facets'] ) ? array_map( 'strval', $profile['facets'] ) : array();
			foreach ( explode( ',', (string) $params['facets'] ) as $facet ) {
				if ( ! in_array( $facet, $allowed, true ) ) {
					return self::fail( 'Facet not in the profile.' );
				}
			}
		}
		return array(
			'error'  => null,
			'params' => $params,
		);
	}

	/**
	 * Snap range values to the declared buckets: lower bounds down, upper bounds up.
	 *
	 * @param string       $op      Operator.
	 * @param string[]     $values  Values (two for `between`).
	 * @param array<mixed> $buckets Declared bucket edges.
	 * @return string|null Comma separated snapped value, null when a value is not numeric.
	 */
	public static function snap( string $op, array $values, array $buckets ): ?string {
		$edges = array_map( 'floatval', $buckets );
		sort( $edges );
		$count = 'between' === $op ? 2 : 1;
		if ( count( $values ) !== $count ) {
			return null;
		}
		$out = array();
		foreach ( $values as $i => $value ) {
			if ( ! is_numeric( $value ) ) {
				return null;
			}
			$value = (float) $value;
			$lower = in_array( $op, array( 'gt', 'gte' ), true ) || ( 'between' === $op && 0 === $i );
			$pick  = $lower ? $edges[0] : $edges[ count( $edges ) - 1 ];
			if ( $lower ) {
				foreach ( $edges as $edge ) {
					if ( $edge <= $value ) {
						$pick = $edge;
					}
				}
			} else {
				foreach ( array_reverse( $edges ) as $edge ) {
					if ( $edge >= $value ) {
						$pick = $edge;
					}
				}
			}
			$out[] = rtrim( rtrim( number_format( $pick, 6, '.', '' ), '0' ), '.' );
		}
		return implode( ',', $out );
	}

	/**
	 * Is a value in a declared list.
	 *
	 * @param mixed  $declared Declared list.
	 * @param string $value   Requested value.
	 * @param bool   $by_name Compare each comma separated part (sorts) instead of the whole string.
	 * @return bool
	 */
	private static function listed( mixed $declared, string $value, bool $by_name = false ): bool {
		$names = is_array( $declared ) ? array_map( 'strval', $declared ) : array();
		if ( ! $by_name ) {
			return in_array( $value, $names, true );
		}
		foreach ( explode( ',', $value ) as $part ) {
			if ( ! in_array( $part, $names, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Failure result.
	 *
	 * @param string $message Message.
	 * @return array{error:string,params:array<string,mixed>}
	 */
	private static function fail( string $message ): array {
		return array(
			'error'  => $message,
			'params' => array(),
		);
	}
}

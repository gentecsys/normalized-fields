<?php
/**
 * Resolves a field name to one field within the collections attached to an object type.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Pivot;

use NFields\Migration\AcfSource;
use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

/**
 * Two collections may name a field the same on different post types (`price` on products and on rooms). A name
 * with one candidate resolves to it; with several, the candidates attached to the queried post type decide, and several
 * attached to the same post type throw in queries. Reads of one object resolve them with pick(), as ACF does.
 */
final class FieldScope {

	/**
	 * Field keys attached to a post type, per post type (memo).
	 *
	 * @var array<string,array<string,true>>
	 */
	private static array $attached = array();

	/**
	 * Source shared by instances created without one.
	 *
	 * @var AcfSource|null
	 */
	private static ?AcfSource $shared = null;

	/**
	 * Constructor.
	 *
	 * @param AcfSource|null $source Field group source; defaults to ACF's own API.
	 */
	public function __construct( private ?AcfSource $source = null ) {}

	/**
	 * Forget memoised attachments (tests).
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$attached = array();
		self::$shared   = null;
		self::$knows    = null;
	}

	/**
	 * Group source used by instances created without one (tests).
	 *
	 * @param AcfSource|null $source Source.
	 * @return void
	 */
	public static function useSource( ?AcfSource $source ): void {
		self::$attached = array();
		self::$knows    = null;
		self::$shared   = $source;
	}

	/**
	 * Pick one of several rows that share a field name.
	 *
	 * @param array<int,array<string,mixed>> $rows    Candidate rows, each with `field_key`.
	 * @param ObjectType                     $type    Queried object type.
	 * @param string                         $subtype Post type, taxonomy or ''.
	 * @param string                         $name    Field name (for the error).
	 * @return array<string,mixed>|null Null when there are no candidates.
	 * @throws \InvalidArgumentException When several collections attached to the post type define the name.
	 */
	public function choose( array $rows, ObjectType $type, string $subtype, string $name ): ?array {
		$hits = $this->candidates( $rows, $type, $subtype );
		if ( count( $hits ) > 1 ) {
			throw new \InvalidArgumentException( 'Field name "' . esc_html( $name ) . '" is ambiguous: several fields on this post type define it. Use the field key.' );
		}
		// One hit is the field; none means the name is not an NF field on this post type.
		return $hits[0] ?? null;
	}

	/**
	 * The rows a name may stand for on an object type: those attached to the post type, in field group order.
	 *
	 * A single row is returned as is. With nothing known about the type's collections (comments, or no group source) the
	 * first definition stands. On a post type with collections attached but none defining the name, none; on terms and
	 * users the first.
	 *
	 * @param array<int,array<string,mixed>> $rows    Candidate rows, each with `field_key`.
	 * @param ObjectType                     $type    Queried object type.
	 * @param string                         $subtype Post type, taxonomy or ''.
	 * @return array<int,array<string,mixed>>
	 */
	public function candidates( array $rows, ObjectType $type, string $subtype ): array {
		if ( count( $rows ) < 2 ) {
			return array_values( $rows );
		}
		if ( ObjectType::User === $type || ( ObjectType::Term === $type && '' !== $subtype ) ) {
			$hits = $this->attachedRows( $rows, ObjectType::User === $type ? SlotAssigner::USERS : 'term:' . $subtype );
			return array() === $hits ? array( $rows[0] ) : $hits;
		}
		$keys = ObjectType::Post === $type && '' !== $subtype ? $this->attachedKeys( $subtype ) : array();
		if ( array() === $keys ) {
			return array( $rows[0] );
		}
		return $this->attachedRows( $rows, $subtype );
	}

	/**
	 * Pick one of several same-name fields for one object, as ACF does through the object's stored reference: the
	 * field holding the object's value, else the last in group order (an ACF save writes them in order, so the
	 * last one's value and reference are what the meta row keeps).
	 *
	 * When no candidate holds a value but a same-name field of another collection does (values written through
	 * that field's key, which ACF accepts as the meta row is named after the field), that field is used.
	 *
	 * @param array<int,array<string,mixed>> $hits   Candidates from candidates().
	 * @param \Closure                       $holds  Whether the object has a value for a row: fn( array $row ): bool.
	 * @param array<int,array<string,mixed>> $others Same-name rows that are not candidates, from others().
	 * @return array<string,mixed>|null
	 */
	public static function pick( array $hits, \Closure $holds, array $others = array() ): ?array {
		if ( count( $hits ) < 2 && array() === $others ) {
			return $hits[0] ?? null;
		}
		$with = array_values( array_filter( $hits, $holds ) );
		if ( array() === $with ) {
			foreach ( $others as $other ) {
				if ( $holds( $other ) ) {
					return $other;
				}
			}
		}
		$from = array() === $with ? array_values( $hits ) : $with;
		return array() === $from ? null : $from[ count( $from ) - 1 ];
	}

	/**
	 * The rows of a name that are not among the candidates.
	 *
	 * @param array<int,array<string,mixed>> $rows Every top-level row of the name.
	 * @param array<int,array<string,mixed>> $hits Candidates from candidates().
	 * @return array<int,array<string,mixed>>
	 */
	public static function others( array $rows, array $hits ): array {
		$taken = array();
		foreach ( $hits as $hit ) {
			$taken[ (string) $hit['field_key'] ] = true;
		}
		return array_values( array_filter( $rows, static fn( array $r ): bool => ! isset( $taken[ (string) $r['field_key'] ] ) ) );
	}

	/**
	 * Top-level field keys of the collections attached to a post type.
	 *
	 * @param string $postType Post type.
	 * @return array<string,true>
	 */
	public function attachedTo( string $postType ): array {
		return $this->attachedKeys( $postType );
	}

	/**
	 * Whether the group source attaches any collection to any post type (else nothing is known about attachments).
	 *
	 * @return bool
	 */
	public function knowsAttachments(): bool {
		if ( null === self::$knows ) {
			$source      = $this->source ?? self::$shared ?? new AcfSource();
			self::$knows = array() !== SlotAssigner::fieldsByPostType( $source->groups() );
		}
		return self::$knows;
	}

	/**
	 * Memo of knowsAttachments().
	 *
	 * @var bool|null
	 */
	private static ?bool $knows = null;

	/**
	 * The rows attached to a post type, in field group order, whatever their number.
	 *
	 * @param array<int,array<string,mixed>> $rows     Rows, each with `field_key`.
	 * @param string                         $postType Post type, or another target from SlotAssigner::targets().
	 * @return array<int,array<string,mixed>>
	 */
	public function attachedRows( array $rows, string $postType ): array {
		$byKey = array();
		foreach ( $rows as $row ) {
			$byKey[ (string) $row['field_key'] ] = $row;
		}
		$out = array();
		foreach ( array_keys( $this->attachedKeys( $postType ) ) as $key ) {
			if ( isset( $byKey[ $key ] ) ) {
				$out[] = $byKey[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Top-level field keys of the collections attached to a post type, in field group order.
	 *
	 * @param string $postType Post type, or another target from SlotAssigner::targets().
	 * @return array<string,true>
	 */
	private function attachedKeys( string $postType ): array {
		if ( isset( self::$attached[ $postType ] ) ) {
			return self::$attached[ $postType ];
		}
		$source = $this->source ?? self::$shared ?? new AcfSource();
		$out    = array();
		foreach ( SlotAssigner::fieldsByTarget( $source->groups() )[ $postType ] ?? array() as $field ) {
			if ( ! empty( $field['key'] ) ) {
				$out[ (string) $field['key'] ] = true;
			}
		}
		self::$attached[ $postType ] = $out;
		return $out;
	}
}

<?php
/**
 * Default pivot sets and slot assignment.
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Pivot;

use NFields\Acf\TypeMap;
use NFields\Storage\DataTable;
use NFields\Storage\FieldMap;
use NFields\Storage\ObjectType;

defined( 'ABSPATH' ) || exit;

/**
 * Gives every post type, taxonomy and the users with NF fields a pivot set and puts its eligible top-level fields into the next free slot
 * of the matching letter, in field order, until the slots run out; a Series' eligible sub-fields get row slots the
 * same way, so conditions can ask for one row that meets them all. Existing assignments never move. It writes only
 * when called from a trusted context (WP-CLI, capability-checked admin save); the caller decides.
 */
final class SlotAssigner {

	/**
	 * ACF types whose single value is worth a slot.
	 */
	private const SINGLE_TYPES = array( 'true_false', 'number', 'range', 'date_picker', 'date_time_picker', 'select', 'radio', 'post_object', 'user', 'image' );

	/**
	 * ACF types with several string values (bitmask slots).
	 */
	private const MASK_TYPES = array( 'checkbox', 'select' );

	/**
	 * Slots per letter that exist in nfields_pivot.
	 */
	public const CAPACITY = array(
		'i' => 8,
		'n' => 4,
		't' => 6,
		's' => 8,
		'm' => 4,
	);

	/**
	 * Constructor.
	 *
	 * @param Pivot    $pivot  Pivot service.
	 * @param FieldMap $fields Field map.
	 */
	public function __construct( private Pivot $pivot, private FieldMap $fields ) {}

	/**
	 * Slot letter an ACF field would use, or null when it is not eligible.
	 *
	 * @param array<string,mixed> $field ACF field.
	 * @return string|null
	 */
	public static function letter( array $field ): ?string {
		$type = (string) ( $field['type'] ?? '' );
		if ( empty( $field['key'] ) || empty( $field['name'] ) ) {
			return null;
		}
		[ $table, $multi ] = TypeMap::storage( $field );
		if ( $multi ) {
			return DataTable::Str === $table && in_array( $type, self::MASK_TYPES, true ) ? 'm' : null;
		}
		if ( ! in_array( $type, self::SINGLE_TYPES, true ) ) {
			return null;
		}
		return match ( $table ) {
			DataTable::Int  => 'i',
			DataTable::Dec  => 'n',
			DataTable::Date => 't',
			DataTable::Str  => 's',
			default         => null,
		};
	}

	/**
	 * Post types a collection (ACF field group) is attached to by `post_type ==` rules.
	 *
	 * @param array<string,mixed> $group ACF field group.
	 * @return string[]
	 */
	public static function postTypes( array $group ): array {
		$out = array();
		foreach ( (array) ( $group['location'] ?? array() ) as $and ) {
			foreach ( (array) $and as $rule ) {
				if ( is_array( $rule ) && 'post_type' === ( $rule['param'] ?? '' ) && '==' === ( $rule['operator'] ?? '' ) && is_string( $rule['value'] ?? null ) && '' !== $rule['value'] && 'all' !== $rule['value'] ) {
					$out[ sanitize_key( $rule['value'] ) ] = true;
				}
			}
		}
		return array_keys( $out );
	}

	/**
	 * What a collection is attached to: post types (`event`), taxonomies (`term:genre`) and users (USERS).
	 *
	 * @param array<string,mixed> $group ACF field group.
	 * @return string[]
	 */
	public static function targets( array $group ): array {
		$out = self::postTypes( $group );
		foreach ( (array) ( $group['location'] ?? array() ) as $and ) {
			foreach ( (array) $and as $rule ) {
				$param = is_array( $rule ) ? ( $rule['param'] ?? '' ) : '';
				$value = is_array( $rule ) && is_string( $rule['value'] ?? null ) ? $rule['value'] : '';
				if ( 'taxonomy' === $param && '==' === ( $rule['operator'] ?? '' ) && '' !== $value && 'all' !== $value ) {
					$out[] = 'term:' . $value;
				} elseif ( 'user_form' === $param || 'user_role' === $param ) {
					$out[] = self::USERS; // One set holds every user, whatever the role or form.
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Entry in the pending list of a new set of posts whose rows no rebuild has written yet: core answers WP_Query until then.
	 */
	public const FILLING = '*';

	/**
	 * Target of the user set. The colon keeps it apart from a post type named `user`.
	 */
	public const USERS = 'user:';

	/**
	 * Object type and subtype of a target.
	 *
	 * @param string $target Target from targets().
	 * @return array{0:ObjectType,1:string}
	 */
	public static function parse( string $target ): array {
		if ( self::USERS === $target ) {
			return array( ObjectType::User, '' );
		}
		return str_starts_with( $target, 'term:' ) ? array( ObjectType::Term, substr( $target, 5 ) ) : array( ObjectType::Post, $target );
	}

	/**
	 * Fields per target from ACF field groups, in group then field order.
	 *
	 * @param array<int,array<string,mixed>> $groups Groups with a `fields` array.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public static function fieldsByTarget( array $groups ): array {
		return self::collect( $groups, array( self::class, 'targets' ) );
	}

	/**
	 * Fields per post type from ACF field groups, in group then field order.
	 *
	 * @param array<int,array<string,mixed>> $groups Groups with a `fields` array.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public static function fieldsByPostType( array $groups ): array {
		return self::collect( $groups, array( self::class, 'postTypes' ) );
	}

	/**
	 * Fields of the active groups under each name a callback gives for a group.
	 *
	 * @param array<int,array<string,mixed>> $groups Groups with a `fields` array.
	 * @param callable                       $names  Names of a group: fn( array $group ): string[].
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private static function collect( array $groups, callable $names ): array {
		$out = array();
		foreach ( $groups as $group ) {
			if ( empty( $group['active'] ) && array_key_exists( 'active', $group ) ) {
				continue;
			}
			foreach ( $names( $group ) as $name ) {
				foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
					if ( is_array( $field ) ) {
						$out[ $name ][] = $field;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Assign slots for one post type, taxonomy or the users.
	 *
	 * @param string                         $target  Post type, or another target from targets().
	 * @param array<int,array<string,mixed>> $fields  Its ACF top-level fields.
	 * @param bool                           $dry_run Only report; create and write nothing.
	 * @return array{pivot_id:int|null,assigned:array<string,string>,skipped:string[],rows:array<string,string>,rows_skipped:string[],created:bool}
	 *         `rows` and `rows_skipped` are the sub-fields of Series.
	 */
	public function assign( string $target, array $fields, bool $dry_run = false ): array {
		if ( ! $dry_run && ! \NFields\Install\Upgrader::isCurrent() ) {
			update_option( \NFields\Install\Upgrader::NEEDS_RESYNC, 1, false );
			do_action( 'nfields/pivot/slots_skipped', $target ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
			return array(
				'pivot_id'     => null,
				'assigned'     => array(),
				'skipped'      => array(),
				'rows'         => array(),
				'rows_skipped' => array(),
				'created'      => false,
			);
		}
		[ $type, $subtype ] = self::parse( $target );

		$set_id  = $this->pivot->findSetId( $type, $subtype );
		$created = false;
		$taken   = array();
		$have    = array();
		if ( null !== $set_id ) {
			foreach ( $this->pivot->slots( $set_id ) as $slot => $def ) {
				$taken[ $slot ]      = true;
				$have[ $def['key'] ] = true;
			}
		}
		$plan    = array();
		$skipped = array();
		foreach ( $fields as $field ) {
			$letter = self::letter( $field );
			$key    = (string) ( $field['key'] ?? '' );
			if ( null === $letter || isset( $have[ $key ] ) || isset( $plan[ $key ] ) ) {
				continue;
			}
			$slot = null;
			for ( $n = 1; $n <= self::CAPACITY[ $letter ]; $n++ ) {
				if ( empty( $taken[ $letter . $n ] ) ) {
					$slot = $letter . $n;
					break;
				}
			}
			if ( null === $slot ) {
				$skipped[] = $key;
				continue;
			}
			$taken[ $slot ] = true;
			$plan[ $key ]   = array( $slot, $field );
		}
		$assigned = array();
		foreach ( $plan as $key => [ $slot, $field ] ) {
			$assigned[ $key ] = $slot;
		}
		[ $row_plan, $row_skipped ] = $this->planRows( $set_id, $fields );
		$rows                       = array();
		foreach ( $row_plan as $key => $p ) {
			$rows[ $key ] = $p['slot'];
		}
		// A collection of text fields alone needs its set too: queries on such fields read the set's rows.
		$create = null === $set_id && array() !== array_filter( $fields, array( self::class, 'hasValue' ) );
		if ( $dry_run || ( ! $create && array() === $plan && array() === $row_plan ) ) {
			$created = $dry_run && $create;
			return array(
				'pivot_id'     => $set_id,
				'assigned'     => $assigned,
				'skipped'      => $skipped,
				'rows'         => $rows,
				'rows_skipped' => $row_skipped,
				'created'      => $created,
			);
		}
		if ( null === $set_id ) {
			$set_id  = $this->pivot->setId( $type, $subtype );
			$created = true;
		}
		// Register every planned field first (idempotent; a failure here leaves no slot written), then hide the new
		// slots as pending, and only then write them: a failure partway never leaves a live slot no rebuild fills.
		foreach ( $plan as [ , $field ] ) {
			[ $table, $multi ] = TypeMap::storage( $field );
			$this->fields->register( (string) $field['key'], (string) $field['name'], $table, $multi );
		}
		$pending = array_values( $assigned );
		if ( $created && ObjectType::Post === $type ) {
			$pending[] = self::FILLING;
		}
		foreach ( $row_plan as $p ) {
			$series = $this->fields->register( (string) $p['series']['key'], (string) $p['series']['name'], DataTable::Rows, false );
			$this->fields->register( (string) $p['field']['key'], (string) $p['field']['name'], TypeMap::storage( $p['field'] )[0], false, $series->id );
			$pending[] = RowPivot::pendingName( $series->id, $p['slot'] );
		}
		$this->pivot->markPending( $set_id, $pending );
		foreach ( $plan as [ $slot, $field ] ) {
			$this->pivot->assignSlot( $set_id, (string) $field['key'], $slot );
		}
		foreach ( $row_plan as $key => $p ) {
			$this->pivot->rows()->assignSlot( $set_id, (string) $p['series']['key'], (string) $key, $p['slot'] );
		}
		return array(
			'pivot_id'     => $set_id,
			'assigned'     => $assigned,
			'skipped'      => $skipped,
			'rows'         => $rows,
			'rows_skipped' => $row_skipped,
			'created'      => $created,
		);
	}

	/**
	 * Whether a field holds a value (tabs, messages and the like don't).
	 *
	 * @param array<string,mixed> $field ACF field.
	 * @return bool
	 */
	private static function hasValue( array $field ): bool {
		return ! empty( $field['key'] ) && ! empty( $field['name'] ) && ! in_array( $field['type'] ?? '', array( 'tab', 'message', 'accordion', 'separator', 'flexible_content' ), true );
	}

	/**
	 * Row slots for the eligible sub-fields of the post type's Series, in field order. A Series that already feeds
	 * another post type's set is left there: it can feed only one.
	 *
	 * @param int|null                       $set_id Pivot set, or null when it does not exist yet.
	 * @param array<int,array<string,mixed>> $fields Top-level fields.
	 * @return array{0:array<string,array{slot:string,series:array<string,mixed>,field:array<string,mixed>}>,1:string[]} Plan by sub-field key, and the keys no slot was free for.
	 */
	private function planRows( ?int $set_id, array $fields ): array {
		$capacity = array_column( RowPivot::ROW_SLOTS, 1, 0 );
		$taken    = array();
		$have     = array();
		foreach ( null === $set_id ? array() : $this->pivot->rows()->rowSlots( $set_id ) as $r ) {
			$taken[ $r['series_key'] ][ $r['slot'] ] = true;
			$have[ $r['field_id'] ]                  = true;
		}
		$plan    = array();
		$skipped = array();
		foreach ( $fields as $field ) {
			if ( empty( $field['key'] ) || empty( $field['name'] ) || DataTable::Rows !== TypeMap::storage( $field )[0] ) {
				continue;
			}
			$series = $this->fields->byKey( (string) $field['key'] );
			if ( null !== $series ) {
				$feeds = $this->pivot->rows()->seriesSet( $series->id );
				if ( null !== $feeds && $feeds !== $set_id ) {
					continue;
				}
			}
			foreach ( (array) ( $field['sub_fields'] ?? array() ) as $sub ) {
				$letter = is_array( $sub ) ? self::letter( $sub ) : null;
				if ( null === $letter || ! isset( $capacity[ $letter ] ) ) {
					continue;
				}
				$key = (string) $sub['key'];
				$def = $this->fields->byKey( $key );
				if ( isset( $plan[ $key ] ) || ( null !== $def && isset( $have[ $def->id ] ) ) ) {
					continue;
				}
				$slot = null;
				for ( $n = 1; $n <= $capacity[ $letter ]; $n++ ) {
					if ( empty( $taken[ $field['key'] ][ $letter . $n ] ) ) {
						$slot = $letter . $n;
						break;
					}
				}
				if ( null === $slot ) {
					$skipped[] = $key;
					continue;
				}
				$taken[ $field['key'] ][ $slot ] = true;
				$plan[ $key ]                    = array(
					'slot'   => $slot,
					'series' => $field,
					'field'  => $sub,
				);
			}
		}
		return array( $plan, $skipped );
	}
}

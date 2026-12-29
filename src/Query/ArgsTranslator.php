<?php
/**
 * Translates WP_Query arguments to a QuerySpec (WP 3.3a).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Query;

use NFields\Pivot\Pivot;
use NFields\Storage\ObjectType;
use NFields\Storage\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Pure translation: array in, spec or null out. Anything it cannot answer exactly returns null, so the caller passes
 * the query through to core untouched (design doc, "Native WordPress queries": untranslatable clauses pass through).
 */
final class ArgsTranslator {

	private const META_OPS = array(
		'='          => '=',
		'!='         => '!=',
		'<'          => '<',
		'<='         => '<=',
		'>'          => '>',
		'>='         => '>=',
		'BETWEEN'    => 'between',
		'IN'         => 'in',
		'NOT IN'     => 'not_in',
		'EXISTS'     => 'not_null',
		'NOT EXISTS' => 'null',
	);

	/**
	 * Argument names that do not change which rows match or their order, so they are safe to ignore.
	 */
	private const IGNORED = array(
		'cache_results',
		'update_post_meta_cache',
		'update_post_term_cache',
		'update_menu_item_cache',
		'lazy_load_term_meta',
		'no_found_rows',
		'fields',
		'suppress_filters',
		'ignore_sticky_posts',
		'nfields_with',
		'nfields_count',
		'nfields',
		'order',
		'orderby',
		'meta_key',
		'meta_query',
		'post_type',
		'post_status',
		'posts_per_page',
		'paged',
		'offset',
		'nopaging',
		'author',
		'post_parent',
		'post__in',
		'post__not_in',
		'author__in',
		'author__not_in',
		'date_query',
	);

	private const MAX_LIST = 1000;

	private const NUMERIC_TYPES = array( 'NUMERIC', 'SIGNED', 'UNSIGNED', 'DECIMAL' );

	private const CLAUSE_KEYS = array( 'key', 'value', 'compare', 'type' );

	/**
	 * Constructor.
	 *
	 * @param callable(string,string):(string|null) $fieldKind     For a meta key and post type: `text`, `number` (integer-valued), `decimal`, `date`, `related` (multi-valued ids) or `choices` (multi-valued strings; both LIKE probes only) for a managed single-valued
	 *                                                              scalar field; null for an unmanaged, multi-valued or serialized one.
	 * @param bool                                  $loggedIn       Whether a user is logged in; core then adds their own `private` posts to a
	 *                                                              query without `post_status`, which the translator does not answer.
	 * @param bool|null                             $exactDecimals  Compare decimal fields by stored value; null reads the `nfields/query/exact_decimals` filter.
	 * @param \Closure|null                         $mayBeEmpty     Whether a field (name, post type) may be saved empty: ACF then keeps a `''` meta row the typed tables
	 *                                                              do not show; null when no field is.
	 * @param \Closure|null                         $matchesEmpty   For such a field, whether `''` matches a clause (name, post type, clause), null when that cannot be told. Without it
	 *                                                              only comparisons `''` cannot match are translated.
	 */
	public function __construct( private $fieldKind, private bool $loggedIn = false, private ?bool $exactDecimals = null, private ?\Closure $mayBeEmpty = null, private ?\Closure $matchesEmpty = null ) {}

	/**
	 * Top-level clauses of the query being translated, by name, with the first under `''`.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $named = array();

	/**
	 * Fields of that query which a top-level clause keeps from being empty.
	 *
	 * @var array<string,bool>
	 */
	private array $filled = array();

	/**
	 * Whether a field may be saved empty on a post type.
	 *
	 * @param string $key  Field name.
	 * @param string $type Post type.
	 * @return bool
	 */
	private function maybeEmpty( string $key, string $type ): bool {
		return null !== $this->mayBeEmpty && (bool) ( $this->mayBeEmpty )( $key, $type );
	}

	/**
	 * Whether an empty meta string cannot match a comparison: `=` and IN with values that are not empty or zero.
	 *
	 * @param string $op    Operator.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	private static function skipsEmpty( string $op, mixed $value ): bool {
		if ( ! in_array( $op, array( '=', 'in' ), true ) ) {
			return false;
		}
		foreach ( (array) $value as $v ) {
			if ( ! is_scalar( $v ) || '' === trim( (string) $v ) || ( is_numeric( $v ) && 0.0 === (float) $v ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether decimal fields compare their exact stored values instead of core's cast values.
	 *
	 * @return bool
	 */
	private function exact(): bool {
		$this->exactDecimals ??= (bool) apply_filters( 'nfields/query/exact_decimals', false ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return $this->exactDecimals;
	}

	/**
	 * Field kind of a key, or null.
	 *
	 * @param string $key  Meta key.
	 * @param string $type Post type.
	 * @return string|null
	 */
	private function kind( string $key, string $type ): ?string {
		$kind = ( $this->fieldKind )( $key, $type );
		return in_array( $kind, array( 'text', 'number', 'decimal', 'date', 'datetime', 'datemixed' ), true ) ? $kind : null;
	}

	/**
	 * Whether a key is a managed multi-valued integer field (relationship, post object, user, taxonomy).
	 *
	 * @param string $key  Meta key.
	 * @param string $type Post type.
	 * @return bool
	 */
	private function isRelated( string $key, string $type ): bool {
		return 'related' === ( $this->fieldKind )( $key, $type );
	}

	/**
	 * Translate.
	 *
	 * @param array<string,mixed> $args WP_Query arguments.
	 * @return QuerySpec|null Null when any part cannot be answered exactly.
	 */
	public function translate( array $args ): ?QuerySpec {
		foreach ( array_keys( $args ) as $name ) {
			if ( in_array( $name, self::IGNORED, true ) ) {
				continue;
			}
			$v = $args[ $name ];
			if ( in_array( $name, array( 'has_password', 'post_password' ), true ) && null !== $v ) {
				return null; // Core filters on these whenever they are set, even when false or empty.
			}
			if ( 'meta_value' === $name && false === $v ) {
				return null; // Core's isset() and !== '' test makes false a filter on an empty value.
			}
			if ( null !== $v && false !== $v && '' !== $v && array() !== $v ) {
				return null; // Includes 0 and '0', which are real filters in core.
			}
		}

		$type = $args['post_type'] ?? 'post';
		if ( ! is_string( $type ) || '' === $type || 'any' === $type ) {
			return null;
		}

		$statuses = $this->statuses( $args['post_status'] ?? null );
		if ( null === $statuses ) {
			return null;
		}

		$conditions = array();
		if ( ! empty( $args['author'] ) ) {
			if ( ! is_scalar( $args['author'] ) || 1 !== preg_match( '/^\d+$/', (string) $args['author'] ) || (int) $args['author'] < 1 ) {
				return null;
			}
			$conditions[] = new Condition( 'author', '=', (int) $args['author'] );
		}
		if ( isset( $args['post_parent'] ) && '' !== $args['post_parent'] && false !== $args['post_parent'] ) {
			if ( ! is_scalar( $args['post_parent'] ) || 1 !== preg_match( '/^\d+$/', (string) $args['post_parent'] ) ) {
				return null;
			}
			$conditions[] = new Condition( 'parent', '=', (int) $args['post_parent'] );
		}

		$listed = $this->listConditions( $args );
		if ( null === $listed ) {
			return null;
		}
		$conditions = array_merge( $conditions, $listed );

		$meta_query = $args['meta_query'] ?? array();
		if ( ! is_array( $meta_query ) ) {
			return null;
		}
		$this->named  = array();
		$this->filled = array();
		$masks        = array();
		$groups       = array();
		$parts        = $this->metaParts( $meta_query, $type );
		if ( null === $parts ) {
			return null;
		}
		if ( ! empty( $args['meta_key'] ) ) {
			// A bare meta_key without orderby only filters on existence in core.
			$exists = is_string( $args['meta_key'] ) ? $this->fieldParts( array( 'key' => $args['meta_key'] ), $type ) : null; // phpcs:ignore WordPress.DB.SlowDBQuery
			if ( null === $exists ) {
				return null;
			}
			$parts = array_merge( $parts, $exists );
		}
		foreach ( $parts as $part ) {
			if ( $part instanceof MaskCondition ) {
				$masks[] = $part;
			} elseif ( $part instanceof ConditionGroup ) {
				$groups[] = $part;
			} else {
				$conditions[] = $part;
			}
		}

		$orders = $this->orders( $args, $type );
		if ( null === $orders ) {
			return null;
		}

		$rows = array();
		if ( array_key_exists( 'nfields', $args ) && null !== $args['nfields'] && array() !== $args['nfields'] ) {
			if ( ! is_array( $args['nfields'] ) || ! $this->nfieldsArgument( $args['nfields'], $type, $masks, $rows, $orders ) ) {
				return null;
			}
		}

		$paging = $this->paging( $args );
		if ( null === $paging ) {
			return null;
		}

		return new QuerySpec( ObjectType::Post, $type, $statuses, $conditions, $orders, $paging[0], $paging[1], $masks, $rows, null, $groups );
	}

	/**
	 * Conditions from post__in, post__not_in, author__in, author__not_in and date_query.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return Condition[]|null Null when a value is not exactly what core would use.
	 */
	private function listConditions( array $args ): ?array {
		$out = array();
		if ( ! empty( $args['author__in'] ) && ! empty( $args['author__not_in'] ) ) {
			return null; // Core lets one win; not worth mirroring.
		}
		if ( ! empty( $args['author'] ) && ( ! empty( $args['author__in'] ) || ! empty( $args['author__not_in'] ) ) ) {
			return null; // Core merges `author` into the author lists.
		}
		if ( ! empty( $args['post__in'] ) && ! empty( $args['post__not_in'] ) ) {
			return null;
		}
		foreach ( array(
			'post__in'       => array( 'ID', 'in' ),
			'post__not_in'   => array( 'ID', 'not_in' ),
			'author__in'     => array( 'author', 'in' ),
			'author__not_in' => array( 'author', 'not_in' ),
		) as $name => $map ) {
			$list = $args[ $name ] ?? null;
			if ( null === $list || array() === $list || '' === $list || false === $list ) {
				continue;
			}
			if ( ! is_array( $list ) || count( $list ) > self::MAX_LIST ) {
				return null;
			}
			$ids = array();
			foreach ( $list as $id ) {
				if ( ! is_int( $id ) && ! ( is_string( $id ) && 1 === preg_match( '/^[1-9]\d{0,17}$/', $id ) ) ) {
					return null; // Core absint()s; anything odd is left to it.
				}
				if ( (int) $id < 1 ) {
					return null;
				}
				$ids[] = (int) $id;
			}
			$out[] = new Condition( $map[0], $map[1], array_values( array_unique( $ids ) ) );
		}
		$date = $args['date_query'] ?? null;
		if ( null !== $date && array() !== $date && '' !== $date && false !== $date ) {
			$dates = $this->dateConditions( $date );
			if ( null === $dates ) {
				return null;
			}
			$out = array_merge( $out, $dates );
		}
		return $out;
	}

	/**
	 * Date conditions from `after` / `before` clauses written as full `Y-m-d H:i:s` strings on post_date, joined by AND.
	 * Date-only values and year / month / day parts default to different bounds in core, so they pass through.
	 *
	 * @param mixed $date date_query value.
	 * @return Condition[]|null
	 */
	private function dateConditions( mixed $date ): ?array {
		if ( ! is_array( $date ) ) {
			return null;
		}
		$single  = isset( $date['after'] ) || isset( $date['before'] );
		$clauses = $single ? array( $date ) : array_filter( $date, 'is_array' );
		if ( ! $single && array_diff( array_keys( $date ), array_keys( $clauses ), array( 'relation' ) ) !== array() ) {
			return null; // Top-level column, compare or inclusive set defaults for every clause.
		}
		if ( isset( $date['relation'] ) && 'AND' !== strtoupper( (string) $date['relation'] ) ) {
			return null;
		}
		if ( array() === $clauses || count( $clauses ) > 4 ) {
			return null;
		}
		$out = array();
		foreach ( $clauses as $clause ) {
			if ( ! is_array( $clause ) ) {
				return null;
			}
			foreach ( array_keys( $clause ) as $k ) {
				if ( ! in_array( $k, array( 'after', 'before', 'inclusive', 'column', 'compare' ), true ) ) {
					return null;
				}
			}
			if ( isset( $clause['column'] ) && 'post_date' !== $clause['column'] ) {
				return null;
			}
			if ( isset( $clause['compare'] ) && '=' !== $clause['compare'] ) {
				return null;
			}
			$inclusive = ! empty( $clause['inclusive'] );
			$found     = false;
			foreach ( array(
				'after'  => $inclusive ? '>=' : '>',
				'before' => $inclusive ? '<=' : '<',
			) as $k => $op ) {
				if ( ! isset( $clause[ $k ] ) ) {
					continue;
				}
				$v = $clause[ $k ];
				if ( ! is_string( $v ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $v, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59 ) {
					return null;
				}
				$out[] = new Condition( 'date', $op, $v );
				$found = true;
			}
			if ( ! $found ) {
				return null;
			}
		}
		return $out;
	}

	/**
	 * Statuses, or null for anything but a plain list of named statuses.
	 *
	 * @param mixed $status post_status value.
	 * @return Status[]|null
	 */
	private function statuses( mixed $status ): ?array {
		if ( null === $status || '' === $status ) {
			return $this->loggedIn ? null : array( Status::Publish );
		}
		return 'publish' === $status ? array( Status::Publish ) : null; // Other statuses depend on the user's capabilities (WP 3.3b).
	}

	/**
	 * A meta_query as parts that must all hold; unmanaged keys and comparisons NF answers differently return null.
	 *
	 * @param array<mixed> $meta_query The meta_query argument, or a group in it.
	 * @param string       $post_type  Post type.
	 * @param bool         $top        Whether it is the argument itself.
	 * @return array<int,Condition|MaskCondition|ConditionGroup>|null
	 */
	private function metaParts( array $meta_query, string $post_type, bool $top = true ): ?array {
		$or  = 'OR' === strtoupper( (string) ( $meta_query['relation'] ?? '' ) );
		$out = array();
		unset( $meta_query['relation'] );
		foreach ( $meta_query as $name => $clause ) {
			if ( ! is_array( $clause ) ) {
				return null;
			}
			$leaf = isset( $clause['key'] ) || isset( $clause['value'] );
			if ( $leaf && $top ) {
				// A clause inside OR or NOT EXISTS has no value on every match, so nothing can sort by it.
				$sorts        = ! $or && 'NOT EXISTS' !== strtoupper( (string) ( $clause['compare'] ?? '' ) );
				$known        = $sorts ? $clause : array();
				$this->named += is_int( $name ) ? array( '' => $known ) : array(
					''    => $known,
					$name => $known,
				);
			} elseif ( $top ) {
				$this->named += array( '' => array() );
			}
			$parts = $leaf ? $this->fieldParts( $clause, $post_type, $top && ! $or ) : $this->metaParts( $clause, $post_type, false );
			if ( null === $parts || array() === $parts ) {
				return null;
			}
			if ( $or ) {
				$out[] = 1 === count( $parts ) ? $parts[0] : new ConditionGroup( 'AND', $parts );
			} else {
				array_push( $out, ...$parts );
			}
		}
		return $or && count( $out ) > 1 ? array( new ConditionGroup( 'OR', $out ) ) : $out;
	}

	/**
	 * One clause as parts that must all hold, on its field even when that is named as a post column.
	 *
	 * @param array<mixed> $clause    Clause.
	 * @param string       $post_type Post type.
	 * @param bool         $required  Whether every match must satisfy it.
	 * @return array<int,Condition|MaskCondition|ConditionGroup>|null
	 */
	private function fieldParts( array $clause, string $post_type, bool $required = false ): ?array {
		$parts = $this->clauseParts( $clause, $post_type, $required );
		$key   = $clause['key'] ?? null;
		return null === $parts || ! is_string( $key ) || Compiler::field( $key ) === $key ? $parts : self::onField( $parts );
	}

	/**
	 * Parts that name a field, as Compiler::field() names it.
	 *
	 * @param array<int,Condition|MaskCondition|ConditionGroup> $parts Parts.
	 * @return array<int,Condition|MaskCondition|ConditionGroup>
	 */
	private static function onField( array $parts ): array {
		return array_map(
			static fn( $p ) => match ( true ) {
				$p instanceof ConditionGroup => new ConditionGroup( $p->relation, self::onField( $p->parts ) ),
				$p instanceof MaskCondition  => new MaskCondition( Compiler::field( $p->field ), $p->mode, $p->values ),
				default                      => new Condition( Compiler::field( $p->field ), $p->op, $p->value ),
			},
			$parts
		);
	}

	/**
	 * One clause as parts that must all hold.
	 *
	 * @param array<mixed> $clause    Clause.
	 * @param string       $post_type Post type.
	 * @param bool         $required  Whether every match must satisfy it.
	 * @return array<int,Condition|MaskCondition|ConditionGroup>|null
	 */
	private function clauseParts( array $clause, string $post_type, bool $required = false ): ?array {
		$key = $clause['key'] ?? null;
		if ( ! is_string( $key ) || '' === $key || array() !== array_diff( array_keys( $clause ), self::CLAUSE_KEYS ) ) {
			return null;
		}
		if ( ! $this->maybeEmpty( $key, $post_type ) ) {
			$this->filled[ $key ] = true;
			return $this->plainParts( $clause, $post_type );
		}
		if ( null === $this->matchesEmpty ) {
			$op = self::META_OPS[ strtoupper( (string) ( $clause['compare'] ?? '=' ) ) ] ?? '';
			return ! Pivot::isBorrowed( $post_type, $key ) && self::skipsEmpty( $op, $clause['value'] ?? '' ) ? $this->plainParts( $clause, $post_type ) : null;
		}
		// A field saved empty has a meta row in core, and no value in NF: it counts where `''` matches.
		$matches = ( $this->matchesEmpty )( $key, $post_type, $clause );
		$parts   = null === $matches ? null : $this->plainParts( $clause, $post_type );
		if ( null === $parts ) {
			return null;
		}
		if ( 'NOT EXISTS' === strtoupper( (string) ( $clause['compare'] ?? '' ) ) ) {
			return array_merge( $parts, array( new Condition( $key, 'not_empty' ) ) );
		}
		if ( ! $matches ) {
			if ( $required ) {
				$this->filled[ $key ] = true;
			}
			return $parts;
		}
		return array( new ConditionGroup( 'OR', array( 1 === count( $parts ) ? $parts[0] : new ConditionGroup( 'AND', $parts ), new Condition( $key, 'empty' ) ) ) );
	}

	/**
	 * One clause as conditions on stored values.
	 *
	 * @param array<mixed> $clause    Clause, with only known entries and a key.
	 * @param string       $post_type Post type.
	 * @return array<int,Condition|MaskCondition|ConditionGroup>|null
	 */
	private function plainParts( array $clause, string $post_type ): ?array {
		$key     = (string) $clause['key'];
		$compare = strtoupper( (string) ( $clause['compare'] ?? ( is_array( $clause['value'] ?? null ) ? 'IN' : '=' ) ) );
		$kind    = ( $this->fieldKind )( $key, $post_type );
		if ( 'related' === $kind || 'choices' === $kind ) {
			// ACF's serialized-array lookup `LIKE '"123"'` becomes a membership test.
			$like  = $clause['value'] ?? null;
			$ctype = strtoupper( (string) ( $clause['type'] ?? '' ) );
			if ( 'LIKE' !== $compare || ! is_string( $like ) || 1 !== preg_match( 'related' === $kind ? '/^"([1-9]\d*)"$/' : '/^"([^"]{1,191})"$/u', $like, $m ) || ( '' !== $ctype && 'CHAR' !== $ctype ) || trim( $m[1] ) !== $m[1] ) {
				return null;
			}
			return array( new MaskCondition( $key, 'any', array( $m[1] ) ) );
		}
		$kind = $this->kind( $key, $post_type );
		if ( null === $kind ) {
			return null;
		}
		if ( ! array_key_exists( 'value', $clause ) && ! isset( $clause['compare'] ) ) {
			$compare = 'EXISTS'; // Core reads a clause with neither as one.
		}
		$op = self::META_OPS[ $compare ] ?? null;
		if ( null === $op ) {
			return null; // LIKE, REGEXP and the rest are MetaSet's.
		}
		if ( in_array( $op, array( 'null', 'not_null' ), true ) ) {
			if ( 'not_null' === $op && array_key_exists( 'value', $clause ) ) {
				return null; // Core turns EXISTS with a value into `=`.
			}
			return array( new Condition( $key, $op ) ); // Existence needs no cast.
		}
		// Core compares as CHAR unless typed; NF compares by the field's own type. Only agree when they match.
		$type    = isset( $clause['type'] ) && is_string( $clause['type'] ) ? strtoupper( $clause['type'] ) : '';
		$untyped = '' === $type || 'CHAR' === $type;
		$date    = in_array( $kind, array( 'date', 'datetime', 'datemixed' ), true );
		if ( 'decimal' === $kind ) {
			$cast = DecimalCast::parseType( $type );
			if ( $this->exact() ? ! DecimalCast::isNumericType( $type ) : null === $cast ) {
				return null; // BINARY, UNSIGNED and the like cannot be reproduced from the exact value.
			}
		} elseif ( 'number' === $kind ) {
			// Untyped, core compares the text: only equality with canonical integers agrees with NF's integers.
			if ( $untyped ? ! in_array( $op, array( '=', '!=', 'in', 'not_in' ), true ) : ! in_array( $type, self::NUMERIC_TYPES, true ) ) {
				return null;
			}
		} elseif ( $date ? ! $untyped && 'DATE' !== $type && 'DATETIME' !== $type : ! $untyped ) {
			return null;
		}
		if ( 'text' === $kind && in_array( $op, array( '<', '<=', '>', '>=', 'between' ), true ) ) {
			return null; // Core compares text by the column collation; leave ranges on text to core.
		}
		if ( ! array_key_exists( 'value', $clause ) ) {
			return null;
		}
		$value = $clause['value'];
		if ( in_array( $op, array( 'between', 'in', 'not_in' ), true ) ) {
			if ( ! is_array( $value ) ) {
				$parts = preg_split( '/[,\s]+/', (string) $value );
				$value = false === $parts ? array() : $parts;
			}
			$value = array_values( $value );
			if ( array() === $value || ( 'between' === $op && 2 !== count( $value ) ) ) {
				return null;
			}
		} elseif ( ! is_scalar( $value ) ) {
			return null;
		}
		foreach ( (array) $value as $one ) {
			if ( ! is_scalar( $one ) ) {
				return null;
			}
			$str = (string) $one;
			if ( 'number' === $kind && ( $untyped ? ! ( is_int( $one ) || ( is_string( $one ) && 1 === preg_match( '/^(0|-?[1-9]\d*)$/', $one ) ) ) : 1 !== preg_match( '/^-?\d+$/', $str ) ) ) {
				return null;
			}
			if ( 'decimal' === $kind && 1 !== preg_match( '/^-?\d+(\.\d+)?$/', $str ) ) {
				return null;
			}
		}
		if ( $date ) {
			return self::fieldDateConditions( $key, $kind, $untyped ? 'CHAR' : $type, $op, array_map( 'strval', (array) $value ) );
		}
		if ( 'decimal' === $kind && ! $this->exact() ) {
			return DecimalCast::conditions( $key, $op, is_array( $value ) ? array_map( 'strval', $value ) : (string) $value, $cast[0] ?? 'trunc', $cast[1] ?? 0 );
		}
		try {
			return array( Builder::condition( $key, $op, $value ) );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * The NF argument: `row`, `related`, `orderby` and `count` (count is read by PreQuery).
	 *
	 * @param array<mixed>                        $nf     Argument.
	 * @param string                              $type   Post type.
	 * @param MaskCondition[]                     $masks  Receives related conditions.
	 * @param RowCondition[]                      $rows   Receives same-row conditions.
	 * @param array<int,array{0:string,1:string}> $orders Replaced when `orderby` is given.
	 * @return bool False when any part is not understood.
	 */
	private function nfieldsArgument( array $nf, string $type, array &$masks, array &$rows, array &$orders ): bool {
		if ( array() !== array_diff( array_keys( $nf ), array( 'row', 'related', 'orderby', 'count' ) ) ) {
			return false;
		}
		if ( isset( $nf['count'] ) && ! in_array( $nf['count'], array( 'exact', 'capped' ), true ) ) {
			return false;
		}
		foreach ( (array) ( $nf['related'] ?? array() ) as $field => $ids ) {
			if ( ! is_string( $field ) || ! $this->isRelated( $field, $type ) ) {
				return false;
			}
			$list = array_values( (array) $ids );
			if ( array() === $list ) {
				return false;
			}
			foreach ( $list as $id ) {
				if ( ! ( is_int( $id ) || is_string( $id ) ) || 1 !== preg_match( '/^[1-9]\d*$/', (string) $id ) ) {
					return false;
				}
			}
			$masks[] = new MaskCondition( $field, 'any', array_map( 'strval', $list ) );
		}
		$ops = array_values( self::META_OPS );
		foreach ( (array) ( $nf['row'] ?? array() ) as $series => $conds ) {
			if ( ! is_string( $series ) || ! is_array( $conds ) || array() === $conds ) {
				return false;
			}
			$built = array();
			foreach ( $conds as $c ) {
				if ( ! is_array( $c ) || count( $c ) < 2 || count( $c ) > 3 || ! isset( $c[0], $c[1] ) || ! is_string( $c[0] ) || ! in_array( $c[1], $ops, true ) ) {
					return false;
				}
				try {
					$built[] = Builder::condition( $c[0], $c[1], $c[2] ?? null );
				} catch ( \InvalidArgumentException ) {
					return false;
				}
			}
			$rows[] = new RowCondition( $series, $built );
		}
		if ( isset( $nf['orderby'] ) ) {
			if ( ! is_array( $nf['orderby'] ) || array() === $nf['orderby'] ) {
				return false;
			}
			$orders = array();
			foreach ( $nf['orderby'] as $field => $dir ) {
				$dir = is_string( $dir ) ? strtoupper( $dir ) : '';
				if ( ! is_string( $field ) || ! in_array( $dir, array( 'ASC', 'DESC' ), true ) ) {
					return false;
				}
				if ( ! in_array( $field, array( 'date', 'modified', 'menu_order', 'parent', 'ID' ), true ) && null === $this->kind( $field, $type ) ) {
					return false;
				}
				$orders[] = array( in_array( $field, array( 'date', 'modified', 'menu_order', 'parent', 'ID' ), true ) ? $field : Compiler::field( $field ), $dir );
			}
		}
		return true;
	}

	/**
	 * Conditions on a date field that match core's comparison of its meta value.
	 *
	 * CHAR (untyped) compares the meta text, so a value only agrees in the field's own fixed-width format: `Ymd` for
	 * date_picker, `Y-m-d H:i:s` for date_time_picker. DATETIME compares the instant. DATE compares the day of a
	 * date-time, which becomes a range: `= d` is `>= d AND < d+1`, `<= d` is `< d+1`, `> d` is `>= d+1`.
	 *
	 * @param string   $key    Field name.
	 * @param string   $kind   `date`, `datetime` or `datemixed`.
	 * @param string   $type   CHAR, DATE or DATETIME.
	 * @param string   $op     Operator.
	 * @param string[] $values Values (one for scalar operators).
	 * @return Condition[]|null
	 */
	private static function fieldDateConditions( string $key, string $kind, string $type, string $op, array $values ): ?array {
		$single = in_array( $op, array( 'between', 'in', 'not_in' ), true ) ? $values : $values[0];
		try {
			if ( 'CHAR' === $type ) {
				$format = match ( $kind ) {
					'date'     => '/^\d{8}$/',
					'datetime' => '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
					default    => null,
				};
				foreach ( $values as $v ) {
					if ( null === $format || 1 !== preg_match( $format, $v ) || null === self::instant( $v ) ) {
						return null;
					}
				}
				return array( Builder::condition( $key, $op, $single ) );
			}
			if ( 'DATETIME' === $type ) {
				$at = array_map( array( self::class, 'instant' ), $values );
				if ( in_array( null, $at, true ) ) {
					return null;
				}
				return array( Builder::condition( $key, $op, is_array( $single ) ? $at : $at[0] ) );
			}
			$days = array_map( array( self::class, 'day' ), $values );
			if ( in_array( null, $days, true ) ) {
				return null;
			}
			$start = static fn( string $d ): string => $d . ' 00:00:00';
			$next  = static fn( string $d ): string => ( new \DateTimeImmutable( $d, new \DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';
			return match ( $op ) {
				'='       => array( Builder::condition( $key, '>=', $start( $days[0] ) ), Builder::condition( $key, '<', $next( $days[0] ) ) ),
				'<'       => array( Builder::condition( $key, '<', $start( $days[0] ) ) ),
				'<='      => array( Builder::condition( $key, '<', $next( $days[0] ) ) ),
				'>'       => array( Builder::condition( $key, '>=', $next( $days[0] ) ) ),
				'>='      => array( Builder::condition( $key, '>=', $start( $days[0] ) ) ),
				'between' => array( Builder::condition( $key, '>=', $start( $days[0] ) ), Builder::condition( $key, '<', $next( $days[1] ) ) ),
				// A date_picker value has no time, so its day compares directly.
				default   => 'date' === $kind ? array( Builder::condition( $key, $op, is_array( $single ) ? array_map( $start, $days ) : $start( $days[0] ) ) ) : null,
			};
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * A valid day written `Y-m-d` or `Ymd`, as `Y-m-d`.
	 *
	 * @param string $v Value.
	 * @return string|null
	 */
	private static function day( string $v ): ?string {
		if ( 1 !== preg_match( '/^(\d{4})-?(\d{2})-?(\d{2})$/', $v, $m ) || ( 8 !== strlen( $v ) && 10 !== strlen( $v ) ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || '0000' === $m[1] ) {
			return null;
		}
		return "{$m[1]}-{$m[2]}-{$m[3]}";
	}

	/**
	 * A valid instant written `Y-m-d H:i:s`, `Y-m-d` or `Ymd`, as `Y-m-d H:i:s`.
	 *
	 * @param string $v Value.
	 * @return string|null
	 */
	private static function instant( string $v ): ?string {
		if ( 1 === preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $v, $m ) ) {
			$day = self::day( $m[1] );
			return null !== $day && (int) $m[2] < 24 && (int) $m[3] < 60 && (int) $m[4] < 60 ? $v : null;
		}
		$day = self::day( $v );
		return null === $day ? null : $day . ' 00:00:00';
	}

	/**
	 * Sort keys, matching core: `meta_value` and `meta_value_num` sort by the `meta_key` field, or the first meta_query
	 * clause; a clause's name sorts by that clause.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @param string              $type Post type.
	 * @return array<int,array{0:string,1:string}>|null
	 */
	private function orders( array $args, string $type ): ?array {
		$dir     = strtoupper( (string) ( $args['order'] ?? 'DESC' ) );
		$orderby = $args['orderby'] ?? 'date';
		$pairs   = array();
		if ( is_array( $orderby ) ) {
			foreach ( $orderby as $part => $d ) {
				$pairs[] = array( trim( (string) $part ), is_string( $d ) && 'ASC' === strtoupper( $d ) ? 'ASC' : 'DESC' );
			}
		} elseif ( is_string( $orderby ) && in_array( $dir, array( 'ASC', 'DESC' ), true ) ) {
			foreach ( (array) preg_split( '/\s+/', trim( $orderby ) ) as $part ) {
				$pairs[] = array( (string) $part, $dir );
			}
		}
		if ( array() === $pairs || '' === $pairs[0][0] ) {
			return null;
		}
		$primary = empty( $args['meta_key'] ) ? ( $this->named[''] ?? array() ) : array( 'key' => $args['meta_key'] ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$out     = array();
		foreach ( $pairs as list( $part, $d ) ) {
			switch ( $part ) {
				case 'date':
				case 'modified':
				case 'menu_order':
				case 'parent':
				case 'ID':
					$out[] = array( $part, $d );
					break;
				case 'post_date':
				case 'post_modified':
				case 'post_parent':
					$out[] = array( substr( $part, 5 ), $d );
					break;
				case 'title':
				case 'post_title':
					$out[] = array( 'post_title', $d );
					break;
				default:
					$meta   = in_array( $part, array( 'meta_value', 'meta_value_num' ), true ) || ( '' !== $part && ( $primary['key'] ?? '' ) === $part ) ? $primary : ( $this->named[ $part ] ?? array() );
					$key    = $meta['key'] ?? null;
					$number = 'meta_value_num' === $part;
					if ( ! is_string( $key ) || ! $this->sortable( $key, $type, $number ? '+0' : strtoupper( (string) ( $meta['type'] ?? '' ) ) ) ) {
						return null; // name, rand, relevance, post__in, none, or a field that sorts otherwise.
					}
					$out[] = array( Compiler::field( $key ), $d );
			}
		}
		return $out;
	}

	/**
	 * Whether NF sorts a field as core sorts its meta value under a cast.
	 *
	 * @param string $key  Field name.
	 * @param string $type Post type.
	 * @param string $cast Clause type, empty for none, or `+0`.
	 * @return bool
	 */
	private function sortable( string $key, string $type, string $cast ): bool {
		$kind = $this->kind( $key, $type );
		$fits = match ( $kind ) {
			'date'     => array( '', 'CHAR', 'DATE', 'DATETIME', 'NUMERIC', 'SIGNED', 'UNSIGNED', '+0' ), // `Ymd` sorts alike in every one.
			'datetime' => array( '', 'CHAR', 'DATETIME' ),
			'number'   => array( 'NUMERIC', 'SIGNED', '+0' ),
			'decimal'  => array( '+0' ),
			'text'     => array( '', 'CHAR' ),
			default    => array(), // A date field whose meta format varies by value sorts differently as text.
		};
		if ( ! in_array( $cast, $fits, true ) ) {
			return false;
		}
		if ( isset( $this->filled[ $key ] ) || ! $this->maybeEmpty( $key, $type ) ) {
			return true;
		}
		// Saved empty: no value in the pivot, which sorts as `''` sorts below every date and text. Among numbers it would sort as 0.
		return null !== $this->matchesEmpty && in_array( $kind, array( 'date', 'datetime', 'text' ), true );
	}

	/**
	 * Limit and offset with core's rules: offset overrides paged; -1 and nopaging mean no limit.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array{0:int,1:int}|null
	 */
	private function paging( array $args ): ?array {
		if ( ! empty( $args['nopaging'] ) ) {
			return array( 0, 0 );
		}
		$per = $args['posts_per_page'] ?? get_option( 'posts_per_page', 10 );
		foreach ( array( 'paged', 'offset' ) as $n ) {
			if ( isset( $args[ $n ] ) && '' !== $args[ $n ] && ( ! is_numeric( $args[ $n ] ) || (int) $args[ $n ] < 0 ) ) {
				return null;
			}
		}
		if ( ! is_numeric( $per ) ) {
			return null;
		}
		$per = (int) $per;
		if ( -1 === $per ) {
			return array( 0, 0 );
		}
		if ( $per < 1 ) {
			return null;
		}
		if ( isset( $args['offset'] ) && is_numeric( $args['offset'] ) ) {
			return array( $per, (int) $args['offset'] );
		}
		$paged = max( 1, (int) ( $args['paged'] ?? 0 ) );
		return array( $per, ( $paged - 1 ) * $per );
	}
}

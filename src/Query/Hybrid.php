<?php
/**
 * Hybrid mode, small path: NF resolves its own field conditions to IDs and core gets `post__in` (WP 3.3c2a).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Query;

use NFields\Install\Upgrader;
use NFields\Storage\Status;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.SlowDBQuery -- this class removes meta_key / meta_query from queries; it adds none.

/**
 * Runs on `pre_get_posts` for queries the full short-circuit does not answer. NF conditions (flat `meta_query`
 * clauses, `meta_key`, the `nfields` argument and NF-field ordering) are removed from the query and replaced by the IDs the
 * compiler found. Core never reads `wp_postmeta` for an NF field. Anything NF cannot answer exactly returns no rows.
 */
final class Hybrid {

	/**
	 * Default for the most IDs one `post__in` list may hold.
	 */
	public const ID_CAP = 5000;

	/**
	 * Default for the most IDs one list in memory may hold.
	 */
	public const SET_MAX = 500000;

	/**
	 * Default for the most IDs NF may hand core chunk by chunk.
	 */
	public const WALK_MAX = 5000000;

	/**
	 * Rows per read when fetching NF's ID list (filter `nfields/hybrid/chunk`, clamped to 50,000).
	 */
	public const CHUNK = 20000;

	/**
	 * Number of large mixed lists anonymous web requests read at a time before the next one waits (filter `nfields/hybrid/cold_slots`).
	 */
	public const COLD_SLOTS = 2;

	/**
	 * Default for the seconds one request waits for such a slot in all (filter `nfields/hybrid/cold_wait`).
	 */
	public const COLD_WAIT = 2;

	/**
	 * Seconds this request has waited.
	 *
	 * @var float
	 */
	private float $waited = 0.0;

	/**
	 * Object cache group of intersected ID lists.
	 */
	public const CACHE_GROUP = 'nfields_hybrid';

	/**
	 * Ownership lookups of this request, by post type and key.
	 *
	 * @var array<string,bool>
	 */
	private array $owned = array();

	/**
	 * Totals NF supplied for queries it paged itself.
	 *
	 * @var \WeakMap<\WP_Query,int>|null
	 */
	private ?\WeakMap $totals = null;

	/**
	 * Original `paged`, `offset` and `ignore_sticky_posts` of queries NF paged itself, put back once the posts are fetched.
	 *
	 * @var \WeakMap<\WP_Query,array{0:mixed,1:mixed,2:mixed}>|null
	 */
	private ?\WeakMap $restore = null;

	/**
	 * Queries that name NF fields and that the full short-circuit was expected to answer.
	 *
	 * @var \WeakMap<\WP_Query,bool>|null
	 */
	private ?\WeakMap $pending = null;

	/**
	 * What to add to the SQL of queries core runs (see QueryContext::clauses()), and their NF arguments.
	 *
	 * @var \WeakMap<\WP_Query,array{join:string,where:string,orderby:string,vars:array<string,mixed>}>|null
	 */
	private ?\WeakMap $sql = null;

	/**
	 * Query arguments NF takes out of a query.
	 */
	private const STRIPPED = array( 'meta_query', 'meta_key', 'meta_value', 'meta_value_num', 'meta_compare', 'meta_type', 'nfields', 'nfields_mode' );

	/**
	 * Set while a query the short-circuit handed back is run again: the next query skips the short-circuit.
	 *
	 * @var bool
	 */
	private bool $handedBack = false;

	/**
	 * Constructor.
	 *
	 * @param QueryContext  $context     Query context.
	 * @param PreQuery      $pre         Full short-circuit, asked first.
	 * @param \Closure|null $coreCurrent Whether core's meta rows of a field key are kept current (write-both), so core may answer what NF can't.
	 */
	public function __construct( private QueryContext $context, private PreQuery $pre, private ?\Closure $coreCurrent = null ) {}

	/**
	 * Add hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'pre_get_posts', array( $this, 'apply' ), 9999 );
		add_filter( 'posts_pre_query', array( $this, 'guardHandBack' ), 20, 2 );
		add_filter( 'found_posts', array( $this, 'foundPosts' ), 1, 2 );
		add_filter( 'the_posts', array( $this, 'restorePaging' ), 1, 2 );
	}

	/**
	 * Answer a query that names NF fields when the full short-circuit handed it back (no pivot set, unsupported shape),
	 * or whose SQL was built without its filters (`suppress_filters` set after NF saw it).
	 *
	 * @param mixed     $posts Posts from earlier filters.
	 * @param \WP_Query $query Query.
	 * @return mixed
	 */
	public function guardHandBack( $posts, $query ) {
		if ( ! $query instanceof \WP_Query ) {
			return $posts;
		}
		$vars = $query->query_vars;
		if ( null !== $this->sql && isset( $this->sql[ $query ] ) ) {
			$vars = array_merge( $vars, array_fill_keys( self::STRIPPED, null ), $this->sql[ $query ]['vars'] );
			unset( $this->sql[ $query ] );
		} elseif ( null !== $this->pending && isset( $this->pending[ $query ] ) ) {
			unset( $this->pending[ $query ] );
		} else {
			return $posts;
		}
		if ( null !== $posts ) {
			return $posts; // Answered by the short-circuit or another plugin.
		}
		// Run it again without the short-circuit.
		$this->handedBack = true;
		try {
			$again = new \WP_Query( $vars );
		} finally {
			$this->handedBack = false;
		}
		$query->set( 'nfields_mode', $again->get( 'nfields_mode' ) );
		// For `fields => ids` core counts after a posts_pre_query answer, from a statement that is not this query's.
		$this->totals         ??= new \WeakMap();
		$this->totals[ $query ] = (int) $again->found_posts;
		$query->found_posts     = $again->found_posts;
		$query->max_num_pages   = $again->max_num_pages;
		return $again->posts;
	}

	/**
	 * Put back the page a query asked for, so `get_query_var( 'paged' )` and pagination links stay right.
	 *
	 * @param mixed     $posts Posts.
	 * @param \WP_Query $query Query.
	 * @return mixed
	 */
	public function restorePaging( $posts, $query ) {
		if ( $query instanceof \WP_Query && null !== $this->restore && isset( $this->restore[ $query ] ) ) {
			list( $paged, $offset, $sticky ) = $this->restore[ $query ];
			$query->set( 'paged', $paged );
			$query->set( 'offset', $offset );
			$query->set( 'ignore_sticky_posts', $sticky );
			unset( $this->restore[ $query ] );
		}
		return $posts;
	}

	/**
	 * Early `found_posts`: the total of a query NF paged itself.
	 *
	 * @param int       $found Count so far.
	 * @param \WP_Query $query Query.
	 * @return int
	 */
	public function foundPosts( $found, $query ) {
		if ( $query instanceof \WP_Query && null !== $this->totals && isset( $this->totals[ $query ] ) ) {
			return $this->totals[ $query ];
		}
		return $found;
	}

	/**
	 * `pre_get_posts` callback.
	 *
	 * @param \WP_Query $query Query.
	 * @return void
	 */
	public function apply( $query ): void {
		if ( ! $query instanceof \WP_Query ) {
			return;
		}
		// A reused WP_Query object must not keep the total or paging of its previous run.
		if ( null !== $this->totals ) {
			unset( $this->totals[ $query ] );
		}
		if ( null !== $this->restore ) {
			unset( $this->restore[ $query ] );
		}
		if ( null !== $this->pending ) {
			unset( $this->pending[ $query ] );
		}
		if ( null !== $this->sql ) {
			unset( $this->sql[ $query ] );
		}
		if ( null !== $query->get( 'nfields_mode' ) && '' !== $query->get( 'nfields_mode' ) ) {
			return;
		}
		$skip             = $this->handedBack;
		$this->handedBack = false;
		$vars             = $query->query_vars;
		$type             = $this->postType( $vars );
		$types            = $this->candidateTypes( $vars, $type );
		try {
			$split = $this->split( $vars, $type, $types );
		} catch ( \Throwable $e ) {
			$this->failClosed( $query, 'backend: ' . $e->getMessage() );
			return;
		}
		if ( null === $split ) {
			return; // No NF field in the query: core as usual.
		}
		if ( ! $skip && $this->pre->translatable( $query ) ) {
			// The full short-circuit answers it; if it hands back anyway, guardHandBack() runs it again.
			$this->pending         ??= new \WeakMap();
			$this->pending[ $query ] = true;
			return;
		}
		if ( ! Upgrader::isCurrent() ) {
			$this->strip( $query, $split );
			$this->failClosed( $query, 'schema not current' );
			return;
		}
		$cap = max( 1, (int) apply_filters( 'nfields/hybrid/id_cap', self::ID_CAP ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		try {
			$spec = null === $split['args'] || null === $type ? null : $this->translator( false )->translate( $split['args'] );
			$ids  = null;
			if ( null !== $spec ) {
				$full = new QuerySpec( $spec->type, $spec->subtype, Status::cases(), $spec->conditions, $spec->orders, 0, 0, $spec->masks, $spec->rows, null, $spec->groups, $spec->within );
				/**
				 * Whether core runs a query whose SQL other plugins filter with NF's conditions in that SQL. False names the matching IDs.
				 *
				 * @param bool      $in_core Default true, except for searches, whose arguments a search engine may read.
				 * @param \WP_Query $query   Query.
				 */
				$filling = $this->context->filling( $full );
				if ( ! $filling && empty( $vars['suppress_filters'] ) && PreQuery::sqlIsFiltered() && apply_filters( 'nfields/hybrid/in_core_query', '' === (string) ( $vars['s'] ?? '' ), $query ) ) { // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
					$sql = $this->context->clauses( $full );
					if ( null !== $sql ) {
						$this->intoCore( $query, $split, $sql );
						return;
					}
				}
				$ids = $filling ? null : $this->context->idsOrNull( $this->limited( $full, array(), $cap + 1, 0 ), true );
			}
		} catch ( UnsupportedQueryException $e ) {
			$ids = null;
		} catch ( \Throwable $e ) {
			$this->strip( $query, $split );
			$this->failClosed( $query, 'backend: ' . $e->getMessage() );
			return;
		}
		if ( null === $ids || ! isset( $full ) ) {
			$this->exact( $query, $split, $types, $cap, isset( $full ) ? 'no pivot set for the post type' : 'unsupported NF condition' );
			return;
		}
		$this->strip( $query, $split );
		if ( count( $ids ) > $cap ) {
			$this->large( $query, $split, $full, $cap, $types, $vars );
			return;
		}
		$ids = self::allowed( $query->query_vars, $ids, $split['ordered'] );
		$query->set( 'post__in', array() === $ids ? array( 0 ) : $ids );
		if ( $split['ordered'] ) {
			$query->set( 'orderby', 'post__in' );
		}
		$query->set( 'nfields_mode', 'hybrid' );
	}

	/**
	 * Let core run a query whose SQL other plugins filter, with NF's conditions and order in that SQL: what they add still
	 * applies, and core pages and counts. The only place NF joins a core table; every other query names IDs.
	 *
	 * @param \WP_Query                                      $query Query.
	 * @param array<string,mixed>                            $split Split.
	 * @param array{join:string,where:string,orderby:string} $sql   SQL parts.
	 * @return void
	 */
	private function intoCore( \WP_Query $query, array $split, array $sql ): void {
		if ( ! $split['ordered'] ) {
			$sql['join']    = '';
			$sql['orderby'] = '';
		}
		$sql['vars'] = array_intersect_key( $query->query_vars, array_flip( self::STRIPPED ) );
		$this->strip( $query, $split );
		$query->set( 'nfields_mode', 'hybrid' );
		$this->sql         ??= new \WeakMap();
		$this->sql[ $query ] = $sql;
		// Added only now: PreQuery leaves every query to core while anything filters the SQL.
		add_filter( 'posts_clauses', array( $this, 'addSql' ), 9999, 2 );
	}

	/**
	 * `posts_clauses` callback.
	 *
	 * @param array<string,string> $clauses SQL clauses.
	 * @param \WP_Query            $query   Query.
	 * @return array<string,string>
	 */
	public function addSql( $clauses, $query ) {
		if ( null !== $this->sql && $query instanceof \WP_Query && isset( $this->sql[ $query ] ) ) {
			$sql                = $this->sql[ $query ];
			$clauses['where']  .= $sql['where'];
			$clauses['join']   .= $sql['join'];
			$clauses['orderby'] = '' === $sql['orderby'] ? $clauses['orderby'] : $sql['orderby'];
			unset( $this->sql[ $query ] );
			if ( 0 === count( $this->sql ) ) {
				remove_filter( 'posts_clauses', array( $this, 'addSql' ), 9999 );
			}
		}
		return $clauses;
	}

	/**
	 * Argument translator over this context's fields.
	 *
	 * @param bool $loggedIn Whether a user is logged in.
	 * @return ArgsTranslator
	 */
	private function translator( bool $loggedIn ): ArgsTranslator {
		return new ArgsTranslator( array( $this->context, 'fieldKind' ), $loggedIn, null, $this->context->mayBeEmpty( ... ), $this->context->matchesEmpty( ... ) );
	}

	/**
	 * Answer any meta_query on NF fields: the whole meta part becomes a set of IDs (see MetaSet), sorted by meta value
	 * when the query asks for it; core applies the rest of the query.
	 *
	 * @param \WP_Query           $query  Query.
	 * @param array<string,mixed> $split  Split.
	 * @param string[]            $types  Post types the query can reach.
	 * @param int                 $cap    ID cap.
	 * @param string              $reason Why the faster paths could not answer, reported if this one cannot either.
	 * @return void
	 * @throws UnsupportedQueryException Never: caught here.
	 */
	private function exact( \WP_Query $query, array $split, array $types, int $cap, string $reason ): void {
		$vars = $query->query_vars;
		$tree = new \WP_Meta_Query();
		$tree->parse_query_vars( $vars );
		try {
			if ( ! empty( $vars['nfields'] ) ) {
				throw new UnsupportedQueryException( 'The nfields argument.' );
			}
			$sets   = $this->context->metaSet();
			$set    = $sets->evaluate( (array) $tree->queries, $types );
			$orders = $this->metaOrders( $vars, $tree );
			$this->strip( $query, array_merge( $split, array( 'meta_query' => array(), 'strip_key' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$ids = array_keys( $set['ids'] );
			$own = array_map( 'intval', (array) $query->get( 'post__in' ) );
			if ( ! $set['not'] ) {
				$ids = self::allowed( $query->query_vars, $ids, false );
			} elseif ( array() !== $own ) {
				$ids        = array_values( array_diff( $own, $ids ) );
				$set['not'] = false;
			}
			if ( null === $orders && count( $ids ) <= $cap ) {
				if ( $set['not'] ) {
					$query->set( 'post__not_in', array_merge( array_map( 'intval', (array) $query->get( 'post__not_in' ) ), $ids ) );
				} else {
					$query->set( 'post__in', array() === $ids ? array( 0 ) : $ids );
				}
				$query->set( 'nfields_mode', 'exact' );
				return;
			}
			if ( null !== $orders && ! $set['not'] && count( $ids ) <= $cap ) {
				$this->finish( $query, $sets->sort( $ids, $orders, $types ), true );
				$query->set( 'nfields_mode', 'exact' );
				return;
			}
			$per    = empty( $vars['nopaging'] ) ? (int) ( $vars['posts_per_page'] ?? get_option( 'posts_per_page', 10 ) ) : -1;
			$offset = isset( $vars['offset'] ) && is_numeric( $vars['offset'] ) && (int) $vars['offset'] > 0 ? (int) $vars['offset'] : ( max( 1, (int) ( $vars['paged'] ?? 1 ) ) - 1 ) * max( 0, $per );
			if ( null === $orders && ! $set['not'] ) {
				// Too many IDs to name in one statement.
				$page                   = $this->walk( $query, array_chunk( $ids, $this->chunk() ), false, $offset, $per );
				$this->totals         ??= new \WeakMap();
				$this->totals[ $query ] = $page['total'];
				$this->finish( $query, $page['ids'], true, true );
				$query->set( 'nfields_mode', 'exact' );
				return;
			}
			// Every object but some, or a meta order: page the list here.
			if ( ! $set['not'] ) {
				$all = $this->walk( $query, array_chunk( $ids, $this->chunk() ), true, 0, 0 )['ids'];
			} else {
				$max  = max( 1, (int) apply_filters( 'nfields/hybrid/set_max', self::SET_MAX ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
				$core = $this->coreIds( $query, $max + 1, null === $orders );
				if ( count( $core ) > $max ) {
					$this->failClosed( $query, 'core side over ' . $max . ' ids' );
					return;
				}
				$keep = array_flip( $ids );
				$all  = array_values( array_filter( $core, static fn( int $id ): bool => ! isset( $keep[ $id ] ) ) );
			}
			if ( null !== $orders ) {
				$all = $sets->sort( $all, $orders, $types );
			}
			$this->totals         ??= new \WeakMap();
			$this->totals[ $query ] = count( $all );
			if ( $per > 0 ) {
				$all = array_slice( $all, $offset, $per );
			}
			$this->finish( $query, $all, true, true );
			$query->set( 'nfields_mode', 'exact' );
		} catch ( UnsupportedQueryException $e ) {
			$query->query_vars = $vars;
			if ( $this->coreAnswers( (array) $tree->queries, $types ) ) {
				return; // Write-both keeps core's meta rows current, so core's own answer is right.
			}
			$this->strip( $query, $split );
			$this->failClosed( $query, $reason );
		} catch ( \Throwable $e ) {
			$this->strip( $query, $split );
			$this->failClosed( $query, 'backend: ' . $e->getMessage() );
		}
	}

	/**
	 * Whether core's meta rows are current for every NF field a tree names.
	 *
	 * @param array<mixed> $tree  Tree.
	 * @param string[]     $types Post types.
	 * @return bool
	 */
	private function coreAnswers( array $tree, array $types ): bool {
		if ( null === $this->coreCurrent ) {
			return false;
		}
		foreach ( $tree as $part ) {
			if ( ! is_array( $part ) ) {
				continue;
			}
			foreach ( isset( $part['key'] ) ? (array) $part['key'] : array() as $key ) {
				foreach ( $types as $type ) {
					foreach ( $this->context->fieldsNamed( (string) $key, $type ) as $field ) {
						if ( ! ( $this->coreCurrent )( (string) $field['field_key'] ) ) {
							return false;
						}
					}
				}
			}
			if ( ! isset( $part['key'] ) && ! $this->coreAnswers( $part, $types ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Sort keys of a query that sorts by a meta value, as WP_Query reads `orderby`; null when it does not.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @param \WP_Meta_Query      $tree Its meta query.
	 * @return array<int,array{kind:string,key:string,cast:string,dir:string}>|null
	 * @throws UnsupportedQueryException When a meta sort is mixed with a sort NF cannot reproduce.
	 */
	private function metaOrders( array $vars, \WP_Meta_Query $tree ): ?array {
		global $wpdb;
		$orderby = $vars['orderby'] ?? '';
		if ( empty( $orderby ) || ( ! is_string( $orderby ) && ! is_array( $orderby ) ) ) {
			return null;
		}
		$tree->get_sql( 'post', $wpdb->posts, 'ID' ); // Builds the clause list; nothing runs.
		$clauses = $tree->get_clauses();
		$first   = reset( $clauses );
		$dir     = static fn( $d ): string => is_string( $d ) && 'ASC' === strtoupper( $d ) ? 'ASC' : 'DESC';
		$pairs   = array();
		if ( is_array( $orderby ) ) {
			foreach ( $orderby as $k => $d ) {
				$pairs[] = array( (string) $k, $dir( $d ) );
			}
		} else {
			foreach ( explode( ' ', urldecode( $orderby ) ) as $k ) {
				$pairs[] = array( $k, $dir( $vars['order'] ?? '' ) );
			}
		}
		$columns = array(
			'ID'            => 'ID',
			'name'          => 'post_name',
			'title'         => 'post_title',
			'date'          => 'post_date',
			'modified'      => 'post_modified',
			'author'        => 'post_author',
			'parent'        => 'post_parent',
			'type'          => 'post_type',
			'menu_order'    => 'menu_order',
			'comment_count' => 'comment_count',
		);
		$out     = array();
		$meta    = false;
		$other   = false;
		foreach ( $pairs as list( $k, $d ) ) {
			$col = $columns[ $k ] ?? $columns[ (string) preg_replace( '/^post_/', '', $k ) ] ?? null;
			if ( null !== $col ) {
				$out[] = array(
					'kind' => 'post',
					'key'  => $col,
					'cast' => '',
					'dir'  => $d,
				);
				continue;
			}
			$clause = null;
			$cast   = 'CHAR';
			if ( is_array( $first ) && is_string( $first['key'] ?? null ) && in_array( $k, array( 'meta_value', 'meta_value_num', $first['key'] ), true ) ) {
				$clause = $first;
				$cast   = 'meta_value_num' === $k ? '+0' : ( empty( $first['type'] ) ? 'CHAR' : (string) $first['cast'] );
			} elseif ( isset( $clauses[ $k ] ) && is_string( $clauses[ $k ]['key'] ?? null ) ) {
				$clause = $clauses[ $k ];
				$cast   = (string) $clause['cast'];
			}
			if ( null !== $clause ) {
				$meta  = true;
				$out[] = array(
					'kind' => 'meta',
					'key'  => (string) $clause['key'],
					'cast' => $cast,
					'dir'  => $d,
				);
			} elseif ( 'rand' === strtolower( $k ) || str_starts_with( strtolower( $k ), 'rand(' ) || in_array( $k, array( 'relevance', 'post__in', 'post_name__in', 'post_parent__in' ), true ) ) {
				$other = true;
			} // Anything else core ignores too.
		}
		if ( ! $meta ) {
			return null;
		}
		if ( $other ) {
			throw new UnsupportedQueryException( 'A meta sort mixed with another special sort.' );
		}
		return $out;
	}

	/**
	 * Copy of a spec with extra conditions, a limit and an offset.
	 *
	 * @param QuerySpec                       $s      Spec.
	 * @param Condition[]                     $extra  Conditions to add.
	 * @param int                             $limit  Limit.
	 * @param int                             $offset Offset.
	 * @param array<int,int|string|null>|null $after  Seek cursor (replaces the offset), or null.
	 * @return QuerySpec
	 */
	private function limited( QuerySpec $s, array $extra, int $limit, int $offset, ?array $after = null ): QuerySpec {
		return new QuerySpec( $s->type, $s->subtype, $s->statuses, array_merge( $s->conditions, $extra ), $s->orders, $limit, $offset, $s->masks, $s->rows, $after, $s->groups, $s->within );
	}

	/**
	 * Large path: the NF condition set is over the ID cap. Start from the smaller side, or page in NF's own order.
	 *
	 * @param \WP_Query           $query Query (NF clauses already stripped).
	 * @param array<string,mixed> $split Split.
	 * @param QuerySpec           $full  NF conditions over every status, no limit.
	 * @param int                 $cap   ID cap.
	 * @param string[]            $types Post types the query can reach.
	 * @param array<string,mixed> $whole Query vars before the NF clauses were stripped.
	 * @return void
	 */
	private function large( \WP_Query $query, array $split, QuerySpec $full, int $cap, array $types, array $whole ): void {
		$vars = $query->query_vars;
		$per  = (int) ( $vars['posts_per_page'] ?? get_option( 'posts_per_page', 10 ) );
		if ( ! empty( $vars['nopaging'] ) || $per < 1 ) {
			$query->query_vars = $whole;
			$this->exact( $query, $split, $types, $cap, 'more than ' . $cap . ' ids and no page size' );
			return;
		}
		$offset = isset( $vars['offset'] ) && is_numeric( $vars['offset'] ) && (int) $vars['offset'] > 0 ? (int) $vars['offset'] : ( max( 1, (int) ( $vars['paged'] ?? 1 ) ) - 1 ) * $per;
		try {
			// Other plugins' SQL filters hide rows NF doesn't know of.
			$known    = ! empty( $vars['suppress_filters'] ) || ! PreQuery::sqlIsFiltered();
			$statuses = $known && $this->isPure( $vars ) ? $this->coreStatuses( $vars, $full->subtype ) : null;
			$spec     = null === $statuses ? null : $this->pureSpec( $split, $vars, $statuses, $per, $offset );
			if ( null !== $spec ) {
				// Nothing on the core side but type, status and paging: NF pages its own list.
				$ids = $this->context->idsStrict( $spec, true );
				if ( empty( $vars['no_found_rows'] ) ) {
					$this->totals         ??= new \WeakMap();
					$this->totals[ $query ] = $this->context->count( $spec, false, count( $ids ) );
				}
				$this->finish( $query, $ids, true, true );
				return;
			}
			$core = $this->coreIds( $query, $cap + 1 );
			if ( count( $core ) <= $cap ) {
				// Core side is the smaller one: filter it on the NF side.
				$ids = array() === $core ? array() : $this->context->idsStrict( $this->limited( $full, array( new Condition( 'ID', 'in', $core ) ), $cap + 1, 0 ), true );
				$this->finish( $query, $ids, (bool) $split['ordered'] );
				return;
			}
			$this->intersect( $query, $full, $split, $offset, $per );
		} catch ( UnsupportedQueryException $e ) {
			$query->query_vars = $whole;
			$this->exact( $query, $split, $types, $cap, 'unsupported NF condition' );
		} catch ( \Throwable $e ) {
			$this->failClosed( $query, 'backend: ' . $e->getMessage() );
		}
	}

	/**
	 * Spec for a query NF pages itself, or null when the translator can't express it.
	 *
	 * @param array<string,mixed> $split    Split.
	 * @param array<string,mixed> $vars     Query vars (NF clauses stripped).
	 * @param Status[]            $statuses Statuses core would return for this query and user.
	 * @param int                 $per      Page size.
	 * @param int                 $offset   Rows to skip.
	 * @return QuerySpec|null
	 */
	private function pureSpec( array $split, array $vars, array $statuses, int $per, int $offset ): ?QuerySpec {
		$args = $split['args'];
		if ( ! is_array( $args ) ) {
			return null;
		}
		unset( $args['nopaging'] );
		$args['post_status']    = 'publish'; // Replaced by $statuses below.
		$args['posts_per_page'] = $per;
		$args['offset']         = $offset;
		if ( ! isset( $args['orderby'] ) && ! empty( $vars['orderby'] ) ) {
			$args['orderby'] = $vars['orderby'];
			$args['order']   = $vars['order'] ?? 'DESC';
		}
		$s = $this->translator( is_user_logged_in() )->translate( $args );
		return null === $s ? null : new QuerySpec( $s->type, $s->subtype, $statuses, $s->conditions, $s->orders, $s->limit, $s->offset, $s->masks, $s->rows, $s->after, $s->groups, $s->within );
	}

	/**
	 * Statuses core would return for this query and user, or null when NF can't express them as a status list
	 * (another status argument, custom statuses, or the user's own private posts without `read_private_posts`).
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @param string              $type Post type.
	 * @return Status[]|null
	 */
	private function coreStatuses( array $vars, string $type ): ?array {
		global $wpdb;
		$status = $vars['post_status'] ?? '';
		if ( 'publish' === $status || array( 'publish' ) === $status ) {
			return array( Status::Publish );
		}
		if ( ( '' !== $status && array() !== $status ) || ( ! empty( $vars['perm'] ) && 'readable' !== $vars['perm'] ) ) {
			return null;
		}
		$names = array_values( get_post_stati( array( 'public' => true ) ) );
		if ( is_admin() ) {
			$names = array_merge(
				$names,
				array_values(
					get_post_stati(
						array(
							'protected'              => true,
							'show_in_admin_all_list' => true,
						)
					)
				)
			);
		}
		if ( is_user_logged_in() ) {
			$private = array_values( get_post_stati( array( 'private' => true ) ) );
			$object  = get_post_type_object( $type );
			if ( current_user_can( $object ? $object->cap->read_private_posts : 'read_private_posts' ) ) {
				$names = array_merge( $names, $private );
			} elseif ( array() !== $private ) {
				// Core adds the user's own private posts: a status list can't say "own", so only go on when there are none.
				$in  = implode( ',', array_fill( 0, count( $private ), '%s' ) );
				$own = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d AND post_status IN ($in) LIMIT 1", array_merge( array( $type, get_current_user_id() ), $private ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				if ( null !== $own ) {
					return null;
				}
			}
		}
		$out = array();
		foreach ( array_unique( $names ) as $name ) {
			$code = Status::fromName( (string) $name );
			if ( null === $code ) {
				return null;
			}
			$out[] = $code;
		}
		return $out;
	}

	/**
	 * The IDs of a list that the query's own `post__in` or `post__not_in` allows. Core reads the second only without the
	 * first, which NF is about to set.
	 *
	 * @param array<string,mixed> $vars    Query vars.
	 * @param int[]               $ids     IDs.
	 * @param bool                $ordered Keep their order; otherwise that of `post__in`.
	 * @return int[]
	 */
	private static function allowed( array $vars, array $ids, bool $ordered ): array {
		$in  = array_map( 'intval', (array) ( $vars['post__in'] ?? array() ) );
		$not = array_map( 'intval', (array) ( $vars['post__not_in'] ?? array() ) );
		if ( array() !== $in ) {
			return array_values( $ordered ? array_intersect( $ids, $in ) : array_intersect( $in, $ids ) );
		}
		return array() === $not ? $ids : array_values( array_diff( $ids, $not ) );
	}

	/**
	 * Set the final ID list on the query.
	 *
	 * @param \WP_Query $query  Query.
	 * @param int[]     $ids    IDs in the order core must return them.
	 * @param bool      $ordered Whether the IDs are in the wanted order (core must keep it).
	 * @param bool      $paged  Whether the list is already the requested page.
	 * @return void
	 */
	private function finish( \WP_Query $query, array $ids, bool $ordered, bool $paged = false ): void {
		if ( ! $paged ) {
			$ids = self::allowed( $query->query_vars, $ids, $ordered );
		}
		$query->set( 'post__in', array() === $ids ? array( 0 ) : $ids );
		if ( $ordered ) {
			$query->set( 'orderby', 'post__in' );
		}
		if ( $paged ) {
			$this->restore         ??= new \WeakMap();
			$this->restore[ $query ] = array( $query->get( 'paged' ), $query->get( 'offset' ), $query->get( 'ignore_sticky_posts' ) );
			if ( (int) $query->get( 'paged' ) > 1 ) {
				// Core adds sticky posts on page 1 only; with `paged` forced to 1 it would add them to every page.
				$query->set( 'ignore_sticky_posts', true );
			}
			$query->set( 'paged', 1 );
			$query->set( 'offset', 0 );
		}
		$query->set( 'nfields_mode', 'hybrid' );
	}

	/**
	 * Vars of a query for the core side (its non-NF conditions), as IDs.
	 *
	 * @param \WP_Query $query Query.
	 * @return array<string,mixed>
	 */
	private function coreVars( \WP_Query $query ): array {
		return array_merge(
			$query->query_vars,
			array(
				'fields'              => 'ids',
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
				'nfields_mode'        => 'core-side',
				'paged'               => 1,
				'offset'              => 0,
				'nopaging'            => false,
			)
		);
	}

	/**
	 * Rows per read (filter `nfields/hybrid/chunk`).
	 *
	 * @return int
	 */
	private function chunk(): int {
		return max( 1, min( 50000, (int) apply_filters( 'nfields/hybrid/chunk', self::CHUNK ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	}

	/**
	 * IDs of the core side of the query, unordered, at most `$limit` of them.
	 *
	 * @param \WP_Query $query     Query.
	 * @param int       $limit     Limit.
	 * @param bool      $keepOrder Keep the query's own order instead of `none`.
	 * @return int[]
	 */
	private function coreIds( \WP_Query $query, int $limit, bool $keepOrder = false ): array {
		$vars                   = $this->coreVars( $query );
		$vars['posts_per_page'] = $limit;
		if ( ! $keepOrder ) {
			$vars['orderby'] = 'none';
		}
		$chunk = $this->chunk();
		if ( $limit <= $chunk || ! empty( $vars['suppress_filters'] ) ) { // Reading in chunks filters the SQL.
			return array_map( 'intval', (array) ( new \WP_Query() )->query( $vars ) );
		}
		return $keepOrder ? $this->coreIdsPaged( $vars, $limit, $chunk ) : $this->coreIdsSeek( $vars, $limit, $chunk );
	}

	/**
	 * Which of these IDs the core side of the query matches, in its own order, and how many.
	 *
	 * @param \WP_Query $query   Query.
	 * @param int[]     $in      IDs.
	 * @param int       $limit   Most IDs to return; all below 1.
	 * @param bool      $ordered Whether core's order matters.
	 * @return array{0:int[],1:int} IDs, and the total without the limit.
	 */
	private function coreAmong( \WP_Query $query, array $in, int $limit, bool $ordered ): array {
		global $wpdb;
		$vars = $this->coreVars( $query );
		$in   = self::allowed( $vars, $in, false );
		if ( array() === $in ) {
			return array( array(), 0 );
		}
		$vars['post__in']       = $in;
		$vars['posts_per_page'] = $limit > 0 ? $limit : -1;
		$vars['nopaging']       = $limit < 1;
		$vars['no_found_rows']  = $limit < 1;
		if ( ! $ordered ) {
			$vars['orderby'] = 'none';
		}
		// Ties in core's order must fall alike in every read.
		$tie = static fn ( string $o ): string => '' === trim( $o ) ? $o : $o . ", {$wpdb->posts}.ID ASC";
		$sub = new \WP_Query();
		add_filter( 'posts_orderby', $tie, 999999 );
		try {
			$ids = array_map( 'intval', (array) $sub->query( $vars ) );
		} finally {
			remove_filter( 'posts_orderby', $tie, 999999 );
		}
		return array( $ids, $limit < 1 ? count( $ids ) : (int) $sub->found_posts );
	}

	/**
	 * A page of the objects that NF and core both match. Core sees NF's IDs a chunk at a time, so the work grows with NF's
	 * matches and not with the site.
	 *
	 * @param \WP_Query $query   Query (NF clauses already stripped).
	 * @param iterable  $chunks  NF's IDs.
	 * @param bool      $ordered Whether NF's IDs come in the wanted order; otherwise core orders them.
	 * @param int       $offset  Rows to skip.
	 * @param int       $per     Page size; everything below 1.
	 * @phpstan-param iterable<int[]> $chunks
	 * @return array{ids:int[],total:int}
	 */
	private function walk( \WP_Query $query, iterable $chunks, bool $ordered, int $offset, int $per ): array {
		$need   = $per > 0 ? $offset + $per : 0;
		$random = is_string( $query->get( 'orderby' ) ) && str_starts_with( strtolower( $query->get( 'orderby' ) ), 'rand' );
		$ids    = array();
		$total  = 0;
		$reads  = 0;
		foreach ( $chunks as $chunk ) {
			++$reads;
			if ( $ordered ) {
				list( $rows, $found ) = $this->coreAmong( $query, $chunk, 0, false );
				if ( $need < 1 || count( $ids ) < $need ) {
					$keep = array_flip( $rows );
					array_push( $ids, ...array_values( array_filter( $chunk, static fn ( int $id ): bool => isset( $keep[ $id ] ) ) ) );
				}
			} else {
				// The page can only hold what is among the first rows of its own chunk; a random one, anything.
				list( $rows, $found ) = $this->coreAmong( $query, $chunk, $random ? 0 : $need, true );
				array_push( $ids, ...$rows );
			}
			$total += $found;
		}
		if ( ! $ordered && $reads > 1 ) {
			$ids = $this->coreAmong( $query, $ids, $need, true )[0];
		}
		return array(
			'ids'   => array_slice( $ids, $per > 0 ? $offset : 0, $per > 0 ? $per : null ),
			'total' => $total,
		);
	}

	/**
	 * Core's IDs in chunks keyed on the ID (order does not matter), so no single read holds the whole list. Stops one past `$limit`.
	 *
	 * @param array<string,mixed> $vars  Query vars of the core-side query.
	 * @param int                 $limit Ceiling.
	 * @param int                 $chunk Rows per read.
	 * @return int[]
	 * @throws \RuntimeException When a read does not advance.
	 */
	private function coreIdsSeek( array $vars, int $limit, int $chunk ): array {
		global $wpdb;
		$vars['orderby'] = 'ID';
		$vars['order']   = 'ASC';
		$last            = 0;
		$out             = array();
		$have            = 0;
		$seek            = static function ( string $where ) use ( &$last, $wpdb ): string {
			return $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $last );
		};
		while ( $have < $limit ) {
			$vars['posts_per_page'] = min( $chunk, $limit - $have );
			add_filter( 'posts_where', $seek );
			try {
				$rows = array_map( 'intval', (array) ( new \WP_Query() )->query( $vars ) );
			} finally {
				remove_filter( 'posts_where', $seek );
			}
			array_push( $out, ...$rows );
			$have += count( $rows );
			if ( count( $rows ) < $vars['posts_per_page'] ) {
				break;
			}
			if ( $last >= (int) end( $rows ) ) {
				throw new \RuntimeException( 'Core ID read did not advance.' );
			}
			$last = (int) end( $rows );
		}
		return $out;
	}

	/**
	 * Core's IDs in the query's own order, one page of `$chunk` per read (core cannot seek on an arbitrary order). Stops one past `$limit`.
	 *
	 * @param array<string,mixed> $vars  Query vars of the core-side query.
	 * @param int                 $limit Ceiling.
	 * @param int                 $chunk Rows per read.
	 * @return int[]
	 * @throws \RuntimeException When a read does not advance.
	 */
	private function coreIdsPaged( array $vars, int $limit, int $chunk ): array {
		global $wpdb;
		if ( is_string( $vars['orderby'] ?? null ) && str_starts_with( strtolower( $vars['orderby'] ), 'rand' ) ) {
			$vars['orderby'] = 'ID'; // A random order cannot be paged; the order of an intersection is not random-stable anyway.
		}
		// Ties in core's order would make OFFSET pages overlap or skip rows: end every read with the ID.
		$tie  = static fn ( string $o ): string => '' === trim( $o ) ? "{$wpdb->posts}.ID ASC" : $o . ", {$wpdb->posts}.ID ASC";
		$out  = array();
		$have = 0;
		while ( $have < $limit ) {
			$vars['posts_per_page'] = $chunk;
			$vars['paged']          = 1;
			$vars['offset']         = $have;
			add_filter( 'posts_orderby', $tie, 999999 );
			try {
				$rows = array_map( 'intval', (array) ( new \WP_Query() )->query( $vars ) );
			} finally {
				remove_filter( 'posts_orderby', $tie, 999999 );
			}
			$n = count( $rows );
			if ( $n > 0 && $have > 0 && array_slice( $out, -$n ) === $rows ) {
				throw new \RuntimeException( 'Core ID read did not advance.' );
			}
			array_push( $out, ...$rows );
			$have += $n;
			if ( $n < $chunk ) {
				break;
			}
		}
		return array_slice( $out, 0, $limit );
	}

	/**
	 * Both sides are large: core filters NF's IDs, so the page and the total are exact for every user and every order.
	 * With NF ordering the result keeps NF's order; otherwise core's.
	 *
	 * @param \WP_Query           $query  Query (NF clauses already stripped).
	 * @param QuerySpec           $full   NF spec, no limit.
	 * @param array<string,mixed> $split  Split.
	 * @param int                 $offset Rows to skip.
	 * @param int                 $per    Page size.
	 * @return void
	 */
	private function intersect( \WP_Query $query, QuerySpec $full, array $split, int $offset, int $per ): void {
		$max     = max( 1, (int) apply_filters( 'nfields/hybrid/set_max', self::WALK_MAX ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$ordered = (bool) $split['ordered'];
		$key     = $this->cacheKey( $query, $full, array( $ordered, $max, $offset, $per ) );
		$page    = null === $key ? false : wp_cache_get( $key, self::CACHE_GROUP );
		if ( ! is_array( $page ) ) {
			$waited = $this->waited;
			$slot   = $this->takeSlot( $query );
			try {
				// The request it waited for may have read the same list.
				$page = null !== $key && $this->waited > $waited ? wp_cache_get( $key, self::CACHE_GROUP, true ) : false;
				if ( ! is_array( $page ) ) {
					$page = $this->walk( $query, $this->nfieldsChunks( $full, $max ), $ordered, $offset, $per );
				}
			} finally {
				$this->releaseSlot( $slot );
			}
			if ( null !== $key ) {
				wp_cache_set( $key, $page, self::CACHE_GROUP, 300 );
			}
		}
		if ( empty( $query->query_vars['no_found_rows'] ) ) {
			$this->totals         ??= new \WeakMap();
			$this->totals[ $query ] = $page['total'];
		}
		$this->finish( $query, $page['ids'], true, true );
	}

	/**
	 * NF's matching IDs in query order, in chunks, so no single result set holds the whole list.
	 *
	 * @param QuerySpec $full NF spec, no limit.
	 * @param int       $max  Ceiling.
	 * @return \Generator<int,int[]>
	 * @throws \RuntimeException When there are more than `$max`, or the list changes during the read.
	 */
	private function nfieldsChunks( QuerySpec $full, int $max ): \Generator {
		$chunk = $this->chunk();
		$have  = 0;
		$after = null;
		do {
			$rows = $this->context->idsStrict( $this->limited( $full, array(), $chunk, null === $after ? $have : 0, $after ), true );
			if ( array() === $rows ) {
				return;
			}
			$read  = count( $rows );
			$have += $read;
			if ( $have > $max ) {
				throw new \RuntimeException( 'NF side over ' . $max . ' ids' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			yield $rows;
			// Seek on the last row's sort key and ID: no OFFSET rescan. Null when the row vanished mid-read: then the offset, rather than a short list.
			$after = $this->context->cursor( $full, (int) end( $rows ) );
		} while ( $read === $chunk );
	}

	/**
	 * Take a cold-intersection slot. Logged-in users and WP-CLI pass; every other request waits its turn, cron included:
	 * wp-cron.php is public, so cron is not a trusted context. One that has waited long enough reads its list without a
	 * slot: a visitor never gets an empty list because the site is busy.
	 *
	 * @param \WP_Query $query Query.
	 * @return string|null Lock name held, null without a slot.
	 */
	private function takeSlot( \WP_Query $query ): ?string {
		// GET_LOCK is re-entrant within one connection: only a second request (another connection) sees a slot as busy.
		if ( is_user_logged_in() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return null;
		}
		$slots = max( 1, min( 16, (int) apply_filters( 'nfields/hybrid/cold_slots', self::COLD_SLOTS ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$most  = max( 0.0, min( 10.0, (float) apply_filters( 'nfields/hybrid/cold_wait', self::COLD_WAIT ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		$start = microtime( true );
		$past  = $this->waited;
		for ( ;; ) {
			for ( $i = 0; $i < $slots; $i++ ) {
				if ( $this->context->tryLock( 'hybrid_cold_' . $i ) ) {
					return 'hybrid_cold_' . $i;
				}
			}
			$this->waited = $past + microtime( true ) - $start;
			if ( $this->waited >= $most ) {
				break;
			}
			usleep( 50000 );
		}
		/**
		 * Fires when a visitor's large mixed query found every cold slot busy for as long as it may wait, and runs without one.
		 *
		 * @param \WP_Query $query Query.
		 */
		do_action( 'nfields/hybrid/busy', $query ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		return null;
	}

	/**
	 * Release a slot taken by takeSlot().
	 *
	 * @param string|null $slot Lock name.
	 * @return void
	 */
	private function releaseSlot( ?string $slot ): void {
		if ( null !== $slot ) {
			$this->context->unlock( $slot );
		}
	}

	/**
	 * Cache key of an intersection: the query, the NF side's version and the bounds. Null when the version is unknown,
	 * or another plugin filters the SQL: what its filters do (a language, say) is not in the key.
	 *
	 * @param \WP_Query           $query Query.
	 * @param QuerySpec           $full  NF spec.
	 * @param array<int,int|bool> $page  What else the result depends on.
	 * @return string|null
	 */
	private function cacheKey( \WP_Query $query, QuerySpec $full, array $page ): ?string {
		$version = $this->context->version( $full );
		if ( null === $version || ( empty( $query->query_vars['suppress_filters'] ) && PreQuery::sqlIsFiltered() ) ) {
			return null;
		}
		$vars = $query->query_vars;
		foreach ( array( 'paged', 'offset', 'posts_per_page', 'nopaging', 'no_found_rows' ) as $name ) {
			unset( $vars[ $name ] );
		}
		if ( ! empty( $vars['meta_query'] ) ) {
			return null; // Meta writes on core-side keys do not bump any cache version.
		}
		$json = wp_json_encode( array( $vars, $full, $page, $version, wp_cache_get_last_changed( 'posts' ), wp_cache_get_last_changed( 'terms' ), is_user_logged_in() ? get_current_user_id() : 0 ) );
		return false === $json ? null : 'x:' . md5( $json );
	}

	/**
	 * Whether the query has no core conditions besides type, status, order and paging.
	 *
	 * @param array<string,mixed> $vars Query vars (NF clauses stripped).
	 * @return bool
	 */
	private function isPure( array $vars ): bool {
		$ok   = array( 'post_type', 'post_status', 'posts_per_page', 'paged', 'offset', 'nopaging', 'order', 'orderby', 'nfields_mode', 'nfields_count', 'no_found_rows', 'cache_results', 'update_post_term_cache', 'update_post_meta_cache', 'lazy_load_term_meta', 'update_menu_item_cache', 'ignore_sticky_posts', 'suppress_filters', 'fields', 'perm', 'comments_per_page' );
		$zero = array( 'p', 'page', 'page_id', 'attachment_id', 'm', 'year', 'monthnum', 'day', 'w', 'hour', 'minute', 'second', 'tag_id', 'posts_per_archive_page' );
		foreach ( $vars as $name => $value ) {
			if ( in_array( $name, $ok, true ) || ( in_array( $name, $zero, true ) && ( 0 === $value || '0' === $value ) ) ) {
				continue;
			}
			if ( null !== $value && false !== $value && '' !== $value && array() !== $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Post type to resolve against, or null when the query names none or several.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @return string|null
	 */
	private function postType( array $vars ): ?string {
		$t = $vars['post_type'] ?? '';
		if ( is_array( $t ) && 1 === count( $t ) ) {
			$t = reset( $t );
		}
		if ( '' === $t || null === $t ) {
			return 'post';
		}
		return is_string( $t ) && 'any' !== $t ? $t : null;
	}

	/**
	 * Post types a query can reach, for deciding whether a meta key is an NF field.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @param string|null         $type Single post type, when there is one.
	 * @return string[]
	 */
	private function candidateTypes( array $vars, ?string $type ): array {
		if ( null !== $type ) {
			return array( $type );
		}
		$t = $vars['post_type'] ?? '';
		if ( is_array( $t ) ) {
			return array_values( array_filter( array_map( 'strval', $t ), static fn ( string $s ): bool => '' !== $s ) );
		}
		return array_values( get_post_types( array( 'exclude_from_search' => false ) ) );
	}

	/**
	 * Separate the NF part of the query from core's.
	 *
	 * @param array<string,mixed> $vars Query vars.
	 * @param string|null         $type  Post type, null when the query names none or several.
	 * @param string[]            $types Post types the query can reach; a key owned in any of them counts as NF's.
	 * @return array{args:array<string,mixed>|null,meta_query:array<mixed>,strip_key:bool,ordered:bool}|null Null when no NF field is involved.
	 */
	private function split( array $vars, ?string $type, array $types ): ?array {
		$owns = function ( $key ) use ( $types ): bool {
			if ( ! is_string( $key ) || '' === $key ) {
				return false;
			}
			foreach ( $types as $t ) {
				$id = $t . "\0" . $key;
				if ( ! isset( $this->owned[ $id ] ) ) {
					try {
						$this->owned[ $id ] = $this->context->ownsField( $key, $t );
					} catch ( \Throwable $e ) {
						continue; // A failed lookup must not blank unrelated queries; not cached, so a later call retries.
					}
				}
				if ( $this->owned[ $id ] ) {
					return true;
				}
			}
			return false;
		};
		$meta = is_array( $vars['meta_query'] ?? null ) ? $vars['meta_query'] : array();
		$nf   = array();
		$core = array();
		$bad  = false;
		foreach ( $meta as $k => $clause ) {
			if ( 'relation' === $k ) {
				continue;
			}
			if ( ! $this->mentionsNf( $clause, $owns ) ) {
				$core[ $k ] = $clause;
			} elseif ( self::namesOnly( $clause, $owns ) ) {
				$nf[ $k ] = $clause;
			} else {
				$bad = true; // A group of both.
			}
		}
		$or = 'OR' === strtoupper( (string) ( $meta['relation'] ?? 'AND' ) );
		if ( $or && array() !== $nf && array() !== $core ) {
			$bad = true; // OR between an NF clause and a core clause cannot be split.
		}
		$key         = $vars['meta_key'] ?? '';
		$nfields_key = $owns( $key );
		$nfields_arg = isset( $vars['nfields'] ) && is_array( $vars['nfields'] ) && array() !== $vars['nfields'];
		$orderby     = $vars['orderby'] ?? '';
		if ( array() === $nf && ! $nfields_key && ! $nfields_arg && ! $bad ) {
			return null;
		}
		$ordered = $nfields_arg && isset( $vars['nfields']['orderby'] );
		$by_meta = self::metaSorts( $orderby );
		if ( ! $ordered && array() !== $by_meta ) {
			if ( $nfields_key || ( '' === $key && array() === $core && array() !== $nf ) ) {
				$ordered = true;
			} elseif ( ( '' === $key && array() !== $nf ) || array() !== array_intersect( $by_meta, array_map( 'strval', array_keys( $nf ) ) ) ) {
				$bad = true; // Sorted by a clause of one side while the other has clauses too.
			}
		}
		$args       = null;
		$value_used = false;
		foreach ( array( 'meta_value', 'meta_value_num', 'meta_compare', 'meta_type' ) as $name ) {
			if ( isset( $vars[ $name ] ) && '' !== $vars[ $name ] ) {
				$value_used = true;
			}
		}
		if ( ! $bad && ! ( $nfields_key && $value_used ) ) {
			$args = array(
				'post_type'   => $type,
				'post_status' => 'publish',
				'nopaging'    => true,
				'meta_query'  => ( $or ? array( 'relation' => 'OR' ) : array() ) + $nf,
			);
			if ( $nfields_key ) {
				$args['meta_key'] = $key;
			}
			if ( $nfields_arg ) {
				$args['nfields'] = $vars['nfields'];
			}
			if ( $ordered && ! ( $nfields_arg && isset( $vars['nfields']['orderby'] ) ) ) {
				$args['orderby'] = $orderby;
				$args['order']   = $vars['order'] ?? 'DESC';
			}
		}
		$rest = $core;
		if ( count( $core ) > 1 && isset( $meta['relation'] ) ) {
			$rest['relation'] = $meta['relation'];
		}
		return array(
			'args'       => $args,
			'meta_query' => $rest,
			'strip_key'  => $nfields_key,
			'ordered'    => $ordered,
		);
	}

	/**
	 * Names in `orderby` that can only be a meta sort: `meta_value`, `meta_value_num`, a meta key or a clause name.
	 *
	 * @param mixed $orderby The argument.
	 * @return string[]
	 */
	private static function metaSorts( mixed $orderby ): array {
		$names = is_array( $orderby ) ? array_map( 'strval', array_keys( $orderby ) ) : ( is_string( $orderby ) ? (array) preg_split( '/\s+/', trim( $orderby ) ) : array() );
		return array_values(
			array_filter(
				$names,
				static fn( $n ): bool => '' !== $n && 1 !== preg_match( '/^(ID|(post_)?(author|date|modified|name|parent|title|type)|comment_count|menu_order|none|relevance|rand(\(.*)?|post(_name|_parent)?__in)$/i', (string) $n )
			)
		);
	}

	/**
	 * Whether every clause of a meta_query part is on an NF field.
	 *
	 * @param mixed    $part Part.
	 * @param callable $owns Key test.
	 * @return bool
	 */
	private static function namesOnly( mixed $part, callable $owns ): bool {
		if ( ! is_array( $part ) ) {
			return false;
		}
		if ( isset( $part['key'] ) || isset( $part['value'] ) ) {
			return $owns( $part['key'] ?? null );
		}
		foreach ( $part as $k => $child ) {
			if ( 'relation' !== $k && ! self::namesOnly( $child, $owns ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a nested meta_query part names an NF field.
	 *
	 * @param mixed    $part Part.
	 * @param callable $owns Key test.
	 * @return bool
	 */
	private function mentionsNf( mixed $part, callable $owns ): bool {
		if ( ! is_array( $part ) ) {
			return false;
		}
		if ( isset( $part['key'] ) && $owns( $part['key'] ) ) {
			return true;
		}
		foreach ( $part as $child ) {
			if ( is_array( $child ) && $this->mentionsNf( $child, $owns ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove the NF part from the query so core never sees it.
	 *
	 * @param \WP_Query                                                                                $query Query.
	 * @param array{args:array<string,mixed>|null,meta_query:array<mixed>,strip_key:bool,ordered:bool} $split Split.
	 * @return void
	 */
	private function strip( \WP_Query $query, array $split ): void {
		$query->set( 'meta_query', $split['meta_query'] );
		if ( $split['strip_key'] ) {
			$query->set( 'meta_key', '' );
			$query->set( 'meta_value', '' );
			$query->set( 'meta_value_num', '' );
			$query->set( 'meta_compare', '' );
			$query->set( 'meta_type', '' );
		}
		$query->set( 'nfields', null );
	}

	/**
	 * No rows, logged. Core must not fall back to `wp_postmeta` for an NF field.
	 *
	 * @param \WP_Query $query  Query.
	 * @param string    $reason Reason.
	 * @return void
	 */
	private function failClosed( \WP_Query $query, string $reason ): void {
		$query->set( 'post__in', array( 0 ) );
		$query->set( 'nfields_mode', 'hybrid-failed' );
		/**
		 * Fires when a hybrid query returned no rows because NF could not answer it.
		 *
		 * @param string    $reason Reason.
		 * @param \WP_Query $query  Query.
		 */
		do_action( 'nfields/hybrid/failed', $reason, $query ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			_doing_it_wrong( __CLASS__, esc_html( 'NF could not answer a query on its fields (' . $reason . '); it returned no rows.' ), '1.0.0' );
		}
	}
}

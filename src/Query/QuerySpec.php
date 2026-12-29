<?php
/**
 * Immutable description of a query, input of the compiler (WP 3.1a).
 *
 * @package NF
 */

declare(strict_types=1);

namespace NFields\Query;

use NFields\Storage\ObjectType;
use NFields\Storage\Status;

defined( 'ABSPATH' ) || exit;

/**
 * What the builder (WP 3.2) and the WP_Query translation (WP 3.3) both produce.
 */
final class QuerySpec {

	/**
	 * Constructor.
	 *
	 * @param ObjectType                          $type       Object type.
	 * @param string                              $subtype    Post type, taxonomy or ''.
	 * @param Status[]                            $statuses   Allowed statuses; empty means publish.
	 * @param Condition[]                         $conditions ANDed conditions.
	 * @param array<int,array{0:string,1:string}> $orders     [ field, 'ASC'|'DESC' ] in priority order; empty means date DESC.
	 * @param int                                 $limit      Page size; 0 means no limit.
	 * @param int                                 $offset     Rows to skip.
	 * @param MaskCondition[]                     $masks      ANDed any / all / none conditions on multi-valued fields.
	 * @param RowCondition[]                      $rows       ANDed same-row conditions on Series.
	 * @param array<int,int|string|null>|null     $after      Cursor values, one per sort column plus the id tie-break; null for none.
	 * @param ConditionGroup[]                    $groups     ANDed groups of conditions.
	 * @param string[]                            $within     SELECTs whose IDs limit the matches (MySQL only).
	 */
	public function __construct(
		public readonly ObjectType $type,
		public readonly string $subtype,
		public readonly array $statuses = array(),
		public readonly array $conditions = array(),
		public readonly array $orders = array(),
		public readonly int $limit = 0,
		public readonly int $offset = 0,
		public readonly array $masks = array(),
		public readonly array $rows = array(),
		public readonly ?array $after = null,
		public readonly array $groups = array(),
		public readonly array $within = array()
	) {}
}

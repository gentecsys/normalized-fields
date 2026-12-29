---
title: Query builder
description: Filter, sort, count and page through content by field values with nfields_query().
sidebar:
  order: 3
---

`nfields_query()` reads NF's indexed tables directly. The [Query Builder](/query-builder/) page lists every method; here are the common jobs.

## Filter and sort

```php
<?php
$events = nfields_query( 'event' )
	->where( 'price', '<=', 20 )
	->orderBy( 'start_date' )
	->limit( 10 )
	->posts();
```

```text title="Result"
Street Food Fair, Gallery Opening
```

`ids()` returns the IDs, `count()` the number of matches (2 here), and `toSql()` shows the statement:

```sql
SELECT `object_id` FROM wp_nfields_pivot FORCE INDEX (`t1`)
WHERE `pivot_id` = 1 AND `status` IN (1) AND `n1` <= '20'
ORDER BY `t1` ASC, `object_id` ASC LIMIT 10 OFFSET 0
```

One table, one index, no joins.

## A date range

```php
<?php
nfields_query( 'event' )
	->whereBetween( 'start_date', [ '2027-01-01', '2027-02-28' ] )
	->orderBy( 'start_date' )
	->posts(); // Jazz Night, Street Food Fair
```

Both ends are included. Dates must be absolute; for "from today" pass `wp_date( 'Y-m-d' )`.

## Checkboxes and multi-selects

```php
<?php
nfields_query( 'event' )->whereAny( 'category', [ 'food', 'art' ] )->posts();   // Gallery Opening, Street Food Fair
nfields_query( 'event' )->whereAll( 'category', [ 'food', 'music' ] )->posts(); // Street Food Fair
nfields_query( 'event' )->whereNone( 'category', [ 'music' ] )->posts();        // Gallery Opening
```

## Related posts

```php
<?php
nfields_query( 'event' )->whereRelated( 'artists', $artist_id )->orderBy( 'start_date' )->posts();
// For Ana Reed: Jazz Night, Gallery Opening
```

## Conditions on the same Series row

Events with a session on the **main stage** from **February** on. Both must be true of one and the same session:

```php
<?php
nfields_query( 'event' )
	->whereRow( 'sessions', fn( $row ) => $row
		->where( 'room', 'Main stage' )
		->where( 'date', '>=', '2027-02-01' ) )
	->posts(); // Gallery Opening
```

Jazz Night has a main stage session, but in January. Row conditions work on number, date, true/false, select, radio, post object, user and image sub-fields. In one Series, the first 2 number, 4 date, 4 select or radio, and 4 other sub-fields of these types can be used.

## Facets

```php
<?php
nfields_query( 'event' )->facets( [ 'category' ] );
// [ 'category' => [ [ 'value' => 'music', 'count' => 2 ], [ 'value' => 'art', 'count' => 1 ], [ 'value' => 'food', 'count' => 1 ] ] ]
```

## Values without posts

For exports, charts and feeds, read the columns and skip loading posts:

```php
<?php
foreach ( nfields_query( 'event' )->orderBy( 'start_date' )->values( [ 'start_date', 'price' ] ) as $row ) {
	printf( "%d;%s;%s\n", $row['id'], $row['start_date'], $row['price'] );
}
```

## Pages, "load more" and long lists

```php title="Numbered pages, with the theme's own loop"
<?php
$query = nfields_query( 'event' )
	->orderBy( 'start_date' )
	->paginate( 2, max( 1, get_query_var( 'paged' ) ) )
	->wp_query();

while ( $query->have_posts() ) {
	$query->the_post();
	the_title( '<h2>', '</h2>' );
}
echo paginate_links( [ 'total' => $query->max_num_pages ] );
wp_reset_postdata();
```

A cursor continues after the last row, and is as fast on page 5,000 as on page 1:

```php title="Load more"
<?php
$page = nfields_query( 'event' )->orderBy( 'start_date' )->limit( 2 );
$ids  = $page->ids();
$next = $page->cursor( end( $ids ) );

nfields_query( 'event' )->orderBy( 'start_date' )->limit( 2 )->after( $next )->posts(); // Gallery Opening
```

```php title="Work through everything in batches"
<?php
nfields_query( 'event' )->chunk( 500, function ( $posts ) {
	foreach ( $posts as $post ) {
		update_field( 'is_featured', 0, $post->ID );
	}
} );
```

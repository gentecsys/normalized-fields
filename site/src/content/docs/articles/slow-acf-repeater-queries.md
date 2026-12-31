---
title: Why ACF repeater queries are slow, and how to fix them
description: A test with 100,000 events and 6.6 million postmeta rows. The usual repeater query takes over 4 seconds and returns wrong posts. Two fixes bring it down to milliseconds.
sidebar:
  label: Slow ACF repeater queries
head:
  - tag: meta
    attrs: { name: author, content: Evgeni Dimitrov }
  - tag: meta
    attrs: { property: 'article:published_time', content: '2026-12-31' }
---

*By Evgeni Dimitrov, 31 December 2026*

You have events, and each event has a repeater with its sessions: a date, a start time and a room. Someone asks for a page with **every event that has a session on 3 November after 18:00**.

With Advanced Custom Fields the usual answer is a `meta_query` with a wildcard. I tested it on 100,000 events. It took more than 4 seconds, and more than half of the events it found were wrong.

You can fix both, and the first fix needs no new plugin.

## How ACF stores a repeater

Every sub-field of every row is a row of its own in `wp_postmeta`, and the row number is part of the key:

| meta_key | meta_value |
| --- | --- |
| `sessions` | `2` |
| `sessions_0_date` | `20261103` |
| `sessions_0_time` | `10:00:00` |
| `sessions_1_date` | `20261120` |
| `sessions_1_time` | `19:30:00` |

Each of them has a second row, such as `_sessions_0_date`, that names the field. In my test an event has five sessions and 17 other fields. That makes 66 rows for each event, and 6.6 million in total.

This works well for what ACF does most: loading one post. WordPress reads all the meta of a post in one query, by post ID. The trouble starts when you ask the opposite question: not "what are the values of this post" but "which posts have this value".

## The usual query

You don't know on which row the date is, so the key needs a wildcard. `WP_Query` has no direct way to write this one, so the common solution puts a `$` in the key and swaps it in a filter:

```php
add_filter( 'posts_where', function ( $where ) {
	return str_replace( "meta_key = 'sessions_$", "meta_key LIKE 'sessions_%", $where );
} );

$events = new WP_Query( [
	'post_type'  => 'event',
	'meta_query' => [
		[ 'key' => 'sessions_$_date', 'value' => '20261103' ],
		[ 'key' => 'sessions_$_time', 'value' => '18:00:00', 'compare' => '>=' ],
	],
] );
```

### It returns the wrong events

Look at the table above. That event has a session on 3 November at 10:00, and another on 20 November at 19:30. It has nothing on the evening of 3 November, but the query returns it.

The two conditions don't know about each other. One asks for a row with the right date, the other for *any* row with a late start. In my test the query finds 1,181 events. Only 475 of them have a session that evening.

You won't notice this with ten test events. It is worth checking on your own site, even if the page is fast.

### It reads the whole table

WordPress has an index on `meta_key`, but none on `meta_value`, which is a `LONGTEXT`. So the database can't look up "20261103". And because the row number is in the middle of the key, a wildcard can only use the part before it. Everything that starts with `sessions` stays in the race, which is 1.6 million rows here.

MariaDB read 6.9 million rows to show 20 events.

## An index alone doesn't help

The usual advice is to add an index on the key and the value together. I added two, similar to what performance plugins create. It made no real difference: the same query took 4 to 6 seconds without them, and 5 to 7 seconds with them.

The index is fine. The wildcard is the problem, because the value comes *after* the key in the index, and the key isn't known.

## Fix 1: name the keys

If no event has more than, say, five sessions, you do know the keys. There are five of them. List them, and take the time from the same row as the date:

```php
function events_on_evening( string $date, string $from, int $max_rows = 5 ): array {
	global $wpdb;

	$keys = [];
	for ( $i = 0; $i < $max_rows; $i++ ) {
		$keys[] = "sessions_{$i}_date";
	}
	$in = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );

	return $wpdb->get_col( $wpdb->prepare(
		"SELECT p.ID
		FROM {$wpdb->posts} p
		JOIN {$wpdb->postmeta} d ON d.post_id = p.ID
		JOIN {$wpdb->postmeta} t ON t.post_id = p.ID
			AND t.meta_key = REPLACE( d.meta_key, '_date', '_time' )
		WHERE p.post_type = 'event' AND p.post_status = 'publish'
			AND d.meta_key IN ( {$in} ) AND d.meta_value = %s
			AND t.meta_value >= %s
		GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20",
		[ ...$keys, $date, $from ]
	) );
}

$ids = events_on_evening( '20261103', '18:00:00' );
```

This returns the right events, but without an index it is as slow as before. With this one it takes about **5 ms**:

```sql
ALTER TABLE wp_postmeta
	ADD KEY key_value (meta_key(100), meta_value(32), post_id),
	ADD KEY post_key (post_id, meta_key(100), meta_id);
```

Before you use it:

- **Set the maximum in the field too.** ACF has a "Maximum Rows" setting for repeaters. Without it, the event with a sixth session goes missing and nobody sees an error.
- **Try the indexes on a copy first.** They add 276 MB and 224 MB to my 6.6 million rows, and every save has to update them.
- **It suits exact values and ranges of text that sorts well**, such as `20261103`. Numbers are stored as text, so `9` comes after `10`.

For one slow page on a site you already have, I would do this and stop here.

## Fix 2: one row for each session

If you filter sessions in several ways, the clean solution is a table in which a session is one row, with real column types:

```sql
CREATE TABLE wp_event_sessions (
	post_id bigint unsigned NOT NULL,
	row_no smallint unsigned NOT NULL,
	starts_at datetime NOT NULL,
	room varchar(50) NOT NULL,
	PRIMARY KEY (post_id, row_no),
	KEY starts_at (starts_at, post_id)
);
```

ACF stays the editor. After every save you copy the rows:

```php
add_action( 'acf/save_post', function ( $post_id ) {
	global $wpdb;
	if ( 'event' !== get_post_type( $post_id ) ) {
		return;
	}
	$table = $wpdb->prefix . 'event_sessions';
	$wpdb->delete( $table, [ 'post_id' => $post_id ] );

	$count = (int) get_post_meta( $post_id, 'sessions', true );
	for ( $i = 0; $i < $count; $i++ ) {
		$date = DateTime::createFromFormat(
			'Ymd H:i:s',
			get_post_meta( $post_id, "sessions_{$i}_date", true ) . ' ' . get_post_meta( $post_id, "sessions_{$i}_time", true )
		);
		if ( $date ) {
			$wpdb->insert( $table, [
				'post_id'   => $post_id,
				'row_no'    => $i,
				'starts_at' => $date->format( 'Y-m-d H:i:s' ),
				'room'      => get_post_meta( $post_id, "sessions_{$i}_room", true ),
			] );
		}
	}
}, 20 );
```

Now the question is one condition on one column:

```sql
SELECT p.ID
FROM wp_posts p
JOIN wp_event_sessions s ON s.post_id = p.ID
WHERE p.post_type = 'event' AND p.post_status = 'publish'
	AND s.starts_at >= '2026-11-03 18:00:00' AND s.starts_at < '2026-11-04'
GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;
```

It takes **less than a millisecond**, the date and time can't come from different sessions, and there is no maximum number of rows.

The price is that you own the copy. Fill the table once for the events you already have. Delete the rows when an event is deleted. And remember that an import that calls `update_field()` doesn't fire `acf/save_post`.

## All results

| Query | WordPress's own indexes | With the two extra indexes | Events found |
| --- | ---: | ---: | ---: |
| `meta_query` with a wildcard | 4 to 6 s | 5 to 7 s | 1,181 (706 wrong) |
| Fix 1: named keys, same row | 4 to 7 s | 5 to 6 ms | 475 |
| Fix 2: a table of its own | under 1 ms | under 1 ms | 475 |

MariaDB 10.11 in Docker on an M2 Pro laptop, all data in memory, medians of two separate test runs. A small server is slower, and so is a database that doesn't fit in memory. Only the queries are measured, not the whole page.

The test is [a few SQL files](https://github.com/gentecsys/normalized-fields/tree/main/site/article-tests/repeater-sql) that need nothing but Docker. Run it, and [tell me](https://github.com/gentecsys/normalized-fields/discussions) if you find a faster way.

## When you don't need any of this

- **You only show the repeater on the event's own page.** `have_rows()` reads one post, and that is fast.
- **You have a few hundred events.** The query may be fast enough, but the wrong results are still there. Use the query from fix 1.
- **You can store the value once.** If you only ever need the *first* session, save its date in a normal field of the event and query that.

## If you'd rather not maintain the table

I make [Normalized Fields](/), a free plugin built on the idea of fix 2. It keeps field values in typed, indexed tables and answers `get_field()`, `have_rows()` and `WP_Query` from them, so your templates stay as they are. You can filter repeater rows by their dates, numbers and choices, always on the same row. It looks like this, here with the date and time in one `starts_at` field:

```php
$events = nfields_query( 'event' )
	->whereRow( 'sessions', fn( $row ) => $row
		->where( 'starts_at', '>=', '2026-11-03 18:00' )
		->where( 'starts_at', '<', '2026-11-04' ) )
	->orderBy( 'date', 'DESC' )
	->limit( 20 )
	->posts();
```

It isn't for every site. Flexible content fields are not supported, it needs WordPress 7.0 and PHP 8.2, and reading a single post is no faster than with ACF. If your site filters and sorts by fields a lot, [see how a move from ACF works](/migrating-from-acf/) or look at [the benchmarks](/performance-and-benchmarks/).

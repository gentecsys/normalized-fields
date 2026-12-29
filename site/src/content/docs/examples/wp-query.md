---
title: WP_Query and Timber
description: Speed up existing WP_Query calls and use field conditions that core cannot express.
sidebar:
  order: 4
---

## Existing queries

Meta queries on NF fields are answered from the indexed tables. The code doesn't change:

```php
<?php
$featured = new WP_Query( [
	'post_type'  => 'event',
	'meta_key'   => 'start_date',
	'orderby'    => 'meta_value',
	'order'      => 'ASC',
	'meta_query' => [ [ 'key' => 'is_featured', 'value' => 1 ] ],
] ); // Jazz Night, Gallery Opening

$mid_price = new WP_Query( [
	'post_type'  => 'event',
	'orderby'    => 'title',
	'order'      => 'ASC',
	'meta_query' => [ [ 'key' => 'price', 'value' => [ 10, 30 ], 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ] ],
] ); // Gallery Opening, Jazz Night
```

The usual ACF pattern for relationships works too:

```php
<?php
new WP_Query( [
	'post_type'  => 'event',
	'meta_query' => [ [ 'key' => 'artists', 'value' => '"' . $artist_id . '"', 'compare' => 'LIKE' ] ],
] );
```

## The `nfields` argument

For what a meta query can't express: conditions on one Series row (`row`), related posts (`related`), sorting by several fields (`orderby`) and capped counts (`count`):

```php
<?php
$query = new WP_Query( [
	'post_type' => 'event',
	'nfields'        => [
		'row'     => [ 'sessions' => [ [ 'date', 'between', [ '2027-01-16', '2027-02-10' ] ] ] ],
		'orderby' => [ 'start_date' => 'DESC' ],
	],
	'nfields_with'   => [ 'artists.city' ],
] ); // Street Food Fair, Jazz Night
```

It combines with search, taxonomies and authors as usual. See [WP_Query and Timber](/wp-query-and-timber/) for all keys.

## An archive with filters from the URL

```php title="functions.php"
<?php
add_action( 'pre_get_posts', function ( WP_Query $query ) {
	if ( is_admin() || ! $query->is_main_query() || ! $query->is_post_type_archive( 'event' ) ) {
		return;
	}
	if ( isset( $_GET['max_price'] ) && is_numeric( $_GET['max_price'] ) ) {
		$query->set( 'meta_query', [ [ 'key' => 'price', 'value' => (float) $_GET['max_price'], 'compare' => '<=', 'type' => 'NUMERIC' ] ] );
	}
	$query->set( 'nfields', [ 'orderby' => [ 'start_date' => 'ASC' ] ] );
	$query->set( 'nfields_with', [ 'artists' ] );
} );
```

## Timber

```php title="archive-event.php"
<?php
$context           = Timber::context();
$context['events'] = Timber::get_posts( nfields_query( 'event' )->orderBy( 'start_date' )->paginate( 12 )->wp_query() );
Timber::render( 'archive-event.twig', $context );
```

```twig title="archive-event.twig"
{% for event in events %}
	<h2>{{ event.title }}</h2>
	<p>{{ event.meta('start_date') }}</p>
{% endfor %}
```

---
title: Templates
description: Read, loop and write field values in theme code with the ACF functions.
sidebar:
  order: 2
---

Theme code written for ACF stays as it is. These functions work the same with ACF active or gone.

## Read values

```php
<?php
get_field( 'start_date', $post_id );        // "15 Jan 2027", in the field's return format
get_field( 'start_date', $post_id, false ); // "20270115", as stored by ACF
get_field( 'price', $post_id );             // "25"
get_field( 'category', $post_id );          // [ 'music' ]
get_post_meta( $post_id, 'price', true );   // "25": the core meta API works too
```

## Loop over a Series

```php title="single-event.php"
<?php if ( have_rows( 'sessions' ) ) : ?>
	<ol>
		<?php while ( have_rows( 'sessions' ) ) : the_row(); ?>
			<li><?php echo esc_html( get_sub_field( 'date' ) . ', ' . get_sub_field( 'room' ) ); ?></li>
		<?php endwhile; ?>
	</ol>
<?php endif; ?>
```

```text title="Output"
1. 15 Jan, Main stage
2. 16 Jan, Cellar
```

`get_field( 'sessions' )` returns the same rows as an array.

## Show related posts

The artists of all listed events load together, so the loop doesn't run a query per event:

```php title="archive-event.php"
<?php
$events = get_posts( [
	'post_type' => 'event',
	'nfields_with'   => [ 'artists.city' ],
] );

foreach ( $events as $event ) {
	foreach ( get_field( 'artists', $event->ID ) ?: [] as $artist ) {
		printf( '<p>%s: %s, %s</p>', esc_html( $event->post_title ), esc_html( $artist->post_title ), esc_html( get_field( 'city', $artist->ID ) ) );
	}
}
```

For posts you already have, call `nfields_with( $post_ids, [ 'artists.city' ] )` before the loop.

## Write values

```php
<?php
update_field( 'price', 30, $post_id );

add_row( 'sessions', [ 'date' => '20270117', 'room' => 'Yard' ], $post_id ); // 3, the new number of rows
update_sub_field( [ 'sessions', 3, 'room' ], 'Cellar', $post_id );
delete_row( 'sessions', 3, $post_id );
```

To save many fields of one object, write them together:

```php
<?php
acf_update_values( [
	'field_event_start'    => '20270115',
	'field_event_price'    => 25,
	'field_event_category' => [ 'music' ],
], $post_id );
```

## A front-end form

```php title="page-edit-event.php"
<?php
acf_form_head(); // Before any output.
get_header();
acf_form( [
	'post_id'      => get_queried_object_id(),
	'fields'       => [ 'price', 'category' ],
	'return'       => '%post_url%',
	'submit_value' => 'Save event',
] );
get_footer();
```

The form shows text, number, choice, email, URL, password and true/false fields. Other types, such as dates and Series, are left out. Logged-out visitors can't submit forms unless you turn on guest forms in the settings.

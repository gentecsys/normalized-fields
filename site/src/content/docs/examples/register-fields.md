---
title: Register fields
description: Register a collection with typed fields, a Series and an options page in PHP.
sidebar:
  order: 1
---

You can build collections in the admin under **Normalized Fields**, or register them in code with the functions you know from ACF. The examples on this site use this must-use plugin.

## A collection with a Series

```php title="wp-content/mu-plugins/events.php"
<?php
add_action( 'init', function () {
	register_post_type( 'event', [ 'label' => 'Events', 'public' => true, 'show_in_rest' => true, 'has_archive' => true ] );
	register_post_type( 'artist', [ 'label' => 'Artists', 'public' => true, 'show_in_rest' => true ] );
} );

add_action( 'acf/init', function () {
	acf_add_local_field_group( [
		'key'      => 'group_event',
		'title'    => 'Event details',
		'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'event' ] ] ],
		'fields'   => [
			[
				'key'           => 'field_event_start',
				'name'          => 'start_date',
				'label'         => 'Start date',
				'type'          => 'date_picker',
				'return_format' => 'd M Y',
			],
			[ 'key' => 'field_event_price', 'name' => 'price', 'label' => 'Price', 'type' => 'number' ],
			[ 'key' => 'field_event_featured', 'name' => 'is_featured', 'label' => 'Featured', 'type' => 'true_false' ],
			[
				'key'     => 'field_event_category',
				'name'    => 'category',
				'label'   => 'Category',
				'type'    => 'checkbox',
				'choices' => [ 'music' => 'Music', 'food' => 'Food', 'art' => 'Art' ],
			],
			[
				'key'           => 'field_event_artists',
				'name'          => 'artists',
				'label'         => 'Artists',
				'type'          => 'relationship',
				'post_type'     => [ 'artist' ],
				'return_format' => 'object',
			],
			[
				'key'        => 'field_event_sessions',
				'name'       => 'sessions',
				'label'      => 'Sessions',
				'type'       => 'repeater',
				'sub_fields' => [
					[
						'key'           => 'field_session_date',
						'name'          => 'date',
						'label'         => 'Date',
						'type'          => 'date_picker',
						'return_format' => 'j M',
					],
					[
						'key'     => 'field_session_room',
						'name'    => 'room',
						'label'   => 'Room',
						'type'    => 'select',
						'choices' => [ 'Main stage' => 'Main stage', 'Cellar' => 'Cellar', 'Yard' => 'Yard' ],
					],
				],
			],
		],
	] );

	acf_add_local_field_group( [
		'key'      => 'group_artist',
		'title'    => 'Artist',
		'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'artist' ] ] ],
		'fields'   => [ [ 'key' => 'field_artist_city', 'name' => 'city', 'label' => 'City', 'type' => 'text' ] ],
	] );
} );
```

:::note[After registering or changing fields]
Open any admin page once as an administrator, or run any WP-CLI command. NF then gives the new fields their indexed columns and fills them in a background job. Until that job has run, sorting by a new field and conditions on Series rows are refused. To run it at once:

```bash
wp cron event run --due-now
```
:::

## Show a field in REST

Fields are private in REST until you say otherwise. `show_in_rest` shows a field, `rest_filterable` also lets visitors filter by it:

```php
<?php
acf_add_local_field( [
	'key'          => 'field_event_seats',
	'parent'       => 'group_event',
	'name'         => 'seats',
	'label'        => 'Seats',
	'type'         => 'number',
	'show_in_rest' => 1,
	'nfields'           => [ 'rest_filterable' => 1 ],
] );
```

## An options page

```php
<?php
add_action( 'acf/init', function () {
	acf_add_options_page( [ 'page_title' => 'Site settings', 'menu_slug' => 'site-settings' ] );
	acf_add_local_field_group( [
		'key'      => 'group_site',
		'title'    => 'Site',
		'location' => [ [ [ 'param' => 'options_page', 'operator' => '==', 'value' => 'site-settings' ] ] ],
		'fields'   => [ [ 'key' => 'field_site_phone', 'name' => 'phone', 'label' => 'Phone', 'type' => 'text' ] ],
	] );
} );
```

```php
<?php
echo esc_html( get_field( 'phone', 'option' ) );
```

```text title="Output"
555 0100
```

---
title: Sort a Series
description: Keep Series rows in order by a sub-field, a linked post's date or your own rule.
sidebar:
  order: 5
---

## On every save

Add `nfields_sort` to the Series, in code or in the collection editor. ACF ignores the key:

```php
<?php
acf_add_local_field( [
	'key'        => 'field_event_schedule',
	'parent'     => 'group_event',
	'name'       => 'schedule',
	'label'      => 'Schedule',
	'type'       => 'repeater',
	'nfields_sort'    => [ 'mode' => 'on_save', 'by' => 'sub_field:date', 'order' => 'asc' ],
	'sub_fields' => [
		[ 'key' => 'field_schedule_date', 'name' => 'date', 'label' => 'Date', 'type' => 'date_picker' ],
		[ 'key' => 'field_schedule_title', 'name' => 'title', 'label' => 'Title', 'type' => 'text' ],
	],
] );
```

`on_read` sorts when the rows are loaded and leaves the stored order alone.

## Your own order

```php
<?php
add_action( 'nfields_loaded', function () {
	nfields_register_row_sorter( 'room_name', [
		'label'   => 'Room',
		'compare' => fn( array $a, array $b ): int => strnatcasecmp( $a['room'] ?? '', $b['room'] ?? '' ),
	] );
} );
```

Then use `'by' => 'callback:room_name'`. For Jazz Night the rows become:

```text title="Result"
Cellar, Main stage
```

## By the date of a linked post

`'by' => 'post_date:speaker'` sorts by the publish date of the post in the `speaker` sub-field.

[Repeater Sorting](/repeater-sorting/) covers languages, empty values and equal rows.

---
title: Hooks
description: React to changed values, log problems and adjust limits.
sidebar:
  order: 7
---

ACF's own hooks, such as `acf/save_post` and `acf/load_value`, run as before. NF adds its own.

## Clear a cache when values change

Runs once per changed object, at the end of the request:

```php
<?php
add_action( 'nfields/cache/changed', function ( string $type, int $id ) {
	if ( 'post' === $type ) {
		delete_transient( 'event_teaser_' . $id );
	}
}, 10, 2 );

add_action( 'nfields/cache/reset', 'wp_cache_flush' ); // Many objects changed at once.
```

NF already tells WordPress about the change, so page cache plugins that listen to core need nothing.

## Hear about failed jobs

```php
<?php
add_action( 'nfields/jobs/failed', function ( string $job_id, string $error ) {
	wp_mail( get_option( 'admin_email' ), 'NF job failed', "{$job_id}: {$error}" );
}, 10, 2 );
```

## Validate a value

```php
<?php
add_filter( 'acf/validate_value/name=price', function ( $valid, $value ) {
	return true === $valid && is_numeric( $value ) && $value < 0 ? 'The price can\'t be negative.' : $valid;
}, 10, 2 );
```

## Adjust REST limits

```php
<?php
add_filter( 'nfields/rest/max_per_page', fn() => 50 );
add_filter( 'nfields/rest/max_conditions', fn() => 4 );
```

## Shorter background jobs

For a host that stops requests after 20 seconds:

```php
<?php
add_filter( 'nfields/jobs/budget', fn() => 8 );
```

All hooks: [Hooks Reference](/hooks-reference/).

# Caching

## Persistent object cache

With a persistent object cache (Redis or Memcached), Normalized Fields keeps the stored values of posts and its list of fields there, so a page that was read before needs no query for them. Without one nothing changes: values are read from the database once per request.

- The database is always the source. Entries expire after an hour, and emptying the object cache loses nothing.
- A save through WordPress, ACF functions, REST or WP-CLI drops the entry of the object it changed. Saves compare with the database, never with a cached value.
- Changing a field's type, moving to another database and upgrading the storage drop every entry.

After changing NF's tables with your own SQL, clean the object (`clean_post_cache( $id )`) or flush the object cache.

To turn it off:

```php
add_filter( 'nfields/cache/values', '__return_false' );
```

## Page caches and other plugins

When field values change, NF tells WordPress once per object, at the end of the request, with core's own functions: `clean_post_cache()`, `clean_term_cache()`, `clean_user_cache()` or `clean_comment_cache()`. Plugins that listen to those actions, as page caches do, see a field change like any other change to the object. It works in the other direction too: when another plugin cleans an object with these functions, NF drops what it cached of it.

NF also fires two actions of its own:

```php
// Once per object whose field values changed. $type is post, term, user, comment or option ($id is 0).
add_action( 'nfields/cache/changed', function ( $type, $id ) {
	if ( 'option' === $type ) {
		// An options page was saved: WordPress has no signal for that, so empty the page cache here.
	}
}, 10, 2 );

// Values of many objects changed at once.
add_action( 'nfields/cache/reset', function () {
	// Empty the page cache.
} );
```

Copying existing ACF values into NF doesn't announce anything: the site shows the same values before and after.

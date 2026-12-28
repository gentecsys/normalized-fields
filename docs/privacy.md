# Personal data

Normalized Fields takes part in WordPress's personal data tools (Tools > Export Personal Data and Erase Personal Data) while it runs without ACF.

- **Export:** the values of the fields on the person's user account and on their comments, found by email address. Password fields are never exported. Fields on posts, terms and options pages are not included.
- **Erase:** values are kept by default, and the tool names the fields that were kept. Choose the fields to erase with a filter:

```php
add_filter( 'nf/privacy/erase_field', function ( $erase, $field, $type, $id ) {
	return in_array( $field['name'], array( 'phone', 'city' ), true ) ? true : $erase;
}, 10, 4 );
```

`$type` is `user` or `comment`, `$id` the user or comment ID.

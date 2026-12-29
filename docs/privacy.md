# Personal data

Normalized Fields takes part in WordPress's personal data tools (Tools > Export Personal Data and Erase Personal Data) while it runs without ACF.

- **Export:** the values of the fields on the person's user account and on their comments, found by email address. Password fields are never exported.
- **Erase:** the same values are deleted, password fields included, together with older copies in the meta backup. This cannot be undone.

Fields on posts, terms and options pages are not included. On a multisite network the tools cover the site they run on.

To keep a field, for example because the law asks you to, return `false` from this filter. The tool then names the field as kept:

```php
add_filter( 'nfields/privacy/erase_field', function ( $erase, $field, $type, $id ) {
	return in_array( $field['name'], array( 'vat_number' ), true ) ? false : $erase;
}, 10, 4 );
```

`$type` is `user` or `comment`, `$id` the user or comment ID.

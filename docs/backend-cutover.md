# Moving NF data between MySQL and PostgreSQL

Only the NF tables move. WordPress core tables stay in MySQL. The old database is not touched by the copy, so it is the rollback.

## Move to PostgreSQL

The `NFIELDS_PGSQL_*` constants are the switch: once they are defined, NF reads and writes PostgreSQL, so the site must not serve visitors between defining them and the end of the copy.

1. Back up the site database and create the empty PostgreSQL database.
2. Pause writes: `wp maintenance-mode activate`. WordPress ends maintenance mode by itself ten minutes after it began; for a longer copy, run `wp maintenance-mode activate --force` again before then, or stop traffic at the web server and define `NFIELDS_WRITES_PAUSED` as `true` in `wp-config.php`. The constant only tells the copy that writes are stopped; it does not stop them. The copy checks the pause before every batch and stops if it has ended. The copy refuses to start otherwise.
3. Make sure nothing is queued: `wp nfields outbox status` shows no entries. The copy refuses to start while the outbox holds writes.
4. Define the `NFIELDS_PGSQL_*` constants in `wp-config.php` and run `wp nfields upgrade` so PostgreSQL gets the NF tables. While writes are paused the upgrade only creates the tables: the follow-up syncs (field registrations, pivot slots) wait for the first admin or WP-CLI request after writes resume, so the copy target stays empty.

   The settings can also come from the environment, so a secret manager can supply them: each `NFIELDS_PGSQL_*` name is read as a constant first, then as an environment variable of the same name. `NFIELDS_PGSQL_URL` holds the whole connection in one string, `postgresql://user:password@host:5432/dbname?sslmode=verify-full` (percent-encode `@`, `/`, `#` and `?` in the password); any single `NFIELDS_PGSQL_*` setting wins over its part of the URL, so the password can come from its own secret. Under PHP-FPM, environment variables reach PHP only when the pool passes them (`env[NFIELDS_PGSQL_URL] = $NFIELDS_PGSQL_URL`, or `clear_env = no`); without that NF sees no settings and stays on MySQL. With `sslmode=verify-ca` or `verify-full` and no `NFIELDS_PGSQL_SSLROOTCERT`, NF passes `sslrootcert=system` on libpq 16 or newer, else the first readable operating system CA bundle (for example `/etc/ssl/certs/ca-certificates.crt` on Debian, `/etc/ssl/cert.pem` on macOS); the Backend screen shows which. Set `NFIELDS_PGSQL_SSLROOTCERT` to your own bundle for Amazon RDS or a private CA. Check with `wp eval 'var_dump( getenv( "NFIELDS_PGSQL_URL" ) !== false );'` from the same PHP the site runs.
5. Copy and verify: `wp nfields backend copy`. The target must be empty. It exits with an error on any mismatch and prints the first ones. Repeat per site with `--url` on a network.
6. Resume writes: `wp maintenance-mode deactivate` and remove `NFIELDS_WRITES_PAUSED`. Check the front end and `wp nfields outbox status`.

## Roll back

The MySQL NF tables are not changed by the copy; they hold the data as of step 2 until you delete them. Rolling back is: pause writes, remove the `NFIELDS_PGSQL_*` constants, resume. Writes made on PostgreSQL after the cutover are not in MySQL. To keep them, pause writes, empty the MySQL NF tables, run `wp nfields backend copy --direction=to-mysql` (the constants must still be defined), then remove the constants and resume.

## Move back to MySQL

Pause writes, empty the MySQL NF tables, run `wp nfields backend copy --direction=to-mysql` with the constants still defined, then remove the constants and resume.

## What the copy refuses

| Reason | Fix |
| --- | --- |
| Writes are not paused | Maintenance mode, or traffic stopped at the web server plus `NFIELDS_WRITES_PAUSED` |
| Writes stopped being paused during the copy | Pause again, empty the target, run the copy again |
| The outbox holds queued writes | `wp nfields outbox replay` until `wp nfields outbox status` is empty |
| The target already holds rows | Use an empty target |

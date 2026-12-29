# Post types

## JSON sync

When collection JSON sync is on (option `nfields_json_sync` = `1`), the stored post types are also written to `post-types.json` in the collection JSON folder (default `nfields-json` in the active theme, filter `nfields/collections/json_dir`).

- A save or delete rewrites the file. With no stored post type the file is removed.
- An edited file is read back on an administrator's admin request, or with `wp nfields post-types sync`. It is never read on a visitor, REST or cron request.
- When the file and the database both changed since the last sync, nothing is read and the database wins.
- A file with an invalid definition changes nothing; stored post types are never lost to a mistake in the file.
- Turning the sync on does not write the file until the next change or `wp nfields post-types sync`.
- An empty `post_types` list is refused while post types are stored; delete them in the admin instead.
- Changing a `key` in the file is read as removing one post type and adding another. Posts keep the old key; rename a key in the admin so the posts move.
- On a fresh checkout, a file next to a non-empty database that was never synced counts as a conflict; run `wp nfields post-types sync` after deciding which side wins.

## Export and import from the command line

- `wp nfields post-type export [<key>...] [--format=json|php] [--file=<file>] [--text-domain=<domain>] [--function=<name>]` and the same for `wp nfields taxonomy export` write the stored definitions as NF JSON, or as PHP code for a theme.
- `wp nfields post-type import <file> [--on-conflict=skip|replace] [--dry-run]` (and `wp nfields taxonomy import`) validates every item before writing anything. New items are created; items whose key is already stored are skipped unless `--on-conflict=replace`.

# Post types

## JSON sync

When collection JSON sync is on (option `nf_json_sync` = `1`), the stored post types are also written to `post-types.json` in the collection JSON folder (default `nf-json` in the active theme, filter `nf/collections/json_dir`).

- A save or delete rewrites the file. With no stored post type the file is removed.
- An edited file is read back on an administrator's admin request, or with `wp nf post-types sync`. It is never read on a visitor, REST or cron request.
- When the file and the database both changed since the last sync, nothing is read and the database wins.
- A file with an invalid definition changes nothing; stored post types are never lost to a mistake in the file.
- Turning the sync on does not write the file until the next change or `wp nf post-types sync`.

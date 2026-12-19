# Options pages and JSON sync

Options pages added in the admin ("Options pages" screen) are stored in the database (option `nf_options_pages`).

## JSON sync

When collection JSON sync is on (option `nf_json_sync` = `1`), the stored pages are also written to `options-pages.json` in the collection JSON folder (default `nf-json` in the active theme, filter `nf/collections/json_dir`).

- Every save, rename, duplicate, (de)activation or delete rewrites the file. Deleting the last page removes it.
- An edited file is read back on an administrator's admin request. It replaces the stored pages; a page that fails validation is skipped.
- If the database and the file both changed since the last sync, the file is a conflict and is left alone.
- Pages added in code (`acf_add_options_page()`) are never written to the file.

## Renaming a page

Changing a stored page's menu slug points the `options_page` location rules of every stored collection at the new slug. Saved values stay where they were.

## Notes

- Turning the sync on does not write the file until the next page change.
- Editing a slug in the file is a delete plus an add: location rules do not follow it (only a rename in the admin does).
- Only collections held in the database have their rules repointed; collections from Local JSON or code keep theirs.
- A file with any invalid page changes nothing; fix it and reload the admin.

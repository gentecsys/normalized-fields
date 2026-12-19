# Options pages and JSON sync

Options pages added in the admin ("Options pages" screen) are stored in the database (option `nf_options_pages`).

## JSON sync

When collection JSON sync is on (option `nf_json_sync` = `1`), the stored pages are also written to `options-pages.json` in the collection JSON folder (default `nf-json` in the active theme, filter `nf/collections/json_dir`).

- Every save, rename, duplicate, (de)activation or delete rewrites the file. Deleting the last page removes it.
- An edited file is read back on an administrator's admin request. It replaces the stored pages. If one page in it is not valid, nothing is read and the file is left as it is.
- If the database and the file both changed since the last sync, the file is a conflict and is left alone.
- `wp nf options-pages sync` reads an edited file back, or writes the file from the stored pages. Use it once after turning the sync on.
- Pages added in code (`acf_add_options_page()`) are never written to the file.

## Renaming a page

Changing a stored page's menu slug points the `options_page` location rules of every stored collection at the new slug. Collections added in code or kept in other files are not changed; the form names them. Saved values stay where they were.

## Notes

- Turning the sync on does not write the file until the next page change or `wp nf options-pages sync`.
- Changing a slug in the file is a delete plus an add: location rules do not follow it, only a rename in the admin does.
- After an invalid file is corrected, it is read on the next admin page an administrator opens.

## Pages named only by a rule

A page that a collection's Options page rule names, but that nobody has added, is still in the menu with a title made from its slug. The Options pages screen lists it as "Named by a rule" with an "Add as page" action, which stores it with that title and slug so its settings can be edited. A page's parent cannot lead back to the page itself through other pages; the form says so.

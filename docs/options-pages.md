# Options pages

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

## History

Off by default. Turn on "Keep a history of options page changes" under Settings. Each save of an options page then records the user, the time and every changed field with its old and new value (in the `nf_options_history` table). Each page keeps its newest saves (50 unless the setting says otherwise, at most 1000). A page with the history on shows a "History" link under its title; "Restore" puts the values from before one save back through the normal save, so validation and hooks run, and the restore is recorded as a save of its own. Password fields are never recorded. Turning the checkbox off stops recording; "Delete the recorded history" on the Settings screen removes the rows. Only saves made on the options page screen are recorded, not code that calls `update_field()`.

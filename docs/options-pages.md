# Options pages

Options pages added in the admin ("Options pages" screen) are stored in the database (option `nfields_options_pages`).

## JSON sync

When collection JSON sync is on (option `nfields_json_sync` = `1`), the stored pages are also written to `options-pages.json` in the collection JSON folder (default `nfields-json` in the active theme, filter `nfields/collections/json_dir`).

- Every save, rename, duplicate, (de)activation or delete rewrites the file. Deleting the last page removes it.
- An edited file is read back on an administrator's admin request. It replaces the stored pages. If one page in it is not valid, nothing is read and the file is left as it is.
- If the database and the file both changed since the last sync, the file is a conflict and is left alone.
- `wp nfields options-pages sync` reads an edited file back, or writes the file from the stored pages. Use it once after turning the sync on.
- Pages added in code (`acf_add_options_page()`) are never written to the file.

## Renaming a page

Changing a stored page's menu slug points the `options_page` location rules of every stored collection at the new slug. Collections added in code or kept in other files are not changed; the form names them. Saved values stay where they were.

## Notes

- Turning the sync on does not write the file until the next page change or `wp nfields options-pages sync`.
- Changing a slug in the file is a delete plus an add: location rules do not follow it, only a rename in the admin does.
- After an invalid file is corrected, it is read on the next admin page an administrator opens.

## Pages named only by a rule

A page that a collection's Options page rule names, but that nobody has added, is still in the menu with a title made from its slug. The Options pages screen lists it as "Named by a rule" with an "Add as page" action, which stores it with that title and slug so its settings can be edited. A page's parent cannot lead back to the page itself through other pages; the form says so.

## History

Off by default. Turn on "Keep a history of options page changes" under Settings. Each save that changes a value then records the user, the time and every changed field with its value before and after (in the `nfields_options_history` table). Each page keeps its newest saves: 50 unless the setting says otherwise, at most 1000.

A page with the history on has a "History" link beside its title and a list of saves under its fields. "Restore" puts back the values from before one save. They go through the normal save, so validation and hooks run, and the restore is recorded as a save of its own. The history follows a page whose menu slug changes.

- Password fields are never recorded. A Series or group with a password inside is recorded without it and cannot be restored, as that would clear the password.
- A field that left the page since is not restored.
- Turning the setting off stops recording and keeps the stored saves; the Settings screen then offers to delete them.
- Only saves made on the options page screen are recorded, not code that calls `update_field()`.

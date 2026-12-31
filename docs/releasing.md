# Releasing

A release is done when every step is, including the public pages.

1. **Changelog:** move the "Unreleased" lines of `CHANGELOG.md` to a section with the version and date, and add the short version to `readme.txt`.
2. **Version:** the same in `normalized-fields.php` (header and `NFIELDS_VERSION`), `readme.txt` (stable tag), `package.json` and `package-lock.json`.
3. **README:** version, install commands and any note about the release's state.
4. **Zip:** `bin/build-release.sh`, then Plugin Check, a look at the [WordPress.org guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/), a fresh install and an update from the previous version with that zip.
5. **Tag and publish:** `bin/tag-composer.sh`, push the tag, and attach the zip to the GitHub release. Packagist follows the tag: check that [its page](https://packagist.org/packages/gentecsys/normalized-fields) lists the new version (press Update there if not), and that `composer require gentecsys/normalized-fields` installs it in an empty folder.
6. **Wiki:** version and status on every page that names them, new features, and notes that something isn't available yet.
7. **Screenshots:** if the admin screens changed, retake the pictures in `.wordpress-org/` with made-up content. They match the numbered list in `readme.txt` and belong in the `assets` folder of the WordPress.org SVN repository, not in the zip.
8. **Site:** normalized-fields.com is rebuilt by the release and by wiki edits. Open the live pages and check that they show the new version.

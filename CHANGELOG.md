# Changelog

All notable changes to Normalized Fields. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.1.0] - 2026-12-31

### Added

- For plugins with tables of their own: `nfields_query( … )->idsSql()` gives the matching IDs as a SELECT to join in your own query, and `->whereIdsSql( $select )` limits a query, its count and its facets to the IDs your SELECT returns. Both need the field tables in MySQL or MariaDB.

### Fixed

- The heading of a repeater row shows a date or time in the field's display format (`17 Apr 2027`), not as stored (`20270417`).

## [1.0.0] - 2026-12-29

First stable version.

### Changed

- **The code prefix is now `nfields`, not `nf`.** Two and three letter prefixes clash with other plugins, and WordPress.org does not accept them. ACF's own names (`get_field()`, `acf/…` filters) stay the same. In code written for a release candidate, replace:

  | Release candidate | 1.0.0 |
  | --- | --- |
  | `nf_query()`, `nf_with()` and the other `nf_` functions | `nfields_query()`, `nfields_with()`, … |
  | `NF\Plugin` and other classes | `NFields\Plugin` |
  | `nf/…` hooks, `nf_loaded` | `nfields/…`, `nfields_loaded` |
  | the `nf` argument of `WP_Query` | `nfields` |
  | the `/wp-json/nf/v1` REST routes, the `nf` REST field | `/wp-json/nfields/v1`, `nfields` |
  | `wp nf …` | `wp nfields …` |
  | `NF_…` constants | `NFIELDS_…` (the old names in `wp-config.php` still work) |
  | the theme folder `nf-json`, and the `nf` key in its files | `nfields-json`, `nfields` |

- **Updating a site from a release candidate:** after the update, press "Update the NF database" in the admin or run `wp nfields upgrade`, straight away: until then field groups and values are not shown. It renames the tables, settings and scheduled tasks, in MySQL and PostgreSQL, and the names in block markup. Values are not copied or changed.

### Added

- `nfields_query( 'term:genre' )` and `nfields_query( 'user' )` work: collections attached to a taxonomy or to users get their query tables. Sorting by `title` uses the term's name or the user's display name.
- ACF's field hooks run without ACF: `acf/load_field`, `acf/load_fields`, `acf/prepare_field` and `acf/update_field`, with their `/type=`, `/name=` and `/key=` forms, and `acf/pre_update_metadata` and `acf/pre_delete_metadata`. Edit screens and `acf_form()` hide a field when `acf/prepare_field` returns false, show the value it sets, and respect `readonly` and `disabled`.
- This changelog.

### Fixed

- Queries on a post type whose collections hold only text fields return results. Before, `nfields_query()` found nothing there.
- When several collections use the same field name, a first `update_field()` by name saves to the field attached to that post type, taxonomy or users, so queries find it. Before, the last registered field was used.

## [1.0.0-rc.2] - 2026-12-29

### Added

- The documentation site, [normalized-fields.com](https://normalized-fields.com).

### Changed

- Updated admin components.

### Fixed

- Queries on the rows of a Series field work: `whereRow()`, the REST `row` filter and `nf.row`.
- Fixes in front-end forms and content import.

## [1.0.0-rc.1] - 2026-12-29

First release candidate:

- The ACF functions, with or without ACF installed.
- Admin screens for field groups, options pages, post types and taxonomies.
- Moving a site from ACF one field group at a time: scan, port, verify, switch, and back.
- `WP_Query` with `meta_query` answered from indexed tables, and the `nf_query()` builder.
- REST API, Block Bindings, Query Loop filters, ACF Blocks and Timber 2.
- PostgreSQL 15 to 18 as an optional home for the field tables.

[Unreleased]: https://github.com/gentecsys/normalized-fields/compare/v1.1.0...main
[1.1.0]: https://github.com/gentecsys/normalized-fields/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/gentecsys/normalized-fields/compare/v1.0.0-rc.2...v1.0.0
[1.0.0-rc.2]: https://github.com/gentecsys/normalized-fields/compare/v1.0.0-rc.1...v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/gentecsys/normalized-fields/releases/tag/v1.0.0-rc.1

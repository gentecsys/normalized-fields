# Changelog

All notable changes to Normalized Fields. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.0.0] - 2026-12-29

First stable version.

### Added

- `nf_query( 'term:genre' )` and `nf_query( 'user' )` work: collections attached to a taxonomy or to users get their query tables. Sorting by `title` uses the term's name or the user's display name.
- ACF's field hooks run without ACF: `acf/load_field`, `acf/load_fields`, `acf/prepare_field` and `acf/update_field`, with their `/type=`, `/name=` and `/key=` forms, and `acf/pre_update_metadata` and `acf/pre_delete_metadata`. Edit screens and `acf_form()` hide a field when `acf/prepare_field` returns false, show the value it sets, and respect `readonly` and `disabled`.
- This changelog.

### Fixed

- Queries on a post type whose collections hold only text fields return results. Before, `nf_query()` found nothing there.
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

[Unreleased]: https://github.com/gentecsys/normalized-fields/compare/v1.0.0...main
[1.0.0]: https://github.com/gentecsys/normalized-fields/compare/v1.0.0-rc.2...v1.0.0
[1.0.0-rc.2]: https://github.com/gentecsys/normalized-fields/compare/v1.0.0-rc.1...v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/gentecsys/normalized-fields/releases/tag/v1.0.0-rc.1

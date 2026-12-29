# Compatibility run

`lib/` holds the plugin manifest, the query-log audit and the results table. `e2e/compat.spec.js` runs the free plugins from wordpress.org in wp-env and in CI.

## Premium plugins: local runbook

Premium plugins need a licence and a download from the vendor, so they are checked by hand on a local site (LocalWP) and never in CI. `ResultTable` refuses a premium plugin when a result is recorded as a CI result.

### Setup

1. Create a LocalWP site on PHP 8.2 or later and WordPress 7.0 or later. Install Normalized Fields and Secure Custom Fields (or ACF PRO).
2. Install the premium plugin from your licensed download and activate your licence.
3. Create a collection with a text, a checkbox, a relationship and a Series field. Add a post with values for each.
4. Run the five scenarios in order. Move the stage forward only; a later scenario starts from the earlier one.

| Scenario | ACF active | NF stage |
| --- | --- | --- |
| `acf-stage` | yes | `shadow` |
| `acf-verify` | yes | `verify` |
| `long-term-bridge` | yes | `read-nf` |
| `bridge-standalone` | yes | `standalone` |
| `nfields-only` | no | none |

Set the stage with `wp nfields stage --all <stage>` (see `wp nfields stage --help`). For `nfields-only`, deactivate the ACF plugin as well.

### Checks per plugin and scenario

- The front end shows the same output as on an ACF-only site (compare the page source of the same post).
- The editor opens, the field values show, and a save keeps them.
- The browser console shows no errors and `wp-content/debug.log` shows no PHP errors or warnings.
- With Query Monitor or `SAVEQUERIES`, no query reads an NF-owned key from `wp_postmeta` (`QueryLogAudit::violations()` takes the query list).
- Page time and query count are no worse than on the ACF-only site.
- Anything the plugin needs set differently (a field source, an integration switch) is written in the Note column and the result is `pass-with-setting`. A failure that cannot be fixed is `unsupported` with the reason; a fixable one becomes a fix work package.

### Recording results

Fill one row per plugin, version and scenario in the table below. Result is `pass`, `pass-with-setting` or `unsupported`; the last two need a note. Leave a row empty until it has been run.

To check that nothing is missing, add the rows to a `ResultTable` and call `missingPremium()`.

## Results: premium plugins

Run date and site: _to be filled in by the owner_

| Plugin | Id | Version | Scenario | Result | Note |
| --- | --- | --- | --- | --- | --- |
| WPML with ACF Multilingual | `wpml` | | acf-stage | | |
| WPML with ACF Multilingual | `wpml` | | acf-verify | | |
| WPML with ACF Multilingual | `wpml` | | long-term-bridge | | |
| WPML with ACF Multilingual | `wpml` | | bridge-standalone | | |
| WPML with ACF Multilingual | `wpml` | | nfields-only | | |
| Polylang Pro | `polylang-pro` | | acf-stage | | |
| Polylang Pro | `polylang-pro` | | acf-verify | | |
| Polylang Pro | `polylang-pro` | | long-term-bridge | | |
| Polylang Pro | `polylang-pro` | | bridge-standalone | | |
| Polylang Pro | `polylang-pro` | | nfields-only | | |
| FacetWP | `facetwp` | | acf-stage | | |
| FacetWP | `facetwp` | | acf-verify | | |
| FacetWP | `facetwp` | | long-term-bridge | | |
| FacetWP | `facetwp` | | bridge-standalone | | |
| FacetWP | `facetwp` | | nfields-only | | |
| SearchWP | `searchwp` | | acf-stage | | |
| SearchWP | `searchwp` | | acf-verify | | |
| SearchWP | `searchwp` | | long-term-bridge | | |
| SearchWP | `searchwp` | | bridge-standalone | | |
| SearchWP | `searchwp` | | nfields-only | | |
| Search & Filter Pro | `search-filter-pro` | | acf-stage | | |
| Search & Filter Pro | `search-filter-pro` | | acf-verify | | |
| Search & Filter Pro | `search-filter-pro` | | long-term-bridge | | |
| Search & Filter Pro | `search-filter-pro` | | bridge-standalone | | |
| Search & Filter Pro | `search-filter-pro` | | nfields-only | | |
| Gravity Forms with Advanced Post Creation | `gravity-forms` | | acf-stage | | |
| Gravity Forms with Advanced Post Creation | `gravity-forms` | | acf-verify | | |
| Gravity Forms with Advanced Post Creation | `gravity-forms` | | long-term-bridge | | |
| Gravity Forms with Advanced Post Creation | `gravity-forms` | | bridge-standalone | | |
| Gravity Forms with Advanced Post Creation | `gravity-forms` | | nfields-only | | |
| Admin Columns Pro | `admin-columns-pro` | | acf-stage | | |
| Admin Columns Pro | `admin-columns-pro` | | acf-verify | | |
| Admin Columns Pro | `admin-columns-pro` | | long-term-bridge | | |
| Admin Columns Pro | `admin-columns-pro` | | bridge-standalone | | |
| Admin Columns Pro | `admin-columns-pro` | | nfields-only | | |
| Elementor Pro | `elementor-pro` | | acf-stage | | |
| Elementor Pro | `elementor-pro` | | acf-verify | | |
| Elementor Pro | `elementor-pro` | | long-term-bridge | | |
| Elementor Pro | `elementor-pro` | | bridge-standalone | | |
| Elementor Pro | `elementor-pro` | | nfields-only | | |
| Bricks | `bricks` | | acf-stage | | |
| Bricks | `bricks` | | acf-verify | | |
| Bricks | `bricks` | | long-term-bridge | | |
| Bricks | `bricks` | | bridge-standalone | | |
| Bricks | `bricks` | | nfields-only | | |
| GenerateBlocks Pro | `generateblocks-pro` | | acf-stage | | |
| GenerateBlocks Pro | `generateblocks-pro` | | acf-verify | | |
| GenerateBlocks Pro | `generateblocks-pro` | | long-term-bridge | | |
| GenerateBlocks Pro | `generateblocks-pro` | | bridge-standalone | | |
| GenerateBlocks Pro | `generateblocks-pro` | | nfields-only | | |
| WP Rocket | `wp-rocket` | | acf-stage | | |
| WP Rocket | `wp-rocket` | | acf-verify | | |
| WP Rocket | `wp-rocket` | | long-term-bridge | | |
| WP Rocket | `wp-rocket` | | bridge-standalone | | |
| WP Rocket | `wp-rocket` | | nfields-only | | |

=== Normalized Fields ===
Contributors: gentec
Tags: custom fields, meta query, repeater, performance, postgresql
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.1.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

ACF-compatible custom fields kept in typed database tables, so filtered and sorted lists stay fast on large sites.

== Description ==

Normalized Fields stores custom field values in typed tables with proper indexes instead of `wp_postmeta`. Templates keep using the functions they know: `get_field()`, `the_field()`, `have_rows()`, `update_field()` and `WP_Query` with a `meta_query`.

It works on its own, or next to Advanced Custom Fields or Secure Custom Fields while you move a site over.

= How fast =

100,000 posts with 6.6 million `wp_postmeta` rows, against ACF with the extra indexes that performance plugins add:

* Filter on price, capacity, category and dates, with total: 575 ms with ACF, 24.4 ms with Normalized Fields
* Reverse relationship: 417 ms with ACF, 0.8 ms with Normalized Fields
* Repeater rows by date and time: 2,478 ms with ACF, 0.8 ms with Normalized Fields

These are query times. Reading the fields of one post takes about as long as in ACF: the gain is in lists, filters and repeaters. [Full results and method](https://normalized-fields.com/performance-and-benchmarks/).

= Features =

* Field groups, options pages, post types and taxonomies in the admin
* Move from ACF one field group at a time: scan, copy, verify, switch, and switch back if you need to
* A query builder with facets, reverse relationships and conditions on the same repeater row
* REST API, block bindings, Query Loop filters and Timber 2
* Filters and sorting on field values without joins on `wp_postmeta`
* Values can be kept in PostgreSQL instead of the WordPress database
* Uses a persistent object cache (Redis or Memcached) when the site has one

Flexible content fields are not supported.

[Documentation](https://normalized-fields.com) | [Examples](https://normalized-fields.com/examples/) | [Source code](https://github.com/gentecsys/normalized-fields)

== Installation ==

1. Upload the zip under Plugins > Add New > Upload Plugin, and activate it.
2. If the admin asks for a database update, start it there or run `wp nfields upgrade`.
3. Set up a real cron job (next section).

With Composer: `composer require gentecsys/normalized-fields`.

= Cron =

Long work, such as copying the values of an existing site, runs in slices on WP-Cron. It moves forward only as often as WP-Cron fires, so run it every minute from the system. In `wp-config.php`:

`define( 'DISABLE_WP_CRON', true );`

With WP-CLI, in the crontab of the user that owns the site:

`* * * * * cd /var/www/example.com/htdocs && /usr/local/bin/wp cron event run --due-now --quiet >/dev/null 2>&1`

Or over HTTP:

`*/2 * * * * curl -fsS --max-time 60 https://example.com/wp-cron.php >/dev/null 2>&1`

On a multisite, every site has its own cron:

`*/2 * * * * cd /var/www/example.com/htdocs && /usr/local/bin/wp site list --field=url --archived=0 --deleted=0 | xargs -I{} /usr/local/bin/wp cron event run --due-now --quiet --url={} >/dev/null 2>&1`

Hosts such as Pantheon run cron once an hour, which is too slow: call `wp-cron.php` from an outside scheduler every 1 to 5 minutes while jobs run. More in [the cron guide](https://github.com/gentecsys/normalized-fields/blob/main/docs/cron.md).

== Frequently Asked Questions ==

= Does it need ACF? =

No. Without ACF it provides the ACF functions itself. With ACF active, ACF keeps its own.

= Do I have to change my theme? =

No. Themes keep calling `get_field()`, `have_rows()`, `the_sub_field()` and `acf_add_local_field_group()`.

= How do I move a site from ACF? =

Activate Normalized Fields next to ACF on a staging copy, then scan, copy and verify the values on the Tools screen. Each field group switches over separately. The steps are in [the migration guide](https://normalized-fields.com/migrating-from-acf/).

= Is flexible content supported? =

No, by design: blocks cover that pattern now. The scan reports field groups that use it, and they are skipped.

= Will WP_Query with a meta_query get faster? =

Yes, for the field groups you have switched over. The results and pagination stay the same.

= Do I need Redis, WP-CLI or PostgreSQL? =

No, all three are optional.

= Does it work on multisite? =

Yes. Every site has its own tables. User fields are shared across the network, as in ACF.

= What happens to my values when I delete the plugin? =

They stay in the database. Only NF's own options, scheduled events and role capabilities are removed.

== Screenshots ==

1. All field groups, called collections, with where they are shown and what holds their values.
2. The field builder.
3. Repeater rows on the edit screen of a post.
4. Post types.
5. Import and export on the Tools screen.
6. The Health screen: database, background jobs and fast query columns.

== Source code ==

The scripts in `admin/build` are built from `admin/src` with `@wordpress/scripts`. The source, the build steps and the tests are at https://github.com/gentecsys/normalized-fields. To build them: `npm ci && npm run build`.

== Outside connections ==

The plugin has no service, account or tracking of its own. Two optional features can connect to a server outside the site, and only after an administrator sets them up:

* PostgreSQL: when the site owner configures a PostgreSQL server, field values and definitions are stored there.
* AI features: these use WordPress's own AI client and the provider the administrator connected in WordPress. Text from the site is sent to that provider when an AI feature is used.

An oEmbed field uses WordPress's own embeds, which ask the site of the embedded address (for example a video site) for its player.

== Changelog ==

Every change: https://github.com/gentecsys/normalized-fields/blob/main/CHANGELOG.md

= 1.1.0 =
* Headings of repeater rows show dates and times in the field's display format.
* For plugins with their own MySQL or MariaDB tables: `idsSql()` and `whereIdsSql()` join field queries with them.

= 1.0.0 =
* First stable version.
* The code prefix is now `nfields` (it was `nf` in the release candidates). Updating from a release candidate: press "Update the NF database" straight after the update.
* `nfields_query()` works on taxonomies and users.
* Queries on post types with only text fields return results.
* ACF's `acf/load_field`, `acf/prepare_field` and `acf/update_field` filters run without ACF.
* A first save by field name goes to the field attached to that object when several field groups share the name.

= 1.0.0-rc.2 =
* Queries on the rows of a Series field work: `whereRow()`, the REST `row` filter and `nf.row`.
* Fixes in front-end forms and content import.
* Updated admin components.

= 1.0.0-rc.1 =
* First release candidate.

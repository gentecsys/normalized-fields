<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/logo-dark.svg">
    <img src=".github/logo.svg" alt="Normalized Fields logo" width="96" height="96">
  </picture>
</p>

# Normalized Fields

**ACF-compatible custom fields for WordPress that stay fast on large sites.** Your templates keep calling `get_field()`, `have_rows()` and `WP_Query`. The values live in typed, indexed tables instead of `wp_postmeta`, so filters, sorting, repeater queries and reverse relationships stop scanning the whole meta table.

[Documentation](https://normalized-fields.com) · [Migrating from ACF](https://normalized-fields.com/migrating-from-acf/) · [Examples](https://normalized-fields.com/examples/) · [Benchmarks](https://normalized-fields.com/performance-and-benchmarks/) · [Changelog](CHANGELOG.md)

## How fast

100,000 posts with 6.6 million `wp_postmeta` rows. "ACF, tuned" has the extra indexes that performance plugins add. Both sides returned the same post IDs for every filter query.

| Query | ACF, tuned | Normalized Fields |
| --- | ---: | ---: |
| Archive: featured, upcoming, by date, with total | 54 ms | 13.9 ms |
| Filter on price, capacity, category and dates, with total | 575 ms | 24.4 ms |
| Reverse relationship: events featuring an artist | 417 ms | 0.8 ms |
| Repeater: events with a session on a date after 18:00 | 2,478 ms | 0.8 ms |

Query times on MariaDB 10.11, 2 vCPU, warm cache, median of 7 runs. Reading the fields of one post takes about as long as in ACF: the gain is in lists, filters and repeaters. [Full results and method](https://normalized-fields.com/performance-and-benchmarks/), and [how to run it yourself](https://normalized-fields.com/contributing/#benchmarks).

## Screenshots

| Build field groups | Edit repeater rows |
| --- | --- |
| ![The field builder with the fields of an events field group](.wordpress-org/screenshot-2.png) | ![Session rows on the edit screen of an event](.wordpress-org/screenshot-3.png) |
| **All field groups** | **Health** |
| ![The list of field groups](.wordpress-org/screenshot-1.png) | ![Database, background jobs and query columns on the Health screen](.wordpress-org/screenshot-6.png) |

## What you get

- **Your theme code stays.** The ACF functions and field hooks work with or without ACF installed, and `WP_Query` with a `meta_query` reads the new tables.
- **A step-by-step move from ACF PRO or Secure Custom Fields.** Scan, copy, verify and switch one field group at a time, and switch back if you need to.
- **A query builder** with facets, reverse relationships and conditions on the same repeater row.
- **An admin** for field groups, options pages, post types and taxonomies.
- **REST API, block bindings, Query Loop filters and Timber 2.**
- **PostgreSQL** 15 to 18 for field data, if you want it. WordPress itself stays on MySQL or MariaDB.

```php
$events = nfields_query( 'event' )
	->where( 'price', '<=', 20 )
	->orderBy( 'start_date' )
	->limit( 10 )
	->posts();
```

## Before you switch

- **Flexible content is not supported**, by design. The scan reports field groups that use it and skips them.
- Move a live site on a staging copy first, and keep a backup.
- It needs WordPress 7.0, PHP 8.2, and MySQL 5.7 or MariaDB 10.4 or later.

More in [Status](https://normalized-fields.com/status/).

## Installation

**Zip:** upload it under Plugins > Add New > Upload Plugin, and activate it. If the admin asks for a database update, start it there or run `wp nfields upgrade`. A checkout of this repository needs `composer install` and `npm ci && npm run build` first.

**Composer:** the package is on [Packagist](https://packagist.org/packages/gentecsys/normalized-fields), of the type `wordpress-plugin`:

```bash
composer require gentecsys/normalized-fields
```

### Cron

Background jobs move forward only as often as WP-Cron fires, so run it from the system. Set `define( 'DISABLE_WP_CRON', true );` in `wp-config.php` and add one crontab entry:

```cron
# WP-CLI (preferred)
* * * * * cd /var/www/example.com/htdocs && /usr/local/bin/wp cron event run --due-now --quiet >/dev/null 2>&1

# or over HTTP
*/2 * * * * curl -fsS --max-time 60 https://example.com/wp-cron.php >/dev/null 2>&1
```

Multisite, Pantheon and other hosts: [docs/cron.md](docs/cron.md).

## More documentation

- [Cron setup](docs/cron.md), needed for background jobs
- [Caching](docs/caching.md): object cache, page caches, hooks
- [AI agents](docs/ai-agents.md): the abilities an agent can call; `wp nfields abilities guide` regenerates it
- [Report a problem](https://github.com/gentecsys/normalized-fields/issues)

## Licence

GPL v3 or later (`GPL-3.0-or-later`). See [LICENSE](LICENSE).

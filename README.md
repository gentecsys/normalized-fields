<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/logo-dark.svg">
    <img src=".github/logo.svg" alt="Normalized Fields logo" width="96" height="96">
  </picture>
</p>

# Normalized Fields

A standalone, ACF-compatible WordPress plugin that stores field data in typed, pivot and lookup tables instead of `wp_postmeta`.

- Documentation: [wiki](https://github.com/gentecsys/normalized-fields/wiki)
- Cron setup (needed for background jobs): [docs/cron.md](docs/cron.md)
- Caching (object cache, page caches, hooks): [docs/caching.md](docs/caching.md)
- AI agents: [docs/ai-agents.md](docs/ai-agents.md) lists the abilities an agent can call; `wp nfields abilities guide` regenerates it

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

## Licence

GPL v3 or later (`GPL-3.0-or-later`). See [LICENSE](LICENSE).

# k6 load rig

Load tests for the anonymous `nfields/v1` routes. Not loaded by the plugin.

## Rig

- One CPU, no persistent object cache, no full-page cache, so each request does its own work.
- Dataset: `wp --require=bench/bootstrap.php nfields-bench generate --posts=100000` (and `1000000` for the large run).
- Install k6 locally (`https://k6.io`); the cloud sandbox does not ship it.

## Run

    bench/k6/run.sh http://localhost:8888 100k
    bench/k6/run.sh http://localhost:8888 1m

Environment variables: `POST_TYPE`, `FACETS`, `RATE` (requests per second per scenario), `DURATION`, `REST_PREFIX`.
Scenarios: `bootstrap` (`/collections`: REST bootstrap plus the collection list), `list`, `facets` and `cold` (varied range queries). 429, 503 and degraded 200s (`X-NFields-Degraded`) are specified degradation: they are not failures and are left out of the latency trends. Redirects are disabled, so a 308 shows up as a script error (non-canonical URL). URLs vary only valid parameter values, because the guard refuses unknown parameters.

Record `nfields_bootstrap_ms` and `nfields_facets_ms` (med, p95) for each dataset size as the baseline, and compare later runs against it.

## Hosted checks

`bench/k6/host-checks.sh <url>` prints cache headers, the 4xx caching, the client IP behaviour and the cookie behaviour on a hosted site behind an edge cache. It needs a real hosted environment and is run by the site owner.

## Fixture

`price` and `categories` need `show_in_rest` and `rest_filterable`, and the collection needs a `rest_profiles` entry with range buckets that match the `price` steps used in `rest-load.js` (10). Raise `RATE` for a saturation run, since the default does not fill the cold slots. Verify against a small seeded site first.

The collection's `rest_profiles` entry must list every `per_page` value 11..100 used by `list` and `cold` (or edit the script to a smaller declared set), `facets=categories`, and the `gte` and `between` operators on `price`; otherwise anonymous requests return 400. The dataset generator does not set these flags or the profile; add them to the fixture before a run. The X-Forwarded-For check only prints headers and cannot show the IP bucket by itself.

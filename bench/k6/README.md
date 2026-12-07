# k6 load rig

Load tests for the anonymous `nf/v1` routes. Not loaded by the plugin.

## Rig

- One CPU, no persistent object cache, no full-page cache, so each request does its own work.
- Dataset: `wp --require=bench/bootstrap.php nf-bench generate --posts=100000` (and `1000000` for the large run).
- Install k6 locally (`https://k6.io`); the cloud sandbox does not ship it.

## Run

    bench/k6/run.sh http://localhost:8888 100k
    bench/k6/run.sh http://localhost:8888 1m

Environment variables: `POST_TYPE`, `FACETS`, `RATE` (requests per second per scenario), `DURATION`, `REST_PREFIX`.
Scenarios: `bootstrap` (a cache-busted `/collections` request, close to plugin boot cost), `list`, `facets` and `cold` (varied range queries). 429 and 503 are counted as the specified degradation, not as failures.

Record `nf_bootstrap_ms` and `nf_facets_ms` (p50, p95) for each dataset size as the baseline, and compare later runs against it.

## Hosted checks

`bench/k6/host-checks.sh <url>` prints cache headers, the 4xx caching, the client IP behaviour and the cookie behaviour on a hosted site behind an edge cache. It needs a real hosted environment and is run by the site owner.

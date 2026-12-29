#!/usr/bin/env bash
# Checks for a hosted environment behind an edge cache (for example a Pantheon multidev).
# Prints the observed values; judge them against the REST contract. Read-only GET requests.
# Usage: bench/k6/host-checks.sh https://dev-site.example.com [post_type]
set -uo pipefail
base="${1:?base url}"; type="${2:-nfields_bench_event}"
q="$base/wp-json/nfields/v1/query/$type"

echo "== Cache headers on an anonymous list (expect public, s-maxage, stale-while-revalidate, stale-if-error)"
curl -sSI "$q?per_page=5" | grep -i -E '^(HTTP|cache-control|surrogate-key|age|x-cache|x-pantheon)' || true

echo "== Second request (expect a higher Age or a cache hit header)"
curl -sSI "$q?per_page=5" | grep -i -E '^(HTTP|age|x-cache)' || true

echo "== 4xx caching (expect a short public max-age on a refused query)"
curl -sSI "$q?where%5Bnope%5D=1" | grep -i -E '^(HTTP|cache-control|age)' || true

echo "== Client IP seen by the site: send two requests with different X-Forwarded-For; the IP bucket must not change"
for ip in 203.0.113.7 198.51.100.9; do
	curl -sS -o /dev/null -D - -H "X-Forwarded-For: $ip" "$q?per_page=$((11 + RANDOM % 90))" | grep -i -E '^(HTTP|x-nfields-|retry-after|cache-control)' || true
done

echo "== Authenticated-looking cookie must not change the cached anonymous answer"
curl -sSI -H 'Cookie: wordpress_logged_in_x=forged' "$q?per_page=5" | grep -i -E '^(HTTP|cache-control)' || true

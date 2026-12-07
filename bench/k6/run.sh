#!/usr/bin/env bash
# Runs the k6 load test against a 1-CPU, no-object-cache rig and writes a JSON summary.
# Usage: bench/k6/run.sh <base-url> [posts-label]   e.g. bench/k6/run.sh http://localhost:8888 100k
set -euo pipefail
base="${1:?base url}"; label="${2:-run}"
root="$(cd "$(dirname "$0")/../.." && pwd)"; out="$root/bench/data/k6-${label}.json"
mkdir -p "$root/bench/data"
k6 run -e BASE_URL="$base" --summary-export "$out" "$(dirname "$0")/rest-load.js"
echo "Summary written to $out"

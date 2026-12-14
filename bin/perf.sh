#!/usr/bin/env bash
# ACF against NF on the same synthetic site: queries, field reads and a save (see bench/src/PerfBenchmark.php).
# Usage: bin/perf.sh [posts]   (default 10000)
#
# Each plugin gets a database of its own with the same posts, so its tables hold nothing of the other's.
#   NF_PERF_WP    WordPress files (no wp-config.php needed)      NF_PERF_ACF   ACF or SCF plugin folder (bin/install-scf.sh)
#   NF_PERF_HOST  database host, port or socket (127.0.0.1)      NF_PERF_USER / NF_PERF_PASS   database account (root / root)
#   NF_PERF_OUT   folder for the results                         NF_PERF_RUNS  most timed runs per workload
#   NF_PERF_KEEP  set to reuse databases that already exist      NF_PERF_KEYS  set to add a run of ACF with better wp_postmeta keys
#   WP            WP-CLI command (wp)
set -euo pipefail
POSTS="${1:-10000}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="${TMPDIR:-/tmp}"
SITE="${NF_PERF_SITE:-$TMP/nf-perf}"
CORE="${NF_PERF_WP:-$TMP/wordpress}"
ACF="${NF_PERF_ACF:-$TMP/nf-acf/secure-custom-fields}"
OUT="${NF_PERF_OUT:-$SITE/results}"
export NF_PERF_HOST="${NF_PERF_HOST:-127.0.0.1}" NF_PERF_USER="${NF_PERF_USER:-root}" NF_PERF_PASS="${NF_PERF_PASS-root}"

mkdir -p "$SITE" "$OUT"
[ -f "$SITE/wp-load.php" ] || cp -R "$CORE/." "$SITE/"
cat > "$SITE/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', getenv( 'NF_PERF_DB' ) );
define( 'DB_USER', getenv( 'NF_PERF_USER' ) );
define( 'DB_PASSWORD', getenv( 'NF_PERF_PASS' ) );
define( 'DB_HOST', getenv( 'NF_PERF_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
$table_prefix = 'wp_';
defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );
require_once ABSPATH . 'wp-settings.php';
PHP
PLUGINS="$SITE/wp-content/plugins"
mkdir -p "$PLUGINS"
ln -sfn "$ROOT" "$PLUGINS/normalized-fields"
ln -sfn "$ACF" "$PLUGINS/$(basename "$ACF")"

read -r -a WP_CMD <<< "${WP:-wp}"
side() { # <acf|nf> <wp-cli arguments...>
	local db="nf_perf_${1}_${POSTS}"; shift
	NF_PERF_DB="$db" "${WP_CMD[@]}" --path="$SITE" --require="$ROOT/bench/bootstrap.php" "$@"
}
sql() { # <acf|nf> <statement>
	NF_PERF_SQL="$2" side "$1" --skip-plugins --skip-themes eval 'global $wpdb; if ( false === $wpdb->query( getenv( "NF_PERF_SQL" ) ) ) { WP_CLI::error( $wpdb->last_error ); }'
}

for s in acf nf; do
	NF_PERF_NAME="nf_perf_${s}_${POSTS}"
	NEW="$(NF_PERF_NAME="$NF_PERF_NAME" NF_PERF_FRESH="${NF_PERF_KEEP:+0}" php -r '
		$h = getenv( "NF_PERF_HOST" ); $p = explode( ":", $h, 2 ); $sock = isset( $p[1] ) && "/" === $p[1][0] ? $p[1] : null;
		$db = mysqli_connect( $sock ? "localhost" : $p[0], getenv( "NF_PERF_USER" ), getenv( "NF_PERF_PASS" ), "", $sock ? 0 : (int) ( $p[1] ?? 3306 ), $sock );
		$n = getenv( "NF_PERF_NAME" );
		if ( "0" !== getenv( "NF_PERF_FRESH" ) ) { $db->query( "DROP DATABASE IF EXISTS `$n`" ); }
		$old = $db->query( "SHOW DATABASES LIKE \"$n\"" )->num_rows;
		if ( ! $old ) { $db->query( "CREATE DATABASE `$n` DEFAULT CHARACTER SET utf8mb4" ); }
		echo $old ? "" : "new";' )"
	[ -n "$NEW" ] || { echo "Using the existing database $NF_PERF_NAME."; continue; }
	echo "== $s: $POSTS posts"
	side "$s" core install --url=nf-perf.test --title=Perf --admin_user=admin --admin_email=admin@nf-perf.test --skip-email --quiet
	if [ "$s" = acf ]; then
		side acf plugin activate "$(basename "$ACF")" --quiet
	else
		side nf plugin activate normalized-fields --quiet
		side nf nf upgrade --quiet
		side nf nf mode refresh
	fi
	side "$s" nf-bench artists
	side "$s" nf-bench generate --store="$s" --posts="$POSTS"
	[ "$s" = acf ] || side nf nf-bench build-pivot
	for t in posts $( [ "$s" = acf ] && echo postmeta || echo nf_int nf_dec nf_date nf_str nf_text nf_json nf_rows nf_pivot ); do
		sql "$s" "ANALYZE TABLE wp_$t"
	done
done

side acf nf-bench perf --posts="$POSTS" --out="$OUT/acf-$POSTS.json" ${NF_PERF_RUNS:+--runs="$NF_PERF_RUNS"}
side nf nf-bench perf --posts="$POSTS" --out="$OUT/nf-$POSTS.json" ${NF_PERF_RUNS:+--runs="$NF_PERF_RUNS"}
if [ -n "${NF_PERF_KEYS:-}" ]; then
	# The keys the "Index WP MySQL For Speed" plugin gives wp_postmeta.
	sql acf "ALTER TABLE wp_postmeta ADD UNIQUE KEY nf_meta_id (meta_id), DROP PRIMARY KEY, ADD PRIMARY KEY (post_id, meta_key, meta_id), DROP KEY post_id, DROP KEY meta_key, ADD KEY meta_key (meta_key, meta_value(32), post_id, meta_id), ADD KEY meta_value (meta_value(32), meta_id)"
	sql acf "ANALYZE TABLE wp_postmeta"
	side acf nf-bench perf --posts="$POSTS" --out="$OUT/acf-keys-$POSTS.json" ${NF_PERF_RUNS:+--runs="$NF_PERF_RUNS"}
	echo "== ACF with better wp_postmeta keys"
	side nf nf-bench perf-report "$OUT/acf-keys-$POSTS.json" "$OUT/nf-$POSTS.json" || true
	echo "== ACF with WordPress's own keys"
fi
echo "== First measurement"
rc=0
side nf nf-bench perf-report "$OUT/acf-$POSTS.json" "$OUT/nf-$POSTS.json" ${NF_PERF_LEAST:+--least="$NF_PERF_LEAST"} || rc=$?
if [ "$rc" -ne 0 ] && [ -n "${NF_PERF_LEAST:-}" ]; then
	# A runner shares its machine, so a workload that misses its floor is measured once more for both plugins,
	# the plugins one after the other, three rounds; the median of the rounds counts. Wrong results still fail the second report.
	SLOW="$(side nf nf-bench perf-slow "$OUT/acf-$POSTS.json" "$OUT/nf-$POSTS.json" --least="$NF_PERF_LEAST")"
	if [ -n "$SLOW" ]; then
		echo "== Measuring again: ${SLOW//$'\n'/; }"
		ONLY="${SLOW//$'\n'/|}"
		for r in 1 2 3; do
			for s in acf nf; do
				side "$s" nf-bench perf --posts="$POSTS" --only="$ONLY" --out="$OUT/again-$s-$POSTS-$r.json" ${NF_PERF_RUNS:+--runs="$NF_PERF_RUNS"}
			done
		done
		for s in acf nf; do
			side "$s" nf-bench perf-merge "$OUT/$s-$POSTS.json" "$OUT/again-$s-$POSTS-1.json" "$OUT/again-$s-$POSTS-2.json" "$OUT/again-$s-$POSTS-3.json"
		done
		echo "== Second measurement"
		rc=0
		side nf nf-bench perf-report "$OUT/acf-$POSTS.json" "$OUT/nf-$POSTS.json" --least="$NF_PERF_LEAST" || rc=$?
	fi
fi
exit "$rc"

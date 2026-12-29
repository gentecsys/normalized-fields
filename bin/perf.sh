#!/usr/bin/env bash
# ACF against NF on the same synthetic site: queries, field reads and a save (see bench/src/PerfBenchmark.php).
# Usage: bin/perf.sh [posts]   (default 10000)
#
# Each plugin gets a database of its own with the same posts, so its tables hold nothing of the other's.
#   NFIELDS_PERF_WP    WordPress files (no wp-config.php needed)      NFIELDS_PERF_ACF   ACF or SCF plugin folder (bin/install-scf.sh)
#   NFIELDS_PERF_HOST  database host, port or socket (127.0.0.1)      NFIELDS_PERF_USER / NFIELDS_PERF_PASS   database account (root / root)
#   NFIELDS_PERF_OUT   folder for the results                         NFIELDS_PERF_RUNS  most timed runs per workload
#   NFIELDS_PERF_KEEP  set to reuse databases that already exist      NFIELDS_PERF_KEYS  set to add a run of ACF with better wp_postmeta keys
#   WP            WP-CLI command (wp)
set -euo pipefail
POSTS="${1:-10000}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="${TMPDIR:-/tmp}"
SITE="${NFIELDS_PERF_SITE:-$TMP/nfields-perf}"
CORE="${NFIELDS_PERF_WP:-$TMP/wordpress}"
ACF="${NFIELDS_PERF_ACF:-$TMP/nfields-acf/secure-custom-fields}"
OUT="${NFIELDS_PERF_OUT:-$SITE/results}"
export NFIELDS_PERF_HOST="${NFIELDS_PERF_HOST:-127.0.0.1}" NFIELDS_PERF_USER="${NFIELDS_PERF_USER:-root}" NFIELDS_PERF_PASS="${NFIELDS_PERF_PASS-root}"

mkdir -p "$SITE" "$OUT"
[ -f "$SITE/wp-load.php" ] || cp -R "$CORE/." "$SITE/"
cat > "$SITE/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', getenv( 'NFIELDS_PERF_DB' ) );
define( 'DB_USER', getenv( 'NFIELDS_PERF_USER' ) );
define( 'DB_PASSWORD', getenv( 'NFIELDS_PERF_PASS' ) );
define( 'DB_HOST', getenv( 'NFIELDS_PERF_HOST' ) );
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
side() { # <acf|nfields> <wp-cli arguments...>
	local db="nfields_perf_${1}_${POSTS}"; shift
	NFIELDS_PERF_DB="$db" "${WP_CMD[@]}" --path="$SITE" --require="$ROOT/bench/bootstrap.php" "$@"
}
sql() { # <acf|nfields> <statement>
	NFIELDS_PERF_SQL="$2" side "$1" --skip-plugins --skip-themes eval 'global $wpdb; if ( false === $wpdb->query( getenv( "NFIELDS_PERF_SQL" ) ) ) { WP_CLI::error( $wpdb->last_error ); }'
}

for s in acf nfields; do
	NFIELDS_PERF_NAME="nfields_perf_${s}_${POSTS}"
	NEW="$(NFIELDS_PERF_NAME="$NFIELDS_PERF_NAME" NFIELDS_PERF_FRESH="${NFIELDS_PERF_KEEP:+0}" php -r '
		$h = getenv( "NFIELDS_PERF_HOST" ); $p = explode( ":", $h, 2 ); $sock = isset( $p[1] ) && "/" === $p[1][0] ? $p[1] : null;
		$db = mysqli_connect( $sock ? "localhost" : $p[0], getenv( "NFIELDS_PERF_USER" ), getenv( "NFIELDS_PERF_PASS" ), "", $sock ? 0 : (int) ( $p[1] ?? 3306 ), $sock );
		$n = getenv( "NFIELDS_PERF_NAME" );
		if ( "0" !== getenv( "NFIELDS_PERF_FRESH" ) ) { $db->query( "DROP DATABASE IF EXISTS `$n`" ); }
		$old = $db->query( "SHOW DATABASES LIKE \"$n\"" )->num_rows;
		if ( ! $old ) { $db->query( "CREATE DATABASE `$n` DEFAULT CHARACTER SET utf8mb4" ); }
		echo $old ? "" : "new";' )"
	[ -n "$NEW" ] || { echo "Using the existing database $NFIELDS_PERF_NAME."; continue; }
	echo "== $s: $POSTS posts"
	side "$s" core install --url=nfields-perf.test --title=Perf --admin_user=admin --admin_email=admin@nfields-perf.test --skip-email --quiet
	if [ "$s" = acf ]; then
		side acf plugin activate "$(basename "$ACF")" --quiet
	else
		side nfields plugin activate normalized-fields --quiet
		side nfields nfields upgrade --quiet
		side nfields nfields mode refresh
	fi
	side "$s" nfields-bench artists
	side "$s" nfields-bench generate --store="$s" --posts="$POSTS"
	[ "$s" = acf ] || side nfields nfields-bench build-pivot
	for t in posts $( [ "$s" = acf ] && echo postmeta || echo nfields_int nfields_dec nfields_date nfields_str nfields_text nfields_json nfields_rows nfields_pivot ); do
		sql "$s" "ANALYZE TABLE wp_$t"
	done
done

side acf nfields-bench perf --posts="$POSTS" --out="$OUT/acf-$POSTS.json" ${NFIELDS_PERF_RUNS:+--runs="$NFIELDS_PERF_RUNS"}
side nfields nfields-bench perf --posts="$POSTS" --out="$OUT/nfields-$POSTS.json" ${NFIELDS_PERF_RUNS:+--runs="$NFIELDS_PERF_RUNS"}
if [ -n "${NFIELDS_PERF_KEYS:-}" ]; then
	# The keys the "Index WP MySQL For Speed" plugin gives wp_postmeta.
	sql acf "ALTER TABLE wp_postmeta ADD UNIQUE KEY nfields_meta_id (meta_id), DROP PRIMARY KEY, ADD PRIMARY KEY (post_id, meta_key, meta_id), DROP KEY post_id, DROP KEY meta_key, ADD KEY meta_key (meta_key, meta_value(32), post_id, meta_id), ADD KEY meta_value (meta_value(32), meta_id)"
	sql acf "ANALYZE TABLE wp_postmeta"
	side acf nfields-bench perf --posts="$POSTS" --out="$OUT/acf-keys-$POSTS.json" ${NFIELDS_PERF_RUNS:+--runs="$NFIELDS_PERF_RUNS"}
	echo "== ACF with better wp_postmeta keys"
	side nfields nfields-bench perf-report "$OUT/acf-keys-$POSTS.json" "$OUT/nfields-$POSTS.json" || true
	echo "== ACF with WordPress's own keys"
fi
echo "== First measurement"
rc=0
side nfields nfields-bench perf-report "$OUT/acf-$POSTS.json" "$OUT/nfields-$POSTS.json" ${NFIELDS_PERF_LEAST:+--least="$NFIELDS_PERF_LEAST"} || rc=$?
if [ "$rc" -ne 0 ] && [ -n "${NFIELDS_PERF_LEAST:-}" ]; then
	# A runner shares its machine, so a workload that misses its floor is measured once more for both plugins,
	# the plugins one after the other, three rounds; the median of the rounds counts. Wrong results still fail the second report.
	SLOW="$(side nfields nfields-bench perf-slow "$OUT/acf-$POSTS.json" "$OUT/nfields-$POSTS.json" --least="$NFIELDS_PERF_LEAST")"
	if [ -n "$SLOW" ]; then
		echo "== Measuring again: ${SLOW//$'\n'/; }"
		ONLY="${SLOW//$'\n'/|}"
		for r in 1 2 3; do
			for s in acf nfields; do
				side "$s" nfields-bench perf --posts="$POSTS" --only="$ONLY" --out="$OUT/again-$s-$POSTS-$r.json" ${NFIELDS_PERF_RUNS:+--runs="$NFIELDS_PERF_RUNS"}
			done
		done
		for s in acf nfields; do
			side "$s" nfields-bench perf-merge "$OUT/$s-$POSTS.json" "$OUT/again-$s-$POSTS-1.json" "$OUT/again-$s-$POSTS-2.json" "$OUT/again-$s-$POSTS-3.json"
		done
		echo "== Second measurement"
		rc=0
		side nfields nfields-bench perf-report "$OUT/acf-$POSTS.json" "$OUT/nfields-$POSTS.json" --least="$NFIELDS_PERF_LEAST" || rc=$?
	fi
fi
exit "$rc"

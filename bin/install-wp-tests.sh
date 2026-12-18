#!/usr/bin/env bash
# Install the WordPress core test suite.
# Usage: install-wp-tests.sh <db-name> <db-user> <db-pass> [db-host] [wp-version]
# wp-version: a number like 7.0, "latest", or "nightly".
set -euo pipefail

DB_NAME=$1
DB_USER=$2
DB_PASS=$3
DB_HOST=${4-127.0.0.1}
WP_VERSION=${5-latest}

TMPDIR=${TMPDIR-/tmp}
TMPDIR=${TMPDIR%/}
WP_TESTS_DIR=${WP_TESTS_DIR-$TMPDIR/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR-$TMPDIR/wordpress}

# Test library ref on GitHub's wordpress-develop mirror. Releases are tagged X.Y.Z there
# (SVN's tags/7.0 is the mirror's 7.0.0).
# WP_MIRROR: the same build on GitHub, used when wordpress.org keeps failing (none for "latest").
WP_MIRROR=''
if [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
	TESTS_REF='trunk'
	WP_ZIP='https://wordpress.org/nightly-builds/wordpress-latest.zip'
	WP_MIRROR='https://github.com/WordPress/WordPress/archive/refs/heads/master.zip'
elif [[ $WP_VERSION == 'latest' ]]; then
	TESTS_REF='trunk'
	WP_ZIP='https://wordpress.org/latest.zip'
else
	if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
		TESTS_REF="$WP_VERSION.0"
	else
		TESTS_REF="$WP_VERSION"
	fi
	WP_ZIP="https://wordpress.org/wordpress-$WP_VERSION.zip"
	WP_MIRROR="https://github.com/WordPress/WordPress/archive/refs/tags/$WP_VERSION.zip"
fi

mkdir -p "$WP_CORE_DIR" "$WP_TESTS_DIR"
download() {
	curl -fsSL --retry 4 --retry-delay 3 --retry-all-errors --connect-timeout 20 "$1" -o "$TMPDIR/wordpress.zip"
}
if ! download "$WP_ZIP"; then
	if [[ -z $WP_MIRROR ]]; then
		exit 1
	fi
	echo "wordpress.org failed; using $WP_MIRROR"
	download "$WP_MIRROR"
fi
rm -rf "$TMPDIR/wp-extract"
unzip -q -o "$TMPDIR/wordpress.zip" -d "$TMPDIR/wp-extract"
# The folder in the zip is wordpress/ from wordpress.org and WordPress-<ref>/ from GitHub.
cp -R "$TMPDIR"/wp-extract/*/. "$WP_CORE_DIR/"

# Fetched with git from GitHub (no svn, so CI needs no apt-get): shallow, blobs on demand,
# only the two test folders plus the root files.
DEVELOP="$TMPDIR/wordpress-develop"
# git has no retry of its own, and a dead connection takes it five minutes to give up (macOS has no timeout command).
LIMIT=''
if command -v timeout > /dev/null; then
	LIMIT='timeout 120'
fi
fetch_tests() {
	rm -rf "$DEVELOP"
	$LIMIT git clone --quiet --depth 1 --branch "$TESTS_REF" --filter=blob:none --sparse \
		https://github.com/WordPress/wordpress-develop.git "$DEVELOP" &&
		$LIMIT git -C "$DEVELOP" sparse-checkout set tests/phpunit/includes tests/phpunit/data
}
for try in 1 2 3 4; do
	if fetch_tests; then
		break
	fi
	if [[ $try == 4 ]]; then
		echo 'Could not fetch the WordPress test files.'
		exit 1
	fi
	echo "Fetching the test files failed (try $try); trying again"
	sleep $((try * 5))
done
rm -rf "$WP_TESTS_DIR/includes" "$WP_TESTS_DIR/data"
cp -R "$DEVELOP/tests/phpunit/includes" "$WP_TESTS_DIR/includes"
cp -R "$DEVELOP/tests/phpunit/data" "$WP_TESTS_DIR/data"
cp "$DEVELOP/wp-tests-config-sample.php" "$WP_TESTS_DIR/wp-tests-config.php"
rm -rf "$DEVELOP"

sed -i "s:dirname( __FILE__ ) . '/src/':'$WP_CORE_DIR/':" "$WP_TESTS_DIR/wp-tests-config.php"
sed -i "s/youremptytestdbnamehere/$DB_NAME/; s/yourusernamehere/$DB_USER/; s/yourpasswordhere/$DB_PASS/; s|localhost|$DB_HOST|" "$WP_TESTS_DIR/wp-tests-config.php"
echo "WP $WP_VERSION test suite installed in $WP_TESTS_DIR"

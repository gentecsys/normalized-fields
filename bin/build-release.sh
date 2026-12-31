#!/usr/bin/env bash
# Build the release zip: the admin scripts, a production Composer install with an optimised, authoritative classmap,
# vendor/ included, development files excluded. Needs node, npm and composer. Usage: bin/build-release.sh [output-dir]
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${1:-$ROOT/build}"
STAGE="$(mktemp -d)/normalized-fields"
mkdir -p "$STAGE" "$OUT"
OUT="$(cd "$OUT" && pwd)" # The zip is made from another folder.
# The scripts are built from a copy, so the working folder and its node_modules stay as they are.
JS="$(mktemp -d)"
trap 'rm -rf "$JS" "$(dirname "$STAGE")"' EXIT
mkdir "$JS/admin"
cp "$ROOT/package.json" "$ROOT/package-lock.json" "$ROOT/webpack.config.js" "$JS/"
cp -R "$ROOT/admin/." "$JS/admin/"
rm -rf "$JS/admin/build"
( cd "$JS" && npm ci --no-audit --no-fund --loglevel=error && npm run build )
rsync -a --exclude-from=- "$ROOT/" "$STAGE/" <<'LIST'
/.git
/.github
/.wordpress-org
/.claude
/.wp-env.json
/bin
/build
/node_modules
/tests
/bench
/.gitignore
/.gitattributes
/.env
/.env.*
/.neon
/README.md
/CHANGELOG.md
/.wp-env.override.json
/.phpunit.result.cache
/reports
/docs
/contracts
/PLAN.md
/DECISIONS.md
/CLAUDE.md
/phpcs.xml.dist
/phpstan.neon.dist
/phpunit.xml.dist
/phpunit-acf.xml.dist
/phpunit-standalone.xml.dist
/playwright.config.js
/playwright.compat.config.js
/test-results
/site
/admin/src
/admin/build
/webpack.config.js
/package.json
/package-lock.json
/vendor
LIST
cp -R "$JS/admin/build" "$STAGE/admin/build"
# Only this plugin loads the zip's autoloader, always inside WordPress, so its two autoloaded files can refuse direct
# access. In the Composer package they can't: a site's own autoloader loads them before WordPress starts.
for f in nfields bindings; do
	perl -0pi -e 's{// No ABSPATH guard:.*?\n\n}{defined( '"'ABSPATH'"' ) || exit;\n\n}s' "$STAGE/src/functions/$f.php"
	grep -q "^defined( 'ABSPATH' ) || exit;" "$STAGE/src/functions/$f.php" || { echo "No guard in $f.php." >&2; exit 1; }
done
# WordPress.org asks for the same guard in every file. Class files get theirs after the namespace line.
grep -rLE "ABSPATH" "$STAGE/src" --include='*.php' | while read -r f; do
	perl -0pi -e 's{^(namespace [^;]+;\n)}{$1\ndefined( '"'ABSPATH'"' ) || exit;\n}m' "$f"
	grep -q "ABSPATH" "$f" || { echo "No guard in $f." >&2; exit 1; }
	php -l "$f" >/dev/null || exit 1
done
( cd "$STAGE" && composer install --no-dev --no-interaction --optimize-autoloader --classmap-authoritative )
VERSION="$(sed -n 's/^ \* Version: *//p' "$ROOT/normalized-fields.php")"
README="$(sed -n 's/^Stable tag: *//p' "$ROOT/readme.txt")"
CONST="$(sed -n "s/^define( 'NFIELDS_VERSION', '\(.*\)' );/\1/p" "$ROOT/normalized-fields.php")"
if [ "$VERSION" != "$README" ] || [ "$VERSION" != "$CONST" ]; then
	echo "Versions differ: header $VERSION, NFIELDS_VERSION $CONST, readme.txt $README." >&2
	exit 1
fi
rm -f "$OUT/normalized-fields-$VERSION.zip"
( cd "$(dirname "$STAGE")" && zip -qr "$OUT/normalized-fields-$VERSION.zip" normalized-fields )
echo "Built $OUT/normalized-fields-$VERSION.zip"

#!/usr/bin/env bash
# Make the version Composer installs: a local tag v<version> on a commit that is HEAD plus the built admin scripts, which
# are not kept in the branch. Pushes nothing. Usage: bin/tag-composer.sh
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
[ -z "$(git status --porcelain --untracked-files=no)" ] || { echo "Commit your changes first." >&2; exit 1; }
VERSION="$(sed -n 's/^ \* Version: *//p' normalized-fields.php)"
! git rev-parse -q --verify "refs/tags/v$VERSION" >/dev/null || { echo "The tag v$VERSION exists." >&2; exit 1; }
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
bin/build-release.sh "$WORK"
unzip -q "$WORK/normalized-fields-$VERSION.zip" 'normalized-fields/admin/build/*' -d "$WORK"
export GIT_INDEX_FILE="$WORK/index"
git read-tree HEAD
( cd "$WORK/normalized-fields" && find admin/build -type f ) | while read -r f; do
	git update-index --add --cacheinfo "100644,$(git hash-object -w "$WORK/normalized-fields/$f"),$f"
done
COMMIT="$(git commit-tree "$(git write-tree)" -p HEAD -m "Version $VERSION with the built admin scripts")"
git tag -a "v$VERSION" -m "Version $VERSION" "$COMMIT"
echo "Tagged v$VERSION ($COMMIT). To publish it: git push origin v$VERSION"

#!/usr/bin/env bash
#
# Build the release zip for the WooCommerce.com Marketplace.
#
# Usage: bin/build-zip.sh [git-ref]      (default ref: HEAD)
#
# Output: dist/rentpilot.zip with a single root folder rentpilot/.
# Source is the tracked files of the ref (never the working tree), minus
# everything matched by the ref's .distignore, plus a fresh JS build in build/.
# The JS tooling files (package.json, package-lock.json, webpack.config.js) come
# from the ref; the working tree copies are used only for older refs that did
# not track them.

set -euo pipefail

SLUG='rentpilot'
REF="${1:-HEAD}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="$ROOT/dist"
ZIP="$DIST/$SLUG.zip"
BUILD_FILES=(booking-form.js booking-form.asset.php booking-form-editor.js booking-form-editor.asset.php style-booking-form.css)
FORBIDDEN=(.git .github .claude node_modules tests client docs notes bin vendor .env composer.json composer.lock package.json package-lock.json phpcs.xml CLAUDE.md CHECKLIST.md '*.map' '*.log' '*.zip')

die() { echo "ERROR: $*" >&2; exit 1; }
warn() { echo "WARNING: $*" >&2; }

for tool in git zip php npm find; do
	command -v "$tool" > /dev/null || die "$tool is required."
done

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
STAGE="$TMP/stage/$SLUG"
JS="$TMP/js"
mkdir -p "$STAGE" "$JS"

cd "$ROOT"
git rev-parse --verify --quiet "$REF^{commit}" > /dev/null || die "Unknown git ref: $REF"
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
	warn "The working tree has uncommitted changes; they are NOT in the zip (building $REF)."
fi

# 1. Tracked files of the ref.
echo "==> Exporting $REF"
git archive --format=tar "$REF" | tar -x -C "$STAGE"

# 2. JS build from a copy of the ref (client/ imports blocks/*/block.json).
echo "==> Building JS"
cp -R "$STAGE/." "$JS/"
for f in package.json package-lock.json webpack.config.js; do
	[ -f "$JS/$f" ] && continue
	[ -f "$ROOT/$f" ] || die "$f is missing from $REF and from the plugin folder."
	cp "$ROOT/$f" "$JS/"
done
# Always a clean install from package-lock.json: a symlinked local node_modules
# changes webpack module paths and so the output, which breaks reproducibility.
(cd "$JS" && npm ci --prefer-offline --no-audit --no-fund --loglevel=error)
(cd "$JS" && npm run --silent build > "$TMP/npm-build.log" 2>&1) || { cat "$TMP/npm-build.log" >&2; die "npm run build failed."; }
for f in "${BUILD_FILES[@]}"; do
	[ -s "$JS/build/$f" ] || die "build/$f was not produced."
done
mkdir -p "$STAGE/build"
(cd "$JS/build" && find . -type f ! -name '*.map' -exec cp --parents {} "$STAGE/build/" \;)
[ -f "$STAGE/build/index.php" ] || printf '<?php\n// Silence is golden.\n' > "$STAGE/build/index.php"
# The generated *.asset.php files only return an array; add the direct-access guard every
# shipped PHP file has (W6).
while IFS= read -r -d '' f; do
	grep -q "defined( 'ABSPATH' )" "$f" && continue
	sed -i "1s/^<?php[[:space:]]*/<?php\ndefined( 'ABSPATH' ) || exit;\n/" "$f"
	php -r 'define( "ABSPATH", "/" ); exit( is_array( include $argv[1] ) ? 0 : 1 );' "$f" || die "${f#"$STAGE"/} does not return an array after adding the guard."
done < <(find "$STAGE/build" -type f -name '*.asset.php' -print0)

# 3. Remove everything matched by .distignore (leading / = anchored at the root).
echo "==> Applying .distignore"
[ -f "$STAGE/.distignore" ] || die ".distignore is not tracked in $REF."
while IFS= read -r line || [ -n "$line" ]; do
	pat="${line%$'\r'}"
	pat="${pat#"${pat%%[![:space:]]*}"}"
	pat="${pat%"${pat##*[![:space:]]}"}"
	[ -z "$pat" ] || [ "${pat:0:1}" = '#' ] && continue
	pat="${pat%/}"
	if [ "${pat:0:1}" = '/' ]; then
		(cd "$STAGE" && shopt -s nullglob dotglob && for m in .$pat; do rm -rf -- "$m"; done)
	else
		find "$STAGE" -mindepth 1 -name "$pat" -prune -exec rm -rf -- {} +
	fi
done < "$STAGE/.distignore"

# 4. Version and header checks (WM2, WM3, WM5).
echo "==> Checking versions"
MAIN="$STAGE/$SLUG.php"
HEADER_VERSION="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([^[:space:]]*\).*/\1/p' "$MAIN" | head -n1)"
CONST_VERSION="$(sed -n "s/.*define([[:space:]]*'RENTPILOT_VERSION',[[:space:]]*'\([^']*\)'.*/\1/p" "$MAIN" | head -n1)"
README_VERSION="$(sed -n 's/^Stable tag:[[:space:]]*\([^[:space:]]*\).*/\1/p' "$STAGE/readme.txt" | head -n1)"
CHANGELOG_VERSION="$(sed -n 's/^[0-9]\{4\}-[0-9]\{2\}-[0-9]\{2\} - version \([^[:space:]]*\).*/\1/p' "$STAGE/changelog.txt" | head -n1)"
printf '    header=%s constant=%s readme=%s changelog=%s\n' "$HEADER_VERSION" "$CONST_VERSION" "$README_VERSION" "$CHANGELOG_VERSION"
[ -n "$HEADER_VERSION" ] || die "No Version: in the plugin header."
for v in "$CONST_VERSION" "$README_VERSION" "$CHANGELOG_VERSION"; do
	[ "$v" = "$HEADER_VERSION" ] || die "Version mismatch (see above)."
done
if sed -n '1,/\*\//p' "$MAIN" | grep -qE '^[[:space:]]*\*[[:space:]]*Woo:'; then
	die "The plugin header has a Woo: line; WooCommerce.com adds it on deploy."
fi

# 5. Sanity checks on the staged copy.
echo "==> Checking staged files"
LINT_ERRORS=0
while IFS= read -r -d '' f; do
	php -l "$f" > /dev/null 2> "$TMP/lint.log" || { cat "$TMP/lint.log" >&2; LINT_ERRORS=1; }
done < <(find "$STAGE" -type f -name '*.php' -print0)
[ "$LINT_ERRORS" -eq 0 ] || die "PHP syntax errors found."

while IFS= read -r -d '' d; do
	[ -f "$d/index.php" ] || warn "No index.php in ${d#"$STAGE"/} (W6)."
done < <(find "$STAGE" -mindepth 1 -type d -print0)

FOUND=""
for name in "${FORBIDDEN[@]}"; do
	FOUND+="$(find "$STAGE" -name "$name" -print)"$'\n'
done
FOUND="$(printf '%s' "$FOUND" | sed '/^$/d')"
[ -z "$FOUND" ] || die "Files that must not ship are staged:"$'\n'"$FOUND"

# 6. Zip.
mkdir -p "$DIST"
rm -f "$ZIP"
(cd "$TMP/stage" && zip -qrX "$ZIP" "$SLUG")

echo "==> Done"
echo "    Zip:     $ZIP"
echo "    Version: $HEADER_VERSION ($(git rev-parse --short "$REF"))"
echo "    Files:   $(find "$STAGE" -type f | wc -l)"
echo "    Size:    $(du -h "$ZIP" | cut -f1)"

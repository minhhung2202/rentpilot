#!/usr/bin/env bash
#
# Build the CodeCanyon (Envato) package from the WooCommerce.com zip.
#
# Usage: bin/build-envato.sh [git-ref]      (default ref: HEAD)
#
# Output: dist/envato/rentpilot-codecanyon.zip with:
#   rentpilot.zip    installable plugin (Envato flavour)
#   documentation/   user guide, developer and API reference (PDF)
#   licensing/       GPL-3.0 license text
#
# The Envato flavour is the same code as the WooCommerce.com build; only the
# Plugin URI (which points to woocommerce.com) is removed from the header.
# Set ENVATO_PLUGIN_URI to the CodeCanyon item URL once it exists.

set -euo pipefail

SLUG='rentpilot'
REF="${1:-HEAD}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$ROOT/dist/envato"
PACKAGE="$OUT/$SLUG-codecanyon.zip"
LICENSE_SRC="${GPL_LICENSE_FILE:-/usr/share/common-licenses/GPL-3}"

die() { echo "ERROR: $*" >&2; exit 1; }

"$ROOT/bin/build-zip.sh" "$REF"
[ -f "$ROOT/dist/$SLUG.zip" ] || die "dist/$SLUG.zip was not built."
[ -f "$LICENSE_SRC" ] || die "GPL-3.0 text not found at $LICENSE_SRC (set GPL_LICENSE_FILE)."

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

echo "==> Making the Envato flavour"
unzip -q "$ROOT/dist/$SLUG.zip" -d "$TMP/plugin"
MAIN="$TMP/plugin/$SLUG/$SLUG.php"
if [ -n "${ENVATO_PLUGIN_URI:-}" ]; then
	sed -i "s#^\( \* Plugin URI:[[:space:]]*\).*#\1${ENVATO_PLUGIN_URI}#" "$MAIN"
else
	sed -i '/^ \* Plugin URI:/d' "$MAIN"
fi
php -l "$MAIN" > /dev/null || die "Header edit broke $SLUG.php."
# The translation template carries the Plugin URI too.
POT="$TMP/plugin/$SLUG/languages/$SLUG.pot"
if [ -f "$POT" ]; then
	perl -0pi -e 's/#\. Plugin URI of the plugin\n(?:#:[^\n]*\n)?msgid "[^"]*"\nmsgstr ""\n\n//' "$POT"
	if [ -n "${ENVATO_PLUGIN_URI:-}" ]; then
		echo "    Note: the .pot has no Plugin URI entry; regenerate it to add $ENVATO_PLUGIN_URI."
	fi
fi
if grep -rqi 'woocommerce\.com' "$TMP/plugin/$SLUG"; then
	die "The Envato build still mentions woocommerce.com:"$'\n'"$(grep -rli 'woocommerce\.com' "$TMP/plugin/$SLUG")"
fi

echo "==> Packaging"
PKG="$TMP/package"
mkdir -p "$PKG/documentation" "$PKG/licensing"
(cd "$TMP/plugin" && zip -qrX "$PKG/$SLUG.zip" "$SLUG")
for doc in user-guide developer-reference api-reference; do
	git -C "$ROOT" show "$REF:docs/pdf/$SLUG-$doc.pdf" > "$PKG/documentation/$SLUG-$doc.pdf" \
		|| die "docs/pdf/$SLUG-$doc.pdf is not tracked in $REF."
done
cp "$LICENSE_SRC" "$PKG/licensing/GPL-3.0.txt"
cat > "$PKG/licensing/README.txt" << 'EOF'
RentPilot – Rental System for WooCommerce is released under the GNU General
Public License version 3 or later (GPL-3.0-or-later). The full text is in
GPL-3.0.txt. The PHP code and integrated HTML are GPL; this applies to every
file in rentpilot.zip.
EOF

mkdir -p "$OUT"
rm -f "$PACKAGE"
(cd "$PKG" && zip -qrX "$PACKAGE" .)

echo "==> Done"
echo "    Package: $PACKAGE ($(du -h "$PACKAGE" | cut -f1))"
unzip -l "$PACKAGE" | sed 's/^/    /'

#!/usr/bin/env bash
# Build an installable WordPress plugin ZIP: dist/skelstem-brokerage-os-<version>.zip
# Usage: bin/build-zip.sh
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SLUG="skelstem-brokerage-os"
VERSION="$(tr -d '\r' < "$ROOT/$SLUG.php" | sed -n "s/^define( 'SKELSTEM_VERSION', '\([^']*\)' );/\1/p")"
HEADER_VERSION="$(sed -n 's/^ \* Version: *//p' "$ROOT/$SLUG.php" | tr -d '[:space:]')"

if [ -z "$VERSION" ] || [ "$VERSION" != "$HEADER_VERSION" ]; then
  echo "Version mismatch: constant='$VERSION' header='$HEADER_VERSION'" >&2
  exit 1
fi

# Every asset the PHP enqueues must exist, or the release ships unstyled.
missing=0
while read -r asset; do
  [ -f "$ROOT/$asset" ] || { echo "Missing asset: $asset" >&2; missing=1; }
done < <(grep -rhoE "assets/(css|js)/[A-Za-z0-9_.-]+" "$ROOT/includes" | sort -u)
[ "$missing" -eq 0 ] || exit 1

if command -v php >/dev/null; then
  while IFS= read -r -d '' f; do
    php -l "$f" >/dev/null || { echo "PHP syntax error: $f" >&2; exit 1; }
  done < <(find "$ROOT" -name '*.php' -not -path '*/.git/*' -not -path '*/dist/*' -print0)
fi

if grep -q "__SKELSTEM_RELEASE_PUBLIC_KEY__" "$ROOT/includes/licensing/class-updater.php" && [ "${DEV_BUILD:-0}" != "1" ]; then
  echo "Release key placeholder still in class-updater.php. Run bin/release-signing.php init and embed the public key, or set DEV_BUILD=1 for a test build." >&2
  exit 1
fi

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
mkdir -p "$STAGE/$SLUG"
tar -C "$ROOT" --exclude-from="$ROOT/.distignore" -cf - . | tar -C "$STAGE/$SLUG" -xf -

mkdir -p "$ROOT/dist"
OUT="$ROOT/dist/$SLUG-$VERSION.zip"
rm -f "$OUT"
(cd "$STAGE" && zip -qr "$OUT" "$SLUG")
echo "Built $OUT"

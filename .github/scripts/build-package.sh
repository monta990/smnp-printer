#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
OUTPUT_DIR="${1:-$ROOT/dist}"

if ! command -v zip >/dev/null 2>&1 || ! command -v unzip >/dev/null 2>&1; then
    echo "The zip and unzip utilities are required to build the deployment package." >&2
    exit 2
fi

VERSION="$(sed -nE "s/^const APP_VERSION = '([0-9]+\\.[0-9]+\\.[0-9]+)';$/\\1/p" "$ROOT/app/bootstrap.php" | head -n 1)"
if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Could not determine a valid APP_VERSION from app/bootstrap.php." >&2
    exit 2
fi

SCHEMA_TARGET="$(sed -nE 's/^const APP_SCHEMA_TARGET = ([0-9]+);$/\1/p' "$ROOT/app/bootstrap.php" | head -n 1)"
if [[ ! "$SCHEMA_TARGET" =~ ^[0-9]+$ ]]; then
    echo "Could not determine a valid APP_SCHEMA_TARGET from app/bootstrap.php." >&2
    exit 2
fi

SCHEMA_ID="$(printf '%03d' "$SCHEMA_TARGET")"
shopt -s nullglob
TARGET_MIGRATIONS=( "$ROOT/database/migrations/$SCHEMA_ID"_*.php )
if [[ "${#TARGET_MIGRATIONS[@]}" -ne 1 ]]; then
    echo "Expected exactly one migration for APP_SCHEMA_TARGET $SCHEMA_ID; found ${#TARGET_MIGRATIONS[@]}." >&2
    exit 1
fi
TARGET_MIGRATION="$(basename "${TARGET_MIGRATIONS[0]}")"

PACKAGE_NAME="SMNP-Printer-$VERSION"
mkdir -p "$OUTPUT_DIR"
OUTPUT_DIR="$(cd "$OUTPUT_DIR" && pwd)"
ARCHIVE="$OUTPUT_DIR/$PACKAGE_NAME.zip"

WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT
STAGE="$WORK_DIR/$PACKAGE_NAME"
mkdir -p "$STAGE/storage"

# Explicit allowlist: only runtime application files and operator documentation
# are shipped. Tests, CI, development notes, local databases and secrets are excluded.
for directory in app bin database public scripts; do
    if [[ ! -d "$ROOT/$directory" ]]; then
        echo "Required package directory is missing: $directory" >&2
        exit 1
    fi
    cp -a "$ROOT/$directory" "$STAGE/$directory"
done

for file in README.md CHANGELOG.md logo.png; do
    if [[ ! -f "$ROOT/$file" ]]; then
        echo "Required package document is missing: $file" >&2
        exit 1
    fi
    cp -a "$ROOT/$file" "$STAGE/$file"
done

if [[ ! -f "$ROOT/storage/README.txt" ]]; then
    echo "storage/README.txt is required to explain runtime data protection." >&2
    exit 1
fi
cp -a "$ROOT/storage/README.txt" "$STAGE/storage/README.txt"
rm -f "$ARCHIVE"
(
    cd "$WORK_DIR"
    zip -q -r "$ARCHIVE" "$PACKAGE_NAME"
)

unzip -tqq "$ARCHIVE"

entries="$(unzip -Z1 "$ARCHIVE")"
required_entries=(
    "$PACKAGE_NAME/app/bootstrap.php"
    "$PACKAGE_NAME/app/integrations.php"
    "$PACKAGE_NAME/bin/glpi-auto-sync.php"
    "$PACKAGE_NAME/database/migrations/$TARGET_MIGRATION"
    "$PACKAGE_NAME/public/index.php"
    "$PACKAGE_NAME/public/web.config"
    "$PACKAGE_NAME/scripts/install-glpi-auto-sync-task.ps1"
    "$PACKAGE_NAME/scripts/uninstall-glpi-auto-sync-task.ps1"
    "$PACKAGE_NAME/storage/README.txt"
    "$PACKAGE_NAME/README.md"
    "$PACKAGE_NAME/CHANGELOG.md"
    "$PACKAGE_NAME/logo.png"
)

for entry in "${required_entries[@]}"; do
    if ! grep -Fqx "$entry" <<<"$entries"; then
        echo "Required package file is missing from ZIP: $entry" >&2
        exit 1
    fi
done

if grep -E '(^|/)(\.github|tests)(/|$)|(^|/)(DEVELOPMENT_RULES|HANDOFF|VALIDATION)\.md$|(^|/)storage/.*(\.sqlite([-.].*)?$|\.application-key$|\.lock$|\.env$)' <<<"$entries"; then
    echo "The ZIP contains development files, runtime data or secrets." >&2
    exit 1
fi

if [[ "$(grep -c "^$PACKAGE_NAME/storage/README.txt$" <<<"$entries")" -ne 1 ]]; then
    echo "The ZIP storage directory must contain only its safety README." >&2
    exit 1
fi

printf 'Package created and verified: %s\n' "$ARCHIVE"
printf 'Version: %s\n' "$VERSION"
printf 'Files: %s\n' "$(wc -l <<<"$entries" | tr -d ' ')"
printf 'Size: %s bytes\n' "$(wc -c < "$ARCHIVE" | tr -d ' ')"

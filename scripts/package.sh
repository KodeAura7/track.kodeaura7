#!/usr/bin/env bash
# Build a zip of the tracker for upload to Hostinger.
# Usage: scripts/package.sh [output-dir]   (default: ./dist)
# Excludes secrets, git data, design mockups, tests and local files. Deploys nothing.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT_DIR="${1:-$ROOT/dist}"
STAMP="$(date +%Y%m%d-%H%M%S)"
ZIP="$OUT_DIR/tracker-$STAMP.zip"

command -v zip >/dev/null || { echo "zip is not installed." >&2; exit 1; }
mkdir -p "$OUT_DIR"

cd "$ROOT"
zip -r -q "$ZIP" . \
  -x "app/config.php" \
  -x ".git/*" ".git" ".gitignore" \
  -x "design/*" \
  -x "tests/*" \
  -x "dist/*" \
  -x "storage/*" \
  -x "node_modules/*" \
  -x "*.log" "*.DS_Store" ".env" ".env.*"

# Safety check: refuse to hand over a zip that contains secrets.
if unzip -l "$ZIP" | grep -Eq ' (app/config\.php|\.git/|design/)'; then
  rm -f "$ZIP"; echo "ERROR: zip contained excluded files; removed." >&2; exit 1
fi

echo "Created: $ZIP"
unzip -l "$ZIP" | tail -1

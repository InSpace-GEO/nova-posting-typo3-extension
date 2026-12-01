#!/usr/bin/env bash
# Builds the classic-mode release ZIP (nova_publishing_<version>.zip) from a git ref and
# audits it. The ZIP holds exactly what Composer installs: `git archive` honours the
# export-ignore rules in .gitattributes (no poc/, Tests/, tools/, CI files).
# Usage: tools/package.sh [git-ref]   (default HEAD) → prints the ZIP path
set -euo pipefail
cd "$(dirname "$0")/.."

ref="${1:-HEAD}"
version="$(git show "$ref:ext_emconf.php" | sed -nE "s/.*'version' => '([0-9]+\.[0-9]+\.[0-9]+)'.*/\1/p")"
[ -n "$version" ] || { echo "No version in ext_emconf.php" >&2; exit 1; }

mkdir -p dist
zip="dist/nova_publishing_${version}.zip"
rm -f "$zip"
git archive --format=zip --output "$zip" "$ref"

# --- audit: required files present, nothing internal or secret inside ------------------
list="$(unzip -Z1 "$zip")"
for required in ext_emconf.php composer.json LICENSE.txt Classes/ Configuration/Services.yaml; do
    grep -qx -- "$required" <<<"$list" || grep -q -- "^$required" <<<"$list" \
        || { echo "Missing in ZIP: $required" >&2; exit 1; }
done
if grep -E '^(poc|Tests|tools|\.github|docs)/|\.env|\.pem$|\.key$|composer\.lock' <<<"$list"; then
    echo "Forbidden path in ZIP (above)" >&2; exit 1
fi
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
unzip -q "$zip" -d "$tmp"
if grep -rniE 'BRAINSTORM|@inspace\.io|BEGIN [A-Z ]*PRIVATE KEY|/Users/|ghp_[A-Za-z0-9]{20,}|sk-[A-Za-z0-9]{20,}' "$tmp"; then
    echo "Forbidden content in ZIP (above)" >&2; exit 1
fi
echo "$zip"

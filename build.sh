#!/usr/bin/env bash
# Crea dist/casa-volterra-manager.zip con la cartella casa-volterra-manager/ dentro,
# senza test e file di sviluppo. Uso: bash build.sh
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
OUT="$HERE/dist"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/casa-volterra-manager" "$OUT"
cd "$HERE"
tar --exclude='./dist' --exclude='./tests' --exclude='./.github' --exclude='./.git' \
    --exclude='./build.sh' --exclude='./.gitignore' --exclude='*.zip' -cf - . | tar -xf - -C "$TMP/casa-volterra-manager"
rm -f "$OUT/casa-volterra-manager.zip"
(cd "$TMP" && zip -qr "$OUT/casa-volterra-manager.zip" casa-volterra-manager)
echo "Creato $OUT/casa-volterra-manager.zip"

#!/usr/bin/env bash
set -euo pipefail

: "${1:?Pass an archive path outside the repository}"
ARCHIVE="$1"
PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
ARCHIVE_DIR="$(cd "$(dirname "$ARCHIVE")" && pwd -P)"
[[ "$ARCHIVE_DIR" != "$PROJECT_DIR" && "$ARCHIVE_DIR" != "$PROJECT_DIR/"* ]] || { echo "Archive must be outside the repository."; exit 1; }

cd "$PROJECT_DIR"
test -f public/build/manifest.json
test -f vendor/autoload.php
revision="$(git rev-parse HEAD)"
source_timestamp="$(git show -s --format=%ct "$revision")"
printf '%s\n' "$revision" > .release-revision
trap 'rm -f .release-revision' EXIT
tar --sort=name --mtime="@$source_timestamp" --owner=0 --group=0 --numeric-owner -czf "$ARCHIVE" \
  --exclude='bootstrap/cache/*.php' \
  --exclude='bootstrap/cache/views' \
  --exclude='public/hot' \
  --exclude='public/storage' \
  --exclude='public/fonts-manifest.dev.json' \
  --exclude='*.sqlite' \
  --exclude='*.sqlite-*' \
  app bootstrap config database public resources routes vendor \
  scripts/http-health.sh scripts/runtime-health.php .release-revision \
  artisan composer.json composer.lock package.json package-lock.json
(
  cd "$ARCHIVE_DIR"
  sha256sum "$(basename "$ARCHIVE")" > "$(basename "$ARCHIVE").sha256"
)

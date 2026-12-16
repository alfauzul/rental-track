#!/usr/bin/env bash
# Build rental-track-cpanel.zip: the Laravel app with its PHP libraries included,
# ready to upload through cPanel File Manager (shared hosting has no Composer or SSH).
# Needs PHP 8.3+, Composer and zip on the machine that runs it.
set -euo pipefail
here="$(cd "$(dirname "$0")/../.." && pwd)"
out="${1:-$here/rental-track-cpanel.zip}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

rsync -a --exclude vendor --exclude .env --exclude 'storage/logs/*' --exclude 'storage/framework/sessions/*' \
  --exclude 'storage/framework/views/*' --exclude 'storage/framework/cache/data/*' --exclude tests \
  --exclude phpunit.xml --exclude .phpunit.result.cache "$here/web/" "$work/rentaltrack/"
(cd "$work/rentaltrack" && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --quiet)
# Packages fetched from source carry their own git history; it is not needed on the server.
find "$work/rentaltrack/vendor" -name .git -type d -prune -exec rm -rf {} +
cp "$here/database/schema.sql" "$work/rentaltrack/schema.sql"
rm -f "$out"
(cd "$work" && zip -qr "$out" rentaltrack)
echo "Built $out"

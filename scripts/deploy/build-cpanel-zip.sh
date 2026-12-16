#!/usr/bin/env bash
# Build rental-track-cpanel.zip for Exabytes shared cPanel hosting (no SSH, no Composer there).
#
# The zip holds two folders, to extract in the cPanel home folder:
#   rentaltrack/          the app code, settings (.env) and PHP libraries: kept outside the website
#   public_html/rental/   the web entry point, served at https://www.boom-lift.com.my/rental
#
# Usage: scripts/deploy/build-cpanel-zip.sh [output.zip] [web-folder-name]
# Needs PHP 8.2+, Composer, rsync and zip on the machine that runs it.
set -euo pipefail
here="$(cd "$(dirname "$0")/../.." && pwd)"
out="${1:-$here/rental-track-cpanel.zip}"
sub="${2:-rental}"
webroot="${WEB_ROOT:-public_html}"   # Plesk hosting calls it httpdocs: WEB_ROOT=httpdocs
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

rsync -a --exclude vendor --exclude .env --exclude 'storage/logs/*' --exclude 'storage/framework/sessions/*' \
  --exclude 'storage/framework/views/*' --exclude 'storage/framework/cache/data/*' --exclude tests \
  --exclude phpunit.xml --exclude .phpunit.result.cache "$here/web/" "$work/rentaltrack/"
(cd "$work/rentaltrack" && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --quiet)
# Packages fetched from source carry their own git history; it is not needed on the server.
find "$work/rentaltrack/vendor" -name .git -type d -prune -exec rm -rf {} +
cp "$here/database/schema.sql" "$work/rentaltrack/schema.sql"

# Web entry point in public_html/<sub>, pointing back to ~/rentaltrack (two folders up).
mkdir -p "$work/$webroot"
mv "$work/rentaltrack/public" "$work/$webroot/$sub"
sed -i.bak "s#__DIR__.'/../#__DIR__.'/../../rentaltrack/#g" "$work/$webroot/$sub/index.php"
rm "$work/$webroot/$sub/index.php.bak"
grep -q "rentaltrack/vendor/autoload.php" "$work/$webroot/$sub/index.php"

rm -f "$out"
(cd "$work" && zip -qr "$out" rentaltrack "$webroot")
echo "Built $out"

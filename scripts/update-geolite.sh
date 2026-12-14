#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
output="${1:-${GEOLITE_OUTPUT:-$root/uploads/GeoLite2-City.mmdb}}"

key="${MAXMIND_LICENSE_KEY:-}"
if [ -z "$key" ] && [ -f "$root/.env" ]; then
    key="$(grep -m1 '^MAXMIND_LICENSE_KEY=' "$root/.env" | cut -d= -f2- | tr -d '\r' | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//")"
fi

if [ -z "$key" ]; then
    cat >&2 <<'MESSAGE'
A MaxMind license key is required.

Set MAXMIND_LICENSE_KEY in .env (or export it) and run this command again:
  MAXMIND_LICENSE_KEY=your-key npm run geolite:update

Create or manage keys at https://www.maxmind.com/en/accounts/current/license-key
MESSAGE
    exit 1
fi

for command in curl tar; do
    if ! command -v "$command" >/dev/null 2>&1; then
        echo "Missing required command: $command" >&2
        exit 1
    fi
done

temporary="$(mktemp -d "${TMPDIR:-/tmp}/linkpilot-geolite.XXXXXXXX")"
cleanup() { rm -rf "$temporary"; }
trap cleanup EXIT

echo "Downloading the current GeoLite2 City database..."
curl --fail --location --silent --show-error --retry 3 --retry-delay 2 --connect-timeout 20 \
    --output "$temporary/City.tar.gz" \
    --get \
    --data-urlencode 'edition_id=GeoLite2-City' \
    --data-urlencode "license_key=$key" \
    --data-urlencode 'suffix=tar.gz' \
    'https://download.maxmind.com/app/geoip_download'

if ! tar -tzf "$temporary/City.tar.gz" | grep 'GeoLite2-City.mmdb$' >/dev/null; then
    echo "The download did not contain GeoLite2-City.mmdb." >&2
    exit 1
fi

tar -xzf "$temporary/City.tar.gz" -C "$temporary"
source_file="$(find "$temporary" -type f -name 'GeoLite2-City.mmdb' -print -quit)"
if [ -z "$source_file" ] || [ ! -s "$source_file" ]; then
    echo "The extracted GeoLite2-City.mmdb is missing or empty." >&2
    exit 1
fi

mkdir -p "$(dirname "$output")"
install -m 0644 "$source_file" "$output.tmp.$$"
mv -f "$output.tmp.$$" "$output"

echo "Updated $output ($(du -h "$output" | cut -f1))."
echo "GeoIP data is licensed by MaxMind; do not commit or redistribute the database."

#!/usr/bin/env bash
set -euo pipefail

# Optional overrides exist so a disposable proof can pre-seed Composer and npm caches.
COMPOSER="${COMPOSER:-composer}"
NPM="${NPM:-npm}"

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
version="$(php -r 'require $argv[1]; echo App\Services\Installation\ReleaseManifest::VERSION;' -- "$root/app/Services/Installation/ReleaseManifest.php")"
output="${1:-$root/dist/linkpilot-$version-codecanyon.zip}"
build_assets="${LINKPILOT_BUILD_ASSETS:-}"
work="$(mktemp -d "${TMPDIR:-/tmp}/linkpilot-release.XXXXXXXX")"
app="$work/linkpilot"

cleanup() { rm -rf "$work"; }
trap cleanup EXIT

manifest_paths() {
    php -r 'require $argv[1]; echo implode("\0", App\Services\Installation\ReleaseManifest::sourcePaths());' -- "$root/app/Services/Installation/ReleaseManifest.php"
}

copy_allowlisted_source() {
    local paths=()
    mapfile -d '' -t paths < <(manifest_paths)
    for path in "${paths[@]}"; do
        if [ ! -e "$root/$path" ]; then
            echo "Missing allowlisted release path: $path" >&2
            exit 1
        fi
        if [ "$path" = "documentation" ]; then
            continue
        fi
        mkdir -p "$(dirname "$app/$path")"
        cp -a --reflink=auto "$root/$path" "$app/$path"
    done
    rm -rf "$app/resources/js/routes" "$app/resources/js/actions" "$app/resources/js/wayfinder" \
        "$app/resources/js/testing"
    find "$app/resources/js" -type f \( -name '*.test.ts' -o -name '*.test.tsx' \) -delete
}

copy_runtime_template() {
    cat > "$app/.env.example" <<'ENV'
APP_NAME=LinkPilot
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=https://links.example.com
INERTIA_SSR_ENABLED=false
LINKPILOT_DEFAULT_HOSTS=
APP_TIMEZONE=UTC
APP_LOCALE=en
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=en_US
APP_MAINTENANCE_DRIVER=file
BCRYPT_ROUNDS=12
LOG_CHANNEL=stack
LOG_STACK=single
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=warning
DB_CONNECTION=sqlite
DB_DATABASE=storage/app/private/linkpilot.sqlite
SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=database
CACHE_STORE=database
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=
AWS_USE_PATH_STYLE_ENDPOINT=false
VITE_APP_NAME="${APP_NAME}"
# Optional MaxMind key used only by `npm run geolite:update`.
MAXMIND_LICENSE_KEY=
ANALYTICS_GEOIP_DATABASE=
ANALYTICS_HASH_KEY=
ANALYTICS_HASH_KEY_VERSION=v1
PUBLIC_PRIVACY_URL=
LINKPILOT_MEDIA_DISK=local
CONTENT_MEDIA_RETENTION_DAYS=365
ANALYTICS_RETENTION_DAYS=365
ENV
    chmod 0640 "$app/.env.example"
}

prepare_build_runtime() {
    mkdir -p "$app/bootstrap/cache" "$app/storage/app/private" "$app/storage/framework/cache/data" \
        "$app/storage/framework/sessions" "$app/storage/framework/views" "$app/storage/logs" "$app/database"
    touch "$app/database/release-build.sqlite"
    export APP_KEY="base64:$(node -e 'console.log(require("crypto").randomBytes(32).toString("base64"))')" \
        APP_ENV="${APP_ENV:-production}" APP_URL="${APP_URL:-http://localhost}" DB_CONNECTION=sqlite \
        DB_DATABASE="$app/database/release-build.sqlite" CACHE_STORE="${CACHE_STORE:-array}" SESSION_DRIVER=file \
        INERTIA_SSR_ENABLED=false LOG_CHANNEL="${LOG_CHANNEL:-stderr}" LARAVEL_BYPASS_ENV_CHECK=1
}

remove_build_runtime() {
    rm -f "$app/database/release-build.sqlite" "$app/public/hot" "$app/public/fonts-manifest.dev.json"
    rm -rf "$app/bootstrap/cache/"* "$app/storage/framework/cache/data/"* \
        "$app/storage/framework/sessions/"* "$app/storage/framework/views/"* "$app/storage/logs/"*
    rm -rf "$app/resources/js/actions" "$app/resources/js/routes" "$app/resources/js/wayfinder" \
        "$app/resources/js/testing" "$app/database/factories" "$app/database/seeders" "$app/node_modules"
    find "$app/resources/js" -type f \( -name '*.test.ts' -o -name '*.test.tsx' \) -delete
}

mkdir -p "$app" "$work/documentation"
copy_allowlisted_source
cp "$root/documentation/index.html" "$work/documentation/index.html"
cp "$root/documentation/THIRD_PARTY_NOTICES.txt" "$work/documentation/THIRD_PARTY_NOTICES.txt"
cp "$root/documentation/THIRD_PARTY_NOTICES.md" "$work/documentation/THIRD_PARTY_NOTICES.md"
cp "$root/documentation/MAP_DATA_POLICY.md" "$work/documentation/MAP_DATA_POLICY.md"
copy_runtime_template
prepare_build_runtime
"$COMPOSER" --working-dir="$app" install --no-dev --no-interaction --prefer-dist --optimize-autoloader
"$COMPOSER" --working-dir="$app" check-platform-reqs --no-dev
if [ -n "$build_assets" ]; then
    mkdir -p "$app/public/build"
    cp -a --reflink=auto "$build_assets/." "$app/public/build/"
else
    (cd "$app" && "$NPM" ci --no-audit --no-fund && "$NPM" run build)
fi
remove_build_runtime
node - "$app/package.json" <<'NODE'
const fs = require("fs");
const file = process.argv[2];
const pkg = JSON.parse(fs.readFileSync(file, "utf8"));
if (pkg.scripts) {
    delete pkg.scripts["build:zip"];
    delete pkg.scripts["package:codecanyon"];
}
fs.writeFileSync(file, `${JSON.stringify(pkg, null, 4)}\n`);
NODE
find "$app/vendor" -type d -name tests -prune -exec rm -rf {} +
find "$app/vendor" -mindepth 3 -maxdepth 3 -name '.git*' -prune -exec rm -rf {} +
find "$app" -maxdepth 2 -type l -delete
for required in public/index.php public/.htaccess public/build/manifest.json public/build/licenses.json \
    vendor/autoload.php composer.lock package-lock.json storage/app/private; do
    if [ ! -e "$app/$required" ]; then
        echo "Release is missing $required" >&2
        exit 1
    fi
done
node - "$app" <<'NODE'
const fs = require("fs");
const path = require("path");
const app = path.resolve(process.argv[2]);
const manifest = JSON.parse(fs.readFileSync(path.join(app, "public/build/manifest.json"), "utf8"));
const missing = [];
for (const [key, entry] of Object.entries(manifest)) {
    for (const file of [entry.file, ...(entry.css ?? []), ...(entry.assets ?? [])]) {
        if (!fs.existsSync(path.join(app, "public/build", file))) missing.push(`${key}: ${file}`);
    }
}
if (missing.length) throw new Error(`Missing build assets:\n${missing.join("\n")}`);
NODE

for forbidden in .env public/hot public/fonts-manifest.dev.json storage/app/private/installer.key \
    storage/app/private/installation.complete bootstrap/cache/config.php bootstrap/cache/routes-v7.php \
    node_modules tests database/seeders bootstrap/ssr .agents .claude .git THIRD_PARTY_NOTICES.txt; do
    if [ -e "$app/$forbidden" ]; then
        echo "Release unexpectedly contains $forbidden" >&2
        exit 1
    fi
done

mkdir -p "$(dirname "$output")"
rm -f "$output"
for delivered in documentation/index.html documentation/THIRD_PARTY_NOTICES.md documentation/THIRD_PARTY_NOTICES.txt documentation/MAP_DATA_POLICY.md; do
    if [ ! -s "$work/$delivered" ]; then
        echo "Release is missing $delivered" >&2
        exit 1
    fi
done
(cd "$work" && zip -qr "$output" linkpilot documentation -x 'linkpilot/storage/logs/*')
echo "Buyer archive: $output"

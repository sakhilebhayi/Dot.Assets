#!/bin/sh
# Load check (P12): builds a throwaway SQLite database, seeds a LARGE register in bulk, turns on the production caches, then times the
# pages, search, reports and API that matter and prints milliseconds, query counts and rows.
#
#   sh tests/Support/perf.sh [assets=100000] [audit=100000]
#
# Same safety as signed-in-smoke.sh: DB_* and the drivers are forced for this run only, nothing real is touched, the caches live under the throwaway directory and go with it.
set -u
cd "$(dirname "$0")/../.."

WORK=$(mktemp -d)

# The framework's caches (config, routes, events, services, packages) are written under the throwaway directory, never into bootstrap/cache: a run of this script
# beside a test run (or another script) can then no longer swap the cached config under it (EA review F4, which saw 419s in a concurrent run).
mkdir -p "$WORK/cache"
export APP_CONFIG_CACHE="$WORK/cache/config.php" APP_ROUTES_CACHE="$WORK/cache/routes-v7.php" APP_EVENTS_CACHE="$WORK/cache/events.php"
export APP_SERVICES_CACHE="$WORK/cache/services.php" APP_PACKAGES_CACHE="$WORK/cache/packages.php"
export PERF_ASSETS="${1:-100000}" PERF_AUDIT="${2:-100000}"
export APP_ENV=production APP_DEBUG=false APP_URL=https://assets.perf.test TRUSTED_HOSTS=
export DB_CONNECTION=sqlite DB_DATABASE="$WORK/perf.sqlite" DB_URL=
export SESSION_DRIVER=array CACHE_STORE=array QUEUE_CONNECTION=sync MAIL_MAILER=array BROADCAST_CONNECTION=log
export FILESYSTEM_DISK=local LOG_CHANNEL=stderr LOG_LEVEL=error
export INFODOT_SERVICE_SECRET=
touch "$DB_DATABASE"

STUB_BUILD=""
if [ ! -f public/build/manifest.json ]; then
    STUB_BUILD=1
    mkdir -p public/build
    printf '%s' '{"resources/css/app.css":{"file":"assets/app.css","src":"resources/css/app.css","isEntry":true},"resources/js/app.js":{"file":"assets/app.js","src":"resources/js/app.js","isEntry":true}}' > public/build/manifest.json
fi

cleanup() {
    php artisan optimize:clear >/dev/null 2>&1
    rm -rf "$WORK"
    if [ -n "$STUB_BUILD" ]; then rm -f public/build/manifest.json; rmdir public/build 2>/dev/null; fi
}
trap cleanup EXIT INT TERM

php artisan optimize:clear >/dev/null 2>&1 || exit 1
php artisan migrate --force >/dev/null || exit 1
php -d memory_limit=2G tests/Support/perf-seed.php || exit 1
php artisan route:cache && php artisan config:cache && php artisan event:cache || exit 1
php -d memory_limit=2G tests/Support/perf.php

#!/bin/sh
# Signed-in smoke check with the production caches on (R-43).
#
#   sh tests/Support/signed-in-smoke.sh
#
# Builds a throwaway SQLite database, runs `php artisan route:cache && config:cache && event:cache` (what every deploy
# does), opens every page as the right person and compares the answer, then removes the caches again. It never touches
# your real database: DB_* and the session/cache/queue/mail drivers are forced for this run only, and the caches are written under the
# throwaway directory and deleted on exit. APP_ENV=production, so a debug page can never hide a failure and APP_URL's host is the only Host the app answers for
# (trustHosts).
set -u
cd "$(dirname "$0")/../.."

WORK=$(mktemp -d)

# The framework's caches (config, routes, events, services, packages) are written under the throwaway directory, never into bootstrap/cache: a run of this script
# beside a test run (or another script) can then no longer swap the cached config under it (EA review F4, which saw 419s in a concurrent run).
mkdir -p "$WORK/cache"
export APP_CONFIG_CACHE="$WORK/cache/config.php" APP_ROUTES_CACHE="$WORK/cache/routes-v7.php" APP_EVENTS_CACHE="$WORK/cache/events.php"
export APP_SERVICES_CACHE="$WORK/cache/services.php" APP_PACKAGES_CACHE="$WORK/cache/packages.php"
export APP_ENV=production APP_DEBUG=false APP_URL=https://assets.smoke.test TRUSTED_HOSTS=
export DB_CONNECTION=sqlite DB_DATABASE="$WORK/smoke.sqlite" DB_URL=
export SESSION_DRIVER=array CACHE_STORE=array QUEUE_CONNECTION=sync MAIL_MAILER=array BROADCAST_CONNECTION=log
export FILESYSTEM_DISK=local LOG_CHANNEL=stderr LOG_LEVEL=error
export INFODOT_SERVICE_SECRET=
touch "$DB_DATABASE"

# The guest layouts use @vite(), which needs a build manifest. A deploy builds the real one; this check only needs the
# pages to render, so when there is no build a stand-in manifest is written for the run and removed again.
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
php artisan route:cache && php artisan config:cache && php artisan event:cache || exit 1
php tests/Support/signed-in-smoke.php

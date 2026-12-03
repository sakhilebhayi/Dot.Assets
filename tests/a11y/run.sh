#!/bin/sh
# Rendered accessibility sweep.
#
#   npm run build && sh tests/a11y/run.sh
#
# Builds a throwaway SQLite database with one demo person, serves the app with `php artisan serve`, and runs tests/a11y/sweep.mjs (Playwright +
# axe-core, WCAG 2.2 A/AA) over the guest and signed-in pages at 1440, 768 and 390 px wide, in light and dark.
# Exits non-zero when any serious or critical violation is found. Your own database, .env and caches are never used:
# DB_* and the drivers are forced for this run only. APP_ENV=local with ASSETS_DEV_ROUTES=true so the local-only
# /dev/login route exists (it signs in as the demo person); neither is ever set in production.
# Options (environment): A11Y_REPORT=path.json (full results), A11Y_SCREENSHOTS=dir (one full-page PNG per state), A11Y_WIDTHS=1440,768,390, A11Y_THEMES=light,dark, A11Y_CMD (see the end).
set -eu
cd "$(dirname "$0")/../.."

if [ -f bootstrap/cache/config.php ]; then
    echo "A cached config (bootstrap/cache/config.php) would override this run's settings. Run: php artisan config:clear" >&2
    exit 2
fi
if [ ! -f public/build/manifest.json ]; then
    echo "No asset build. Run: npm run build" >&2
    exit 2
fi

WORK=$(mktemp -d)
PIDS=""
cleanup() {
    for pid in $PIDS; do kill "$pid" 2>/dev/null || true; done
    rm -rf "$WORK"
}
trap cleanup EXIT INT TERM

export APP_ENV=local ASSETS_DEV_ROUTES=true APP_DEBUG=false
export DB_CONNECTION=sqlite DB_URL= DB_HOST= DB_PORT= DB_USERNAME= DB_PASSWORD=
export SESSION_DRIVER=file CACHE_STORE=array QUEUE_CONNECTION=sync MAIL_MAILER=array BROADCAST_CONNECTION=log
export LOG_CHANNEL=stderr LOG_LEVEL=error FILESYSTEM_DISK=local INFODOT_SERVICE_SECRET=
export PHP_CLI_SERVER_WORKERS=4

db="$WORK/a11y.sqlite"
touch "$db"
export DB_DATABASE="$db"
php artisan migrate --force >/dev/null
php artisan tinker --execute '$u = App\Models\User::factory()->withPersonalTeam()->create(["name" => "Demo Person", "email" => "demo@assets-demo.test"]); $u->forceFill(["email_verified_at" => now()])->save();' >/dev/null

# A company with an administrator, a colleague who holds no role, and a small register (the same seed the signed-in smoke uses), so the register screens render with real rows.
php artisan tinker --execute '$p = (new Tests\Support\SignedInSmoke)->seed(); $p["admin"]->forceFill(["email" => "admin@assets-demo.test"])->save(); $p["norole"]->forceFill(["email" => "newcomer@assets-demo.test"])->save();' >/dev/null

APP_URL="http://127.0.0.1:9311" php artisan serve --host=127.0.0.1 --port=9311 >"$WORK/serve.log" 2>&1 &
PIDS="$PIDS $!"
i=0
until curl -fs -o /dev/null "http://127.0.0.1:9311/up"; do
    i=$((i + 1))
    if [ "$i" -gt 60 ]; then echo "The server did not start:" >&2; cat "$WORK/serve.log" >&2; exit 2; fi
    sleep 1
done
export A11Y_URL=http://127.0.0.1:9311

# A11Y_CMD runs something else against the same server instead.
if [ -n "${A11Y_CMD:-}" ]; then sh -c "$A11Y_CMD"; exit $?; fi
node tests/a11y/sweep.mjs

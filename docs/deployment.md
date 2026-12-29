# Deploying Dot.Assets

`deploy.yml` releases to **assets.infodot.co.za** by hand. Nothing deploys on a merge. The pipeline is the one the other Dot platforms use: a CI gate on the exact commit, a rollback copy and a database snapshot, maintenance mode, `composer install --no-dev`, migrations, caches, `artisan up`, cron lines and a smoke check.

## Prerequisites (the owner's, once)

1. A cPanel subdomain `assets.infodot.co.za` whose document root is `<app>/public`, and the app folder prepared on the host with a production `.env` (copy `.env.example`; set `APP_KEY`, an absolute SQLite `DB_DATABASE` outside every web root, `INFODOT_SERVICE_SECRET` matching `ECOSYSTEM_SECRET_ASSETS` in InfoDot, `DOTSSO_*`, `TRUSTED_HOSTS`).
2. Repository secrets: `DEPLOY_HOST` (assets.infodot.co.za), `DEPLOY_USER`, `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS`.
3. A working mail setup on the host (`MAIL_MAILER` not `log`) before anything that sends mail goes live; check with `php artisan assets:mail-check`.
4. InfoDot knows the platform key `assets` (`config/ecosystem.php`, entitlements, the backups workflow's key list).

## First release and every later one

1. Run `drift.yml`, read it, then run **Deploy to Production** with `confirm=adopt` once.
2. Every release after that: InfoDot's `backups.yml` with `mode=run` then `mode=verify` for key `assets`, then `gh workflow run deploy.yml -f confirm=deploy`.
3. A failure after maintenance mode starts leaves the site down on purpose and prints the rollback copy's name. Fix, then re-run.

## Cron

The shared crontab carries every Dot app. The deploy installs this app's lines (marker `# dot-assets`) only when the code needs them: the scheduler when `artisan schedule:list` shows a task, the queue worker when the code queues something. Under the essential-only order (`config/dot_cron.php`, `DOT_CRON_ESSENTIAL_ONLY`, on by default) only mail-sending and settling jobs run; **the nightly backup, the capacity snapshot and the retention prune are paused by it** (owner item B2). `php artisan dot:cron-status` shows what is on and what is paused; `docs/RUNBOOK.md` lists every job.

## Restore

The deploy writes a database snapshot (`~/dot-assets-db-*.sqlite`) and a rollback copy of the folder (`~/dot-assets-*.tgz`) and keeps the last three. To restore: stop writes (maintenance mode), copy the snapshot over the SQLite file, run `php artisan assets:db-check`, bring the site up. A restore drill that includes the audit chain is an owner item for P1.

On MariaDB the copy is `~/dot-assets-db-*.sql.gz` (`scripts/deploy/mariadb-copy.php`), also the last three. To restore: `php artisan down`, `gunzip -c <copy> | mariadb <database>`, `php artisan up`. Production still runs on SQLite.

## Critical alerts

`ASSETS_ALERT_EMAIL` receives critical events (any queued job that gave up, any scheduled task that failed, a failed backup or restore test, a notice that failed every retry, a failed text, an endpoint switched off, a person refused ten times in ten minutes), at most once an hour per subject. Empty means log only.

## Integration (P11)

- **The API** is at `/api/v1` on the same host (`openapi.json` describes it). Limits are `ASSETS_API_PER_MINUTE`, `ASSETS_API_WRITES_PER_MINUTE` and `ASSETS_API_IP_PER_MINUTE`. The host must send `Authorization` headers through to PHP (the usual cPanel `.htaccess` rule); a client that gets 401 for a valid token is the first thing to check. API tokens are bearer tokens: the log keeps no token and no query string.
- **Webhooks** need outbound https from the host (port 443 or 8443). The first attempt of a delivery goes through the queue worker; `assets:webhooks-deliver` (every five minutes, essential) sends anything the worker missed and every retry, so a host with no worker still delivers. A host that blocks DNS lookups from PHP will see every delivery fail with "does not resolve".
- **Scheduled imports**: `assets:sources-run` (hourly, essential) fetches the sources that are due. An https export needs nothing extra. **An SFTP source needs an SFTP client library** (`composer require phpseclib/phpseclib` on the host; not in `composer.json` until the owner approves it): without it the page says so and the source cannot be switched on. The host key of the SFTP server is pinned by the owner when the source is set up (`ssh-keyscan -t ed25519 <host> | ssh-keygen -lf -` prints it).
- **SMS** is off (`ASSETS_SMS_DRIVER=none`) until a provider class is written and its credentials are set.

## Before go-live (P12)

- The consolidated owner checklist is `docs/OWNER_ITEMS.md`; the recovery plan with its objectives is `docs/DISASTER_RECOVERY.md`; the operator's guide is `docs/RUNBOOK.md`.
- Run the load check on the production-shaped host before the first customer: `sh tests/Support/perf.sh 100000 200000` (see the runbook for the reference figures).
- Walk the twenty acceptance scenarios once on the host and sign `docs/uat/ACCEPTANCE.md`.
- Rollback: restore the rollback copy the deploy printed and the pre-deploy snapshot (`docs/DISASTER_RECOVERY.md`, A). The platform keeps no state outside the SQLite file and `storage/app/private`.
- SSL: HSTS is sent on https requests (`SECURITY_HSTS_SECONDS`); the certificate is the subdomain's, from cPanel (AutoSSL). Web server: the document root is `public/`, nothing else is served.
- Monitoring: `/up`, `/ready`, the heartbeat and availability pages, the critical alert e-mail, `queue:failed`, `dot:cron-status`.

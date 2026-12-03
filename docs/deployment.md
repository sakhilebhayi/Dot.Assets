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

The shared crontab carries every Dot app. The deploy installs this app's lines (marker `# dot-assets`) only when the code needs them: the scheduler when `artisan schedule:list` shows a task, the queue worker when the code queues something. Under the essential-only order (`config/dot_cron.php`, `DOT_CRON_ESSENTIAL_ONLY`, on by default) only mail-sending and settling jobs run; `php artisan dot:cron-status` shows what is on and what is paused. Nothing is scheduled yet.

## Restore

The deploy writes a database snapshot (`~/dot-assets-db-*.sqlite`) and a rollback copy of the folder (`~/dot-assets-*.tgz`) and keeps the last three. To restore: stop writes (maintenance mode), copy the snapshot over the SQLite file, run `php artisan assets:db-check`, bring the site up. A restore drill that includes the audit chain is an owner item for P1.

## Critical alerts

`ASSETS_ALERT_EMAIL` receives critical events (a notice that failed every retry; later, reconciliation mismatches), at most once an hour per subject. Empty means log only.

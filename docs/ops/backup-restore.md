# Backup and restore (Dot.Assets)

Production is SQLite (one file, write-ahead log on). This is what exists, what it proves, and what it does not.

## What the application does

- `php artisan assets:backup` takes a copy with `VACUUM INTO` (consistent while the site is live), runs `integrity_check` on it, writes a manifest beside it (file hash, size, the row count of every table, the head of every audit chain, the list of private files) and keeps the newest `ASSETS_BACKUP_KEEP` (14). It then restore-tests the copy it just took.
- `php artisan assets:backup-verify [file]` restores a copy into a temporary database (never the live one) and checks: the file hash against the manifest, `integrity_check`, every table's row count against the manifest, every audit chain link by link, and each chain's end against the manifest. The result is kept (`backups/last-restore-test.json`) and shown on **Operations, Backups and recovery**. A failure raises a critical alert (e-mailed to `ASSETS_ALERT_EMAIL`, at most once an hour).
- The same two actions are buttons on that page for the System Administrator (permission `backups.manage`); they run on the queue.
- Files go to `storage/app/private/backups/` (disk `ASSETS_BACKUP_DISK`, default `local`).

## What it does NOT do

1. **It is not an off-host copy.** A backup on the same server is lost with the server. Copy `storage/app/private/backups/` somewhere else (another host, object storage) on a schedule. That is an owner decision and is not built.
2. **The private files are listed, not copied.** The manifest records every file's path and size so a restore can tell what is missing, but the files themselves (`imports/`, `documents/`, `verification/`, `condition/` under `storage/app/private/`) need the same off-host copy as the database.
3. **It does not run by itself under the essential-only cron order.** `assets:backup` is classified as sending nothing, so the host's owner order (2026-11-27) pauses it. Until `DOT_CRON_ESSENTIAL_ONLY=false`, a backup is taken only when someone presses the button or runs the command, and the Operations page says so in red. Deploys also have InfoDot's `backups.yml` (key `assets`) in front of them; that is a separate, older copy.
4. **PostgreSQL has no equivalent here.** The commands refuse with a plain message; the host's `pg_dump` is the backup there.

## Restoring for real

1. Put the site in maintenance mode: `php artisan down`.
2. Pick the newest backup that passed its restore test (Operations shows it). Copy it over `database/database.sqlite` (delete the `-wal` and `-shm` files beside it first).
3. Restore the private files from the off-host copy to `storage/app/private/`.
4. `php artisan assets:audit-verify` (every chain must report intact), `php artisan migrate --force` (applies anything newer than the backup), `php artisan up`.
5. Anything written after the backup was taken is gone: the audit chain ends where the backup ended.

## A restore drill

Run `php artisan assets:backup-verify` monthly and read the result, then once a quarter do steps 2 to 4 on a copy of the host (not the live site) and open the register. A drill that has never been done has not been shown to work.

## Retention

Backups are pruned by count, not age. Other records are pruned by the retention periods on **Operations, Storage and retention**; every period starts at 0 (keep for ever) and nothing is deleted until one is set.

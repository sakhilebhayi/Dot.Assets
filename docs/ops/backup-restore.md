# Backup and restore (Dot.Assets)

Production is SQLite (one file, write-ahead log on). This is what exists, what it proves, and what it does not.

## What the application does

- `php artisan assets:backup` takes a copy with `VACUUM INTO` (consistent while the site is live), runs `integrity_check` on it, writes a manifest beside it (file hash, size, the row count of every table, the head of every audit chain, the list of private files with each file's hash) and keeps the newest `ASSETS_BACKUP_KEEP` (14). It then restore-tests the copy it just took.
- `php artisan assets:backup-verify [file]` restores a copy into a temporary database (never the live one) and checks: the file hash against the manifest, `integrity_check`, every table's row count against the manifest, every audit chain link by link, and each chain's end against the manifest. The result is kept (`backups/last-restore-test.json`) and shown on **Operations, Backups and recovery**. A failure raises a critical alert (e-mailed to `ASSETS_ALERT_EMAIL`, at most once an hour).
- The same two actions are buttons on that page for the System Administrator (permission `backups.manage`); they run on the queue.
- Files go to `storage/app/private/backups/` (disk `ASSETS_BACKUP_DISK`, default `local`).

## What it does NOT do

1. **It is not an off-host copy.** A backup on the same server is lost with the server. Copy `storage/app/private/backups/` somewhere else (another host, object storage) on a schedule. That is an owner decision and is not built.
2. **The private files are in the backup, on the same server.** Beside each database copy, `assets-….sqlite.files.zip` holds every private file (`imports/`, `documents/`, `verification/`, `condition/` under `storage/app/private/`); the manifest lists each with its hash, and the restore test opens the archive and checks every file. Like the database copy, it dies with the server unless it is copied off-host.
3. **It does not run by itself under the essential-only cron order.** `assets:backup` is classified as sending nothing, so the host's owner order (2026-11-27) pauses it. Until `DOT_CRON_ESSENTIAL_ONLY=false`, a backup is taken only when someone presses the button or runs the command, and the Operations page says so in red. Deploys also have InfoDot's `backups.yml` (key `assets`) in front of them; that is a separate, older copy.
4. **MariaDB and PostgreSQL have no equivalent here.** The commands refuse with a plain message; the host's `mariadb-dump` or `pg_dump` is the backup there. The deploy takes a checked copy of a MariaDB database by itself (`docs/deployment.md`).

## Restoring for real

Everything below is a command the application ships; nothing needs tinker or hand-written code. A stranger with shell access to the host, the off-host copy and the **same `APP_KEY`** can do it.

1. Put the site in maintenance mode: `php artisan down`.
2. Pick the newest backup that passed its restore test (Operations shows it; `ls storage/app/private/backups/` lists them, newest name last). Its name is the database file, for example `assets-20261204-021000.sqlite`.
3. **The database.** Write it in plain form to a scratch path (this decrypts a sealed backup with `APP_KEY` and refuses to overwrite anything):

   ```bash
   php artisan assets:backup-decrypt assets-20261204-021000.sqlite /tmp/assets-restored.sqlite
   ```

   Then delete the `-wal` and `-shm` files beside `database/database.sqlite` and copy `/tmp/assets-restored.sqlite` over it. Delete the scratch copy afterwards (`rm /tmp/assets-restored.sqlite`).
4. **The private files** (documents, imports, scan and condition photographs). The files archive sits beside the database copy and is checked against its manifest first; every file is checked against the hash it had:

   ```bash
   php artisan assets:backup-restore-files assets-20261204-021000.sqlite
   ```

   Files that are already there and identical are left alone. A different file in the way is reported and left alone unless you add `--force`. Only the folders a backup may hold (`imports`, `documents`, `verification`, `condition`) are ever written, and only files the manifest lists, so a damaged or crafted archive cannot write elsewhere. Imports go back to the disk they came from (`ASSETS_IMPORT_DISK`). To look first, add `--to=/tmp/files-drill` and nothing touches the live disks.
5. `php artisan assets:audit-verify` (every chain must report intact), `php artisan migrate --force` (applies anything newer than the backup), `php artisan up`.
6. Anything written after the backup was taken is gone: the audit chain ends where the backup ended.

If a stored file is missing or has changed since it was taken, both commands stop and say so: use an older backup. To read the files archive by hand, `php artisan assets:backup-decrypt <backup> <path> --files` writes it in plain form.

## A restore drill

Run `php artisan assets:backup-verify` monthly and read the result, then once a quarter do steps 2 to 5 on a copy of the host (not the live site) and open the register. A drill that has never been done has not been shown to work. The test suite runs the same commands end to end against a plain and a sealed backup (`CapacityBackupTest`, "the drill restores the files and the database from the commands alone"), so the commands themselves are proven; the drill proves the host, the `.env` and the people.

## Space

A backup is a full copy of the database and of every private file, and the newest 14 are kept, so the folder can hold fourteen times the data. `assets:backup` warns (and raises a critical alert, e-mailed at most once an hour) when the disk the backups are on has less than three backup sets free, or less than three times the average set across the kept ones. Lower `ASSETS_BACKUP_KEEP`, move `ASSETS_BACKUP_DISK` to a bigger disk, or fix the off-host copy so the local ones can be trimmed. A file that vanishes while the archive is being made (someone removed a document at that moment) is left out of the archive and the manifest together, so the restore test never reports a file that was never copied.

## Retention

Backups are pruned by count, not age. Other records are pruned by the retention periods on **Operations, Storage and retention**; every period starts at 0 (keep for ever) and nothing is deleted until one is set.


## Permissions and encryption (round 2 review)

- Every backup file (database copy, manifest, files archive) is created readable by its owner only (0600).
- **The manifest is signed** (round 4). It holds each file's hash, so anybody who could write to the backups folder could otherwise swap the database copy and the manifest together. The manifest now carries an HMAC made with a key derived from `APP_KEY` (a different derivation from the encryption key); the restore test, the restore commands and the decrypt command check it first and refuse with "The manifest's signature does not match: it has been changed, or this application's APP_KEY is not the one the backup was taken with". A manifest from before signing has no signature and is refused as untrustworthy: take a new backup. The files restore also only writes to the disk each folder really lives on (the private disk, and the import disk for imports), whatever a manifest says.
- **Encryption at rest is optional**, off by default: set `ASSETS_BACKUP_ENCRYPT=true`. The database copy and the files archive are then encrypted (libsodium secretstream, one-megabyte chunks) with a key derived from `APP_KEY`, and the restore test decrypts them before checking them. **Without the same `APP_KEY` an encrypted backup cannot be opened**, so the key must be kept off the host (it already must be: it protects webhook secrets and SFTP credentials). Turning it on does not touch older, plain backups. Encryption is a host-loss and stolen-disk protection, not a substitute for the off-host copy.

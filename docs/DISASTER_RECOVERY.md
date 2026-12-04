# Disaster recovery (spec section 49)

## Objectives

| | Target | Meaning | Status today |
| --- | --- | --- | --- |
| **RPO** (recovery point objective) | **24 hours** | The most data we accept to lose: everything since the last good nightly backup. | **Not met until the owner switches the nightly backup on** (`DOT_CRON_ESSENTIAL_ONLY=false`, decision B2) **and arranges an off-host copy** (B3). With the order as it is, the RPO is "since the last time someone pressed the backup button or deployed". |
| **RTO** (recovery time objective) | **4 hours** | The longest the platform may be unavailable after a loss of the host. | Achievable from a verified backup with a trained person: restore takes minutes; the time is in getting a host, `.env` and the off-host copy. Proven only by a drill. |

These are proposals for the owner to confirm. They were chosen because the data is operational (a day's scans, imports and approvals can be re-done; the audit chain restores to a consistent point) and because the application's own checks (below) can prove a restore in under an hour.

## What exists

| Asset | Protection | Where |
| --- | --- | --- |
| Database | `assets:backup`: consistent copy (`VACUUM INTO`), `integrity_check`, manifest (file hash, row counts, audit chain heads); newest 14 kept; restore-tested straight away | `storage/app/private/backups/` |
| Deploy-time database snapshot and code rollback copy | The deploy writes `~/dot-assets-db-*.sqlite` and `~/dot-assets-*.tgz`, keeps three | Host home folder |
| InfoDot-run backup before every deploy | `backups.yml`, key `assets` (`mode=run`, then `mode=verify`) | InfoDot |
| Private files (documents, imports, scan and condition photographs) | In `assets-….files.zip` beside each database copy, each file listed in the manifest with its hash; the restore test proves them. Same server, so the off-host copy (B3) must include the archive. Optional encryption with `APP_KEY` (`ASSETS_BACKUP_ENCRYPT`) | `storage/app/private/backups/` and the live `storage/app/private/` |
| Configuration | `.env` is not in the repository. Keep an encrypted copy off-host. | Owner |
| Encryption keys | `APP_KEY` encrypts webhook secrets, SFTP credentials and sessions. **Without it those cannot be read.** Keep it in the password manager, never only on the host. | Owner |
| Code | GitHub; every release is a commit; the deploy keeps a rollback copy | GitHub |
| Audit integrity | Hash chain per organisation; `assets:audit-verify`; the restore test walks every chain link by link | Application |

## What is missing (owner items)

1. **Off-host copy** of the backups folder and `storage/app/private/` (another host or object storage), at least daily. Until it exists, a lost server loses the backups too.
2. **The nightly backup is paused** by the essential-only cron order.
3. **An encrypted copy of `.env` and `APP_KEY`** off the host.
4. **A restore drill** on a copy of the host (below), recorded with date and result.

## Recovery procedures

### A. A bad deploy (the host is fine)

1. The deploy leaves the site in maintenance mode and prints the rollback copy's name. 2. Fix forward, or restore the rollback copy over the app folder and the pre-deploy database snapshot over the SQLite file. 3. `php artisan assets:db-check`, `php artisan up`.

### B. Database damaged or data wrongly changed (the host is fine)

1. `php artisan down`. 2. Pick the newest backup that passed its restore test (Operations, Backups and recovery). 3. `php artisan assets:backup-decrypt <backup> /tmp/restored.sqlite` (decrypts a sealed backup with `APP_KEY`), delete the `-wal` and `-shm` files beside the live database, copy the plain copy over it, delete the scratch copy, then `php artisan assets:backup-restore-files <backup>` to put the private files back (each is checked against its hash; `docs/ops/backup-restore.md` has the full steps). 4. `php artisan assets:audit-verify` (every chain must be intact), `php artisan migrate --force`, `php artisan up`. 5. Tell the people who worked since the backup: their work after it is gone (the audit chain ends where the backup ended).

### C. The host is lost

1. New host, PHP 8.3 with the extensions in `composer.json`, a cPanel subdomain `assets.infodot.co.za` (document root `<app>/public`). 2. Restore `.env` (with the **same** `APP_KEY`) from the off-host copy. 3. Deploy the release commit (`deploy.yml`, `confirm=adopt` on a new host). 4. Copy the newest backup, its `.manifest.json` and its `.files.zip` from the off-host copy into `storage/app/private/backups/` and restore both with the two commands in procedure B, step 3 (`assets:backup-decrypt`, `assets:backup-restore-files`), then step 4. 5. Re-add the host to the shared crontab (the deploy does it). 6. Point InfoDot at the new host if the address changed; check `/ready`. 7. Send a test webhook and a test e-mail.

### D. Ransomware or suspected tampering

1. Take the site down. 2. Do **not** restore over the evidence: copy the damaged database and `storage/` aside. 3. `assets:audit-verify` on the damaged copy shows the first broken link: that is when it was changed. 4. Restore the newest backup whose chain verifies, rotate `APP_KEY` secrets (webhook secrets, SFTP credentials, API tokens: revoke all), and have everyone sign in again.

## The drill (do it quarterly, record it)

1. On a spare host or a local copy, restore the newest backup and its private files. 2. `assets:audit-verify` reports every chain intact. 3. Open the register, search for a known asset, open its document, open the audit page. 4. Time it from "start" to "register open": that is the measured RTO. 5. File the result with the date. A drill that has never been done has not shown the plan works.

`assets:backup-verify` (monthly, or the button on Operations) proves the *database* half automatically; the drill proves the *whole* procedure including files, `.env` and people.

## Roles

| Role | Does |
| --- | --- |
| Owner | Holds `APP_KEY`, the off-host copy, the decision to restore. |
| System Administrator (in the platform) | Runs backups and restore tests from Operations, ends sessions, reads the security log. |
| Operator (host) | Runs the procedures above; the runbook (`docs/RUNBOOK.md`) has the commands. |

# P9: notifications, maintenance, availability, storage, capacity and recovery

Phase P9 of `docs/ROADMAP.md` (spec sections 26 and 27 where not yet built, 32, 33, 34, 35, 36 and 49), and the deferrals the earlier phases left for it. Everything below is a real record and a real check; where there is no record the page says so, and nothing is estimated.

## What shipped

- **The notification engine.** One base class (`AssetsNotification`) for every notice: an in-app row and an e-mail built from the same payload, queued after the commit with four tries and a growing wait. `NoticePolicy` picks the channels per person: the organisation's rule for that kind of notice first, then the person's own choice for its category, then the default. Two categories (`NoticeCatalogue`): **needs the person** (always in the app; e-mail on unless they switch it off) and **heads-ups** (in the app; e-mail only when they opt in, and then one by one, in a **daily digest**, or held back during their **quiet hours**, which may cross midnight and are read in the organisation's time zone). An address that cannot receive mail (unverified, or an anonymised `.invalid` one) is never mailed. Heads-up mail carries a one-click **unsubscribe** (a signed link and `List-Unsubscribe` headers, no sign-in needed) that switches off that category's e-mail and nothing else.
- **Who is told, now.** The deferred notices of P3, P5, P6 and P7 are wired to the models' own events (`NoticeEvents`): an approval request tells the approvers (and the decision tells the requester), a movement, a disposal (including its finance step) and a verification project (assigned to its verifiers; ready for review when closed) do the same. Nobody is told about their own action.
- **A delivery log and failure alerts.** Every attempt on every channel is a row (kind, channel, sent or failed, the exception class, never the text). A failure, and a notice that fails all its retries, raise one critical alert, e-mailed to `ASSETS_ALERT_EMAIL` at most once an hour per subject, and never in a way that can fail the job that raised it. **Operations, Notices** shows the last week and the failures, and lets the administrator switch a channel off per kind of notice for the whole organisation.
- **Your own notices page** (`/account/notifications`): recent notices, mark all read, and the choices above.
- **Scheduled reports are delivered** (the P8 deferral): hourly, to the person who kept the schedule and nobody else, as an attachment, only while they still have a mailable address and may still run and export that report; their own role scope decides the rows. A schedule that cannot be delivered waits for its next period and is in the delivery log; every delivery is an audit entry. **Recipients outside the organisation are not possible**: that is the default owner decision recorded here.
- **Maintenance** (`/maintenance`). Plans for one asset or for every asset of a category, every N days. The schedule is fixed: a plan's next date moves on by its interval when its work orders are made, not when they are finished, and after a long pause one work order is made for the oldest missed date, not one per missed cycle. Work orders (`WO-000001`, no gaps) can also be raised by hand, linked to a support call, assigned only to someone who may do the work, started, finished with a cost and notes (which sets the plan's last-done date) or cancelled with a reason. Overdue ones are flagged; every change is an audit entry. `assets:due-notices` makes the due work orders each morning and tells the planners.
- **Availability** (`/operations/availability`). A heartbeat every five minutes (kept on under the essential-only order, because its name matches `dot_cron.always`) writes a probe. A service that is down cannot say so, so a gap longer than 15 minutes between heartbeats is recorded as an **unplanned outage when the next heartbeat arrives**, marked "found afterwards". Administrators can record planned and unplanned outages by hand. Availability for a period is `100 x (1 - unplanned downtime / measured time)`, planned outages taken out of both sides, overlaps counted once, an open outage running to the end of the period, and the measured time starting at the first heartbeat. With no heartbeat in the period the answer is "No record", never a figure. It is now in the **quarterly SLA review** (with a trend against the previous quarter and the contract credit rule using it) and on the dashboards.
- **Trend charts.** `Trends` gives the executive, asset-manager and support dashboards twelve months of assets added, calls logged and (where heartbeats exist) availability, as the same bars-that-are-a-table, with the register's role scope applied to the asset series.
- **Storage** (`/operations/storage`). What the private files take up by kind, counted from the records that own them (a few indexed sums, not a walk of the disk), a quota per organisation (default `ASSETS_DEFAULT_QUOTA_BYTES`, 5 GB), a warning to the administrators at 80% and 95% (once a week per level), and a count of **orphan files** (on the disk, owned by no record). `assets:storage-clean` lists them; only `--apply` deletes, and only those more than a day old, with an audit entry.
- **Retention** (same page). Six kinds (import files, scan photographs, condition photographs, closed-call attachments, notices and the delivery log, the security log), each a number of days per organisation, **every one starting at 0, which keeps everything for ever**. `assets:retention-prune` deletes only what is finished and past its period (a finished import's file, a closed project's photographs, a closed call's attachments, read notices), keeps the record the file belonged to, and writes an audit entry per category. The audit trail has no period: it is append-only by design, and the audit entries that record exports are part of it.
- **Capacity** (`/operations/capacity`). A daily snapshot of the database size, the SQLite write-ahead log, the private files and the rows in every table; the SQLite WAL health (over 64 MB is flagged); a straight-line projection that refuses to guess from less than a week of history.
- **Backups and recovery** (`/operations/backups`, `docs/ops/backup-restore.md`). `assets:backup` takes a `VACUUM INTO` copy of the SQLite database with a manifest and proves it by restoring it into a temporary database: the file hash, `integrity_check`, every table's row count, every audit chain link by link, and each chain's end against the manifest. **A copy whose audit chain was edited fails even when someone fixes the hash to match**, and a copy with rows missing fails the table check. The administrator can run both from the page (on the queue). The page says plainly that a backup on the same server is not a safe copy, and, while the essential-only order is on, that no backup is taken by itself.
- **Security** (`/operations/security`). A log of refused requests (the route and method only), failed sign-ins (InfoDot hand-off refusals, by reason code only), and ended sessions, each with a keyed hash of the address and never the address, a password or a token; ten refusals by one person in ten minutes raise one critical alert. The active sessions of this organisation's people (the browser's name, never an address) and a button for the administrator to end one (an audit entry and a security event; not their own). The real settings are shown as they are, including that sign-in belongs to InfoDot. API tokens are not offered because Dot.Assets has no public API yet.
- **Organisation settings** (`/operations/settings`). The organisation's currency code and symbol (default ZAR, R). Amounts are whole cents and nothing is converted; every place that printed a hard-coded "R" now reads the organisation's symbol, looked up once per request.
- **Permissions.** Eight new ones (`maintenance.view`, `.manage`, `.work`, `operations.view`, `.manage`, `backups.manage`, `security.view`, `.manage`); the golden files were regenerated and `docs/ROLES.md` has the section.

## Cron (decided per command, as the owner order requires)

| Command | When | Classified | Why |
| --- | --- | --- | --- |
| `assets:heartbeat` | every 5 minutes | **always on** (`dot_cron.always`) | It is the availability record; it sends nothing |
| `assets:due-notices` | 06:00 | essential | Makes due work orders and notifies |
| `assets:storage-check` | 06:30 | essential | Warns administrators |
| `assets:notifications-digest` | 07:00 | essential | Sends the digest e-mail |
| `assets:reports-deliver` | hourly | essential | Sends scheduled reports |
| `assets:backup` | 02:10 | **paused** | Sends nothing; **owner decision** |
| `assets:capacity-snapshot` | 02:40 | **paused** | Sends nothing |
| `assets:retention-prune` | 03:30 | **paused** | Sends nothing; with every period at 0 it would delete nothing anyway |

The paused three are what the owner order (2026-11-27) stops, and the Operations pages say so in words, with the switch: `DOT_CRON_ESSENTIAL_ONLY=false`, then `php artisan config:cache`. **Until it is switched there is no nightly backup, no capacity history and no pruning.** `tests/Feature/EssentialCronTest.php` classifies all of them.

## Fixed along the way

- The mail's plain-text layout referred to a base class that did not exist; it now does (`AssetsNotification::unescapeMarkdown`), so no notice shows Markdown backslashes.
- `SupportNotice` is now the general notice (a type from the catalogue, a title, a sentence, a place to go) and keeps its constructor, so every existing sender and test is unchanged.
- The currency symbol was read from config in one place and hard-coded in four others; all five now use the organisation's.

## Verified

- PHPUnit on SQLite: 807 tests (3 skipped as before), 51 of them new for P9: channel selection (defaults, opt-in, digest, quiet hours across midnight, organisation rules, unmailable addresses), the unsubscribe link (signed, per category, tampering refused), delivery log without text, failure alert once an hour, the digest once a day and never empty, approval notices to approvers and not the requester, report delivery (owner only, not due twice, refused when the right to export is gone), maintenance arithmetic with frozen clocks (fixed schedule, missed cycles, archived assets, open orders never doubled, numbering without gaps), availability arithmetic (planned excluded, overlaps once, open outage, measured-since-first-heartbeat, gap detection, no record without heartbeats), storage accounting and quota levels, orphan clean-up dry run against apply, retention at 0 and above 0 with the audit entry, capacity snapshots and projection, backup, restore test, tampered file, tampered chain with a corrected hash, missing rows, keep-N and the commands, the security log (refusals, failed sign-ins without the e-mail address, sessions), the currency per organisation, and tenant isolation throughout.
- Pint over the whole repository; PHPStan level 5 against an empty baseline; the signed-in smoke list covers every new page (and refuses a person with no role).
- The backup tests start from a freshly migrated database (`DatabaseMigrations`) because `VACUUM INTO` cannot run inside the transaction `RefreshDatabase` wraps a test in; in production it runs outside any transaction.

## Deferred

- **An off-host copy of the backups and the private files** (owner; see `docs/ops/backup-restore.md`).
- **A screen-reader pass** on the maintenance and operations pages.
- **PostgreSQL backups** (the host's `pg_dump` is the answer there; the commands refuse with that message).
- **Heartbeat rows are kept** (about 105,000 a year); a roll-up is not built.
- **A notification for a held-back heads-up when the quiet hours end** is the digest's job; a person who chose neither digest nor quiet hours gets them as they happen.
- **Line charts**: the trends are bars, one chart type, because a chart that cannot be read as a list of words is not built.

## Assumptions (owner decisions, none blocked the build)

- Heads-up e-mail is **opt-in**, and a needs-you notice is e-mailed unless switched off.
- A scheduled report goes **only to the person who kept it**.
- A gap of more than **15 minutes** between heartbeats is an outage.
- Quota **5 GB** per organisation, warnings at **80% and 95%**.
- Backups: **14 kept**, taken to the same server.
- Work orders are made on the plan's due date, **not when the last one finished**.

## Owner items

- Switch the cron order (above) or accept no nightly backup, snapshot or pruning.
- Arrange an **off-host copy** of `storage/app/private/backups/` and the private files, and run a restore drill.
- Set `ASSETS_ALERT_EMAIL` so a failed notice, a failed backup and a reconcile mismatch reach a person, and finish the host's Mail Config so mail is sent at all.
- Set the **retention periods** (every one is 0 now) and decide whether an applied import's file should ever be removed.
- Confirm that scheduled reports must never leave the organisation.
- Everything from the earlier phases that is still open: the host `.env`, the `assets.infodot.co.za` subdomain, `ECOSYSTEM_SECRET_ASSETS`, the `assets` key in `backups.yml`, approved legal text, the public holidays check, the ledger formats.

# Runbook (operations)

For the person looking after the host. Everything here is a command or a page that exists. `php artisan list assets` shows every command; `php artisan dot:cron-status` shows which scheduled jobs are on.

## Daily checks (five minutes)

| Check | Where | Healthy |
| --- | --- | --- |
| Is it up | `GET /up` (200) and `GET /ready` (200: database answers) | both 200 |
| Alerts | The mailbox in `ASSETS_ALERT_EMAIL` | nothing new (one e-mail an hour per subject at most) |
| Operations page | `/operations` | no red tile; heartbeat recent; failed notices 0 |
| Last backup | `/operations/backups` | passed, less than 24 hours old (needs the cron order switched on, owner item B2) |
| Failed jobs | `php artisan queue:failed` | empty |
| Disk | `/operations/storage`, `/operations/capacity` | under 80% of quota; database growth as expected |

## Scheduled jobs

| Command | When | Essential order | What it does |
| --- | --- | --- | --- |
| `assets:heartbeat` | 5 min | always on | Records that the service is alive; a gap over 15 minutes becomes an outage |
| `assets:support-evaluate` | 5 min | essential | Service-level warnings, breaches, auto-close |
| `assets:webhooks-deliver` | 5 min | essential | Webhook deliveries and retries |
| `assets:due-notices` | 06:00 | essential | Maintenance due and overdue movement notices; makes work orders |
| `assets:storage-check` | 06:30 | essential | Storage quota warnings (80%, 95%) |
| `assets:notifications-digest` | 07:00 | essential | Daily digest of heads-ups |
| `assets:reports-deliver` | hourly | essential | Scheduled reports (to their keeper only) |
| `assets:automation-run` | hourly | essential | Automation rules that are switched on |
| `assets:sources-run` | hourly | essential | Scheduled imports that are switched on |
| `assets:backup` | 02:10 | **paused** | Backup and restore test |
| `assets:capacity-snapshot` | 02:40 | **paused** | Daily capacity figures |
| `assets:retention-prune` | 03:30 | **paused** | Deletes past a retention period (0 = never); folds heartbeats older than `ASSETS_PROBE_DAYS` (90) into daily totals |

Any scheduled job that fails, and any queued job that gives up, raises a critical alert (log line and, with `ASSETS_ALERT_EMAIL`, one e-mail an hour per subject).

## Performance reference

`sh tests/Support/perf.sh 100000 200000` builds a throwaway database with 100,000 assets and 200,000 audit entries, turns on the production caches and times every list, report, export, search and API call against a budget. On a developer laptop (SQLite, one request at a time): register pages 15 to 100 ms, search about 100 ms, API pages 10 to 80 ms, the heaviest pages (/quality, /governance) 0.3 to 0.4 s, the 50,000-row asset export 3.5 s, the audit chain verify 1.5 s per 200,000 entries. Run it after any change to a query or an index and compare.

## When something is wrong

| Symptom | First look | Likely cause and fix |
| --- | --- | --- |
| Everyone gets 500 | `storage/logs`, then `/up` | A bad deploy (restore the rollback copy, `docs/DISASTER_RECOVERY.md` A); a full disk (`/operations/storage`); a broken `.env`. |
| Sign-in loops | `/operations/security`, host clock | `INFODOT_SERVICE_SECRET` differs from InfoDot's `ECOSYSTEM_SECRET_ASSETS`; `TRUSTED_HOSTS` does not name the host; host clock more than a minute out (tokens are time-limited). |
| "Database is locked" in the log | `php artisan assets:db-check` | One writer at a time; the 5-second wait was exceeded by a very long import or backup. Check what ran then; move the long job off the busy hour. Persistent: consider PostgreSQL. |
| No e-mail | `php artisan assets:mail-check`, `/operations/notifications` | `MAIL_MAILER=log`; wrong credentials; the failed-delivery list shows the reason (never the text). |
| Webhook endpoint switched itself off | `/integrations/webhooks` | Ten failed deliveries in a row. Fix the receiver, "Send a test", switch on. |
| An import source stopped | `/integrations/sources` | Five failures in a row; read the last error; for SFTP, the pinned host key may have changed legitimately (re-pin it deliberately, never to silence an error). |
| Availability shows "No record" | `/operations/availability` | No heartbeat: the cron line is missing. |
| A user cannot see something | `/access` | Their role or scope (department, cost centre). A refusal is in `/operations/security`. |
| Audit page says the chain is broken | `php artisan assets:audit-verify` | Someone changed the database outside the application. Treat as a security incident (`docs/DISASTER_RECOVERY.md` D). |
| Queue backlog | `php artisan queue:failed`, `/operations` | No worker running (the sweeps still deliver webhooks); a job failing repeatedly. |
| Disk filling | `/operations/storage` | Orphan files (`assets:storage-clean` lists them, `--apply` deletes); no retention set (owner item B4). |

## Routine changes

- **Deploy**: InfoDot `backups.yml` `mode=run`, then `mode=verify` for key `assets`, then `gh workflow run deploy.yml -f confirm=deploy`. One Dot deploy at a time; Finance last.
- **Rotate a webhook secret**: the Rotate button keeps the old secret working for a day.
- **Revoke a person**: remove their role on `/access`; their sessions and API tokens stop working at once (tokens are re-checked against the role on every call). `Operations, Security` can end sessions.
- **Rotate `APP_KEY`**: do not, without a plan: it makes every stored secret (webhook secrets, SFTP credentials) unreadable. Re-enter them afterwards.
- **Maintenance mode**: `php artisan down` / `up`. Webhooks queue; the heartbeat is recorded as an outage unless entered as planned on Operations, Availability.

## Incident response

1. **Contain.** Revoke tokens, end sessions (`/operations/security`), switch off the webhook or source involved, `php artisan down` if data is at risk.
2. **Preserve.** Copy `storage/logs`, the database and `storage/` aside before changing anything. The audit chain tells you when and who.
3. **Assess.** `assets:audit-verify`; the security log; the API log (`api_request_logs`: method, path, answer, time, token id, never a token or body).
4. **Recover.** `docs/DISASTER_RECOVERY.md`.
5. **Tell.** If personal data may have been exposed, the information officer decides about telling the regulator and the people affected (POPIA). The platform stores no passwords (InfoDot signs people in).
6. **Learn.** Write it up as an incident in the platform itself and add a test for what failed.

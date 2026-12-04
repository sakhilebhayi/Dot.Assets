# P12: hardening

Phase P12 of `docs/ROADMAP.md` (spec sections 45, 47, 48, 50 to 54): performance, reliability, the twenty acceptance scenarios, a full security pass, the documentation set and the enterprise-readiness audit. The audit itself is `EA_FINAL_REPORT.md`.

## What shipped

- **A load check** (`tests/Support/perf.sh`, with `perf-seed.php` and `perf.php`): seeds one company with a large register in bulk (100,000 assets, 100,000 verification records, 33,000 calls, 50,000 assessments, 20,000 movements, 200,000 audit entries), turns the production caches on and times 70 requests (lists, pages, every report and its CSV export, the Excel export, search, the API, the audit-chain verify) against budgets. It runs in CI (`load-check`, 20,000 assets) and on the host at full size.
- **Measured and fixed** (100,000 assets, SQLite, one request at a time):
  - The audit report export took **9.4 s** (every chunk re-sorted 200,000 entries): index on `audit_entries (organisation_id, created_at)`, now **1.3 s**; the audit report page 79 ms to 18 ms.
  - The verification report export took **6.0 s**: index on `verification_records (organisation_id, verified_at)`, now **1.6 s**. Matching indexes on `verification_discrepancies` and `timesheet_entries`.
  - The movements and disposals lists asked the database to match every movement against the whole register for a person who sees everything (252 ms at 100,000): a role that covers the organisation now skips the subquery.
  - Everything else was already inside budget: register pages 15 to 100 ms, search about 100 ms, API pages 10 to 80 ms, every report under 110 ms, the 50,000-row asset export 3.5 s, the audit-chain verify 1.5 s per 200,000 entries. The two heaviest pages (`/quality`, `/governance`) are whole-register aggregates at 0.3 to 0.4 s; they are named in the owner list for caching past about 500,000 assets.
  - The heartbeat roll-up deferred from P9: probes older than 90 days (`ASSETS_PROBE_DAYS`) are folded into one row a day by `assets:retention-prune`; the first sign of life ever recorded and every availability figure are unchanged (tested).
- **Reliability** (spec 48, "no critical operation fails silently"): before, only a failed *notice* raised an alert. Now **any queued job that gives up** and **any scheduled command that fails** is a critical alert (log and, with `ASSETS_ALERT_EMAIL`, one e-mail an hour per subject). Tests in `FailureAlertsTest`.
- **Acceptance** (spec 51): `tests/Feature/Acceptance`, one test per scenario for the twenty scenarios, run through the web form, the pages or the services the pages call, each asserting its acceptance criteria. `docs/uat/ACCEPTANCE.md` is the formal framework (criteria, manual walk-through, sign-off table); `UatDocumentTest` fails if the document and the tests drift apart.
- **Security pass** (spec 58): `AuthorisationMatrixTest` runs **every route that has a permission door with every role** (12 roles, the owner, and a member with no role) against the running application, for pages and for state-changing requests on records that do not exist: 7,200 assertions, a refused role is never served. `TenantIsolationTest` fails if any table with `organisation_id` has no scoped model (ten are allowlisted, each with its reason) and opens every record address as another company's administrator. `StaticSecurityTest` pins: no shell, eval or unserialize in `app/`; raw statements only in the backup service; unescaped Blade only in reviewed files; every state-changing route is inside CSRF or a named, signed or server-to-server exception.
- **Documentation** (spec 60): `docs/USER_GUIDE.md`, `RUNBOOK.md`, `DISASTER_RECOVERY.md` (RPO 24 h, RTO 4 h, four recovery procedures, a drill), `ARCHITECTURE.md`, `OWNER_ITEMS.md` (the consolidated checklist), `uat/ACCEPTANCE.md`, `deployment.md` refreshed.

## Real defects found and fixed

| Severity | Defect | Fix |
| --- | --- | --- |
| Medium | The integrations automation check counted **failed texts of every company** (the delivery log has no organisation scope), so one company's rule reported another's failures. Found by writing the test for the tenant guard. | Filtered by organisation; test added. |
| Medium | A failed backup job, import job or scheduled command raised no alert (only failed notices did). | Alerts for any job and any scheduled task (above). |
| Low | The framework's own `/storage/{path}` route (GET and PUT, signed URLs) was live on the private disk and unused. | `serve => false`. |
| Low | The security page read the names of users from other companies' events (only the displayed ones were shown). | Names are read only for the events on the page. |
| Low | The security page still said "Dot.Assets has no public API yet". | Describes the real token rules. |
| Low | Two report exports and the movements list had missing or avoidable query cost (above). | Indexes and the short-cut. |
| Test | `SignedInSmoke` reused `$case` for a UAT case so the reconciliation case page was only found when its id happened to be 1: it broke on PostgreSQL as soon as another test had used the sequence. | Own variable. |
| Test | New tests that expect a database refusal must use a savepoint on PostgreSQL. | `DB::transaction` around the refused statement. |

## The flaky `BackchannelLogoutTest`, root-caused

It failed about 5 runs in 40 (`test_a_json_request_after_logout_gets_401` and its neighbours). Cause: `SsoController` stamps the login and `BackchannelLogoutController` stamps the revocation with `floor(microtime(true) * 1000)`, and `EnforceSsoRevocation` revokes only when `revoked_at_ms > at_ms` (strictly). The tests call `travel(1)->seconds()` to separate the two moments, but that moves Carbon's clock, not `microtime()`, so on a fast machine login and logout land in the same millisecond and the revocation is not applied. In production the two events are never one millisecond apart for a real person, so this is a test fault, not a security hole. **The package is the vendored copy of InfoDot's (the drift test forbids editing it here), so the fix belongs in InfoDot `packages/dot-sso-client/tests/Feature/BackchannelLogoutTest.php`**: replace each `$this->travel(1)->seconds();` with `usleep(2000);` (and run `sync.sh` on the platforms). Not applied here; listed as an owner item.

## Verified

- PHPUnit on SQLite: 993 tests, 989 passed, 4 skipped as before (about 100 new, 14,010 assertions). PostgreSQL 16 (scratch server): 861 tests, 849 passed, 12 skipped, none failing.
- Pint over the whole repository; PHPStan level 5 against an empty baseline; the signed-in smoke with the production caches; `composer audit` and `npm audit` in CI.
- The load check at 100,000 assets and 200,000 audit entries: every request inside its budget.
- The accessibility sweep: 756 states, 0 blocking violations.

## Not verified, and why

- **A real host.** Nothing is deployed and no host exists: mail, cron, queue worker, certificate, InfoDot sign-in and the pinned SFTP key have not been exercised. The manual walk-through in `docs/uat/ACCEPTANCE.md` is how that is closed.
- **Independent scoring.** The three independent reviewers could not be started by this worker; `EA_FINAL_REPORT.md` is a self-assessment and says so. `EA_REVIEWER_BRIEF.md` is the brief for them.
- **A screen-reader pass, real device scanning, and a restore drill** are manual and not done.
- **The real SFTP client and any SMS provider** (P11).

## Assumptions

- RPO 24 hours and RTO 4 hours are proposals (nightly backup; a trained operator with an off-host copy).
- Heartbeats older than 90 days are folded into daily totals; individual probes are not needed by any figure.
- The load budgets (for example 800 ms for a register page, 15 s for an export) are deliberately loose, to catch a missing index, not to benchmark hardware.

## Owner items

Consolidated, with exact actions, in `docs/OWNER_ITEMS.md`. New this phase: run `sh tests/Support/perf.sh 100000 200000` on the production-shaped host; do the quarterly restore drill; apply the one-line fix to InfoDot's `BackchannelLogoutTest`; arrange the independent reviewers.

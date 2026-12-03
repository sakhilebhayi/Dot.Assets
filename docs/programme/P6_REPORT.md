# P6: support, service levels, incidents and problems

Phase P6 of `docs/ROADMAP.md` (spec sections 18 to 23): a person logs a call, the right line works it, the clock keeps honest time in support hours, and what keeps going wrong is tracked as an incident or a problem.

## What shipped

- **Calls** (sections 18 and 19). A call is an incident, a service request or a maintenance request, with a category, impact and urgency (the priority is worked out from them: critical, high, medium, low), assets and a place it concerns, attachments, and a reference (`CALL-000123`) that never changes. References come from one sequence per organisation taken inside the transaction that creates the call, so two requests never share a number and a call that is rolled back gives its number back. Six real processes logging 30 calls at once produce `CALL-000001` to `CALL-000030` with no gap and no duplicate.
- **Workflow.** New, assigned, in progress, waiting for the requester, waiting for a supplier, escalated, resolved, closed, cancelled. The table of what may follow what is one enum (`SupportStatus::transitions()`) pinned by `tests/Feature/Support/golden/transitions.json`. Escalation moves a call from line 1 to 2 to 3, keeps its reference and its clock, empties the assignee and records every hand-off with its reason. The requester confirms a fix (or says it is not fixed, which reopens it); a resolved call nobody answers is closed after five days.
- **Replies and notes.** A reply is seen by the requester; an internal note is never shown to them and is not a response. The requester answering while the call waits for them puts it back in progress.
- **Service levels** (sections 20 and 21). Support hours, closed days and targets are data (`/support/settings`, System Administrator). A new organisation starts with 08:30 to 16:30 Monday to Friday in Africa/Johannesburg, the 2026 and 2027 public holidays and two service levels: Standard (response 1 to 4 h and fix 2 to 12 h by priority, 90% achievement) and Executive (1 to 2 h and 2 to 4 h, 98%), used for requesters who hold the Executive role. Targets are counted in working minutes from when the call was logged. Waiting stops the fix clock and moves it on by the working minutes the wait lasted (a wait outside support hours moves nothing). A reopened call gets a fresh fix target. A service level can count every hour of every day instead.
- **Warnings and breaches.** The four instants (respond by, warn for that, fix by, warn for that) are stored on the call. `assets:support-evaluate` stamps each warning and breach once (a compare-and-set, so overlapping runs cannot repeat it), records it in the call's history, and tells the assignee (or the line's queue, and the desk for a breach) in the app. The monitoring page does not depend on it: it compares the stored instants with the clock.
- **Monitoring** (`/support/monitor`). Open, unassigned, escalated and waiting calls; calls per line; how open calls stand against each target (within, close, missed); the calls past their fix target; and over 7, 30 or 90 days how many resolved calls met each target, set against what each service level promises. Every figure counts real calls.
- **Major incidents** (section 22). Declared with a severity, linked to incident calls, a log of what was said to the team or to the people affected (it records, it sends nothing), a state (open, mitigated, resolved, closed) and a post-incident review. An incident cannot be closed until its review is written and every call linked to it is finished.
- **Problems and known errors** (section 23). A problem has a statement, impact, root cause, workaround, permanent fix, resolution and what will prevent it happening again; incident calls link to it. It can become a known error only with a root cause and a workaround written, be resolved only with the fix and the resolution, and be closed only with the prevention written and every linked call finished. A known error's workaround is shown on each call linked to it.
- **Permissions.** Eleven new permissions; the three support roles now hold them (the P1 report said they hold nothing). The golden files (`role-matrix.json`, `route-doors.json`) were regenerated; every support route names one permission. See `docs/ROLES.md`.
- **Audit.** Every state change writes an audit entry (`support.call.*`, `incident.*`, `problem.*`, `support.settings.*`).

## The cron decision

`assets:support-evaluate` runs every five minutes and is classified **essential** in `tests/Feature/EssentialCronTest.php` and `config/dot_cron.php`: its whole job is to warn people before a target is missed, tell them when it has been, and close resolved calls nobody answered, which is notifying. Under the owner's essential-only order it therefore keeps running. It reads only open calls through indexes on (organisation, status, due instant). Today the notices are in the app (database notifications); e-mail arrives with the notification engine in P9. If you would rather pause it, remove it from `essential` and move it to `SILENT`; the monitoring page keeps working, but nobody is warned and resolved calls stay unconfirmed.

## Verified

- PHPUnit: 678 tests on SQLite (96 new for P6, 3 skipped as before). New: calendar arithmetic table-driven with a frozen clock across weekends, holidays and an empty calendar; the service levels (targets, pause and resume, reopening, executive service, continuous clock); the workflow, escalation and numbering; evaluator idempotence and auto-close; incidents and problems rules; access through the real routes per role, requester isolation, tenant isolation and the formula guard in the export; six parallel processes.
- Pint, PHPStan level 5 against an empty baseline.
- The signed-in smoke opens every new page as the right person and refuses the others (the page list is kept complete by a test).
- The accessibility sweep was extended with the new pages (see the final results in the pull request).
- PostgreSQL parity runs in CI (`tests-postgres`).

## Assumptions (owner decisions, none blocked the build)

- **The service desk is the line-1 role and also assigns.** The spec has no "support manager"; the desk runs the queue, so it holds `support.assign`.
- **Support hours** are 08:30 to 16:30 Monday to Friday, and **the public holidays** for 2026 and 2027 are filled in from the Public Holidays Act (a holiday on a Sunday is observed on the Monday). They are marked **needing a check** until an administrator confirms each. Add closed days (a strike, a shutdown) on the settings page.
- **Targets** inside the ranges the spec gives: Standard 60/120, 120/240, 180/480, 240/720 minutes (respond/fix, critical to low); Executive 60/120, 60/120, 90/180, 120/240. Warnings at 80%.
- **Executive service** is chosen by the requester's role (Executive), not by a flag on the call.
- **Escalation does not reset the clock**, and **a reopened call gets a fresh fix target** from the moment it is reopened.
- **A call closed more than seven days ago** is not reopened; the person logs a new call.
- **Categories** are a fixed list (hardware, software, network, access, register, facilities, other).
- **Change requests** are a P7 record, not a call kind.

## Deferred

- E-mail and preferences for support notices, and unsubscribe (P9, the notification engine).
- A requester satisfaction rating and a quarterly SLA review (P7, sections 37 to 39).
- Linking a call from the asset's own page (the call form takes asset numbers).
- Custom categories, and per-department service levels.

## Owner items

- Check the seeded public holidays for 2026 and 2027 (the settings page lists them as needing a check) and add any closed days.
- Confirm the Standard and Executive targets, or change them on the settings page.
- Decide how long closed calls and their attachments are kept.
- The earlier items are unchanged: host `.env`, the `assets.infodot.co.za` subdomain, `ECOSYSTEM_SECRET_ASSETS`, the `assets` key in `backups.yml`, mail, approved legal text.

# P7: governance

Phase P7 of `docs/ROADMAP.md` (spec sections 24, 25, 37, 38, 39 and 40, and the support rating P6 left for here): how the service changes, how a release earns its way live, what suppliers promise, where time goes, and how the quarter is reported to an executive. This repository is public, so this report says what was built and checked, not how to attack it.

## What shipped

- **Changes** (section 24). A request is standard, normal or emergency, with a risk and an impact level (1 to 4), the assessments, a plan to undo it, a test plan, a window, and the assets, calls and problems it touches. It cannot be submitted without the risk and impact assessments, the back-out plan, a window and at least one asset. A standard change is pre-approved; a normal one needs two different approvers and an emergency one needs one, from the roles the organisation chooses (`/changes-policies`). The person who asked never decides, nobody decides twice, and a rejection must say why. Approved changes are scheduled: two changes on the same asset may not overlap (a window that ends exactly when another begins is fine), except an emergency change, which may, with the clash written into the audit entry. Then started, carried out, reviewed (outcome and notes) and closed. The table of what may follow what is one enum, pinned in `tests/Feature/Governance/golden/change-transitions.json`.
- **Releases and user testing** (section 25). A release bundles approved changes and a set of tests (steps, expected result, required or not). Each run of a test is recorded with its result, notes and optional evidence (a PDF or picture, checked by its content and kept on the private disk behind a permission). Defects are logged against the release, optionally linked to a call and a run. The gate (`ReleaseGate`) names every unmet condition: no change, a change not approved, no test, a required test that has not passed (only the newest run counts), a pass rate under the organisation's threshold (95% by default), an open defect at or above the blocking severity (default 2). Going live is: testing, ready (gate met), signed off by someone who neither manages the release nor ran a test, approved for deployment by a third person, deployed. Adding a test or reopening sends it back to testing. A release calendar shows windows and planned dates.
- **SLA contracts** (section 37). A supplier contract with dates, a monthly fee, a notice period, the support service level it follows, and per measure (response, resolution, availability) a target, a credit rate per point missed and a cap. Draft, active, expired (once the end date passes, recorded once) or terminated (with a reason). Renewals due are listed inside each contract's own notice period. Credits are worked out from the quarter's real attainment: whole points missed times the rate, never over the cap, as a share of one month's fee; a measure with no data owes nothing.
- **Timesheets** (section 38). One sheet per person per week (Monday to Sunday). Entries carry a day, an activity, time (1 minute to 24 hours, and no more than 24 hours a day in total), an optional contract and an optional call. Submitted for approval, approved by a different person (who may also send it back with a reason), and locked once approved. Utilisation is approved time against the capacity of the weeks chosen (2,400 minutes a week by default); time waiting for approval is shown beside it and never counted. A CSV export defuses spreadsheet formulas.
- **Quarterly service review** (section 39). Generated once a quarter has ended, from the real calls, breaches, incidents, problems and ratings of that quarter in the support calendar's time zone, with the change against the previous quarter and the credit each running contract is owed. The figures are stored once and never change (database triggers on SQLite and PostgreSQL); people write four narrative sections while it is a draft; a different person with the executive's sign-off permission signs it, after which nothing can change. Generating the same quarter again makes a new version until one is signed off. Availability has no source yet (P9) and says so; nothing is estimated. A print-friendly page and a CSV.
- **Rating** (the P6 deferral). The person who logged a call rates it 1 to 5, once, after it is resolved. It feeds the review and nothing else.
- **Executive dashboard** (section 40). Service levels over the last 90 days, open and overdue reconciliation exceptions, verification coverage of the latest project, changes (how many went well, failed, are waiting, are open), contracts active and in their notice period, the audit chain's last check and the data-quality score: real counts only, and a figure with nothing behind it says so.
- **Permissions.** Twenty new ones (`docs/ROLES.md`); the golden files were regenerated.
- **Audit.** Every state change writes an audit entry (`change.*`, `release.*`, `contract.*`, `timesheet.*`, `review.*`, `support.call.rated`).

## Two real bugs this phase found and fixed

- Four models had timestamps switched on for tables that have none (`ChangeApproval`, `UatExecution`, `ContractServiceLevel`, `TimesheetEntry`); the first test run would have failed on the first insert.
- Dates stored by an Eloquent `date` cast are written as `2026-12-07 00:00:00` on SQLite, so an equality lookup on `'2026-12-07'` never matched. That made a second open of the same timesheet week try to insert a duplicate, and made the 24-hours-a-day limit never fire. The governance date columns are now cast `date:Y-m-d`.

## Cron

Nothing is scheduled in P7. A contract whose end date has passed becomes "expired" the first time the contracts list is opened afterwards (recorded once in the audit trail); this is deliberate, because the essential-only cron order would pause a scheduled job and an expiry that depends on a paused job would never happen. Renewal reminders are data on screen (the list and the dashboard); e-mailing them belongs to the notification engine in P9.

## Verified

- PHPUnit on SQLite (724 tests, 3 skipped as before), with 47 governance tests: both state machines against golden tables, approval counts and segregation (requester, same person twice, wrong role, rejection reason), clash detection (overlap, touching, other asset, emergency override recorded), the release gate matrix (each unmet condition, latest run counts, serious defect, three different people to deployment), timesheet arithmetic and locking, utilisation arithmetic, contract credits (rounding up, cap, no data), renewal and expiry, the quarterly review from a planted quarter with a frozen clock (figures, versions, fixed figures, signing rules, immutability in the service and in the database), ratings, evidence checked by content, tenant isolation on every new page, and the audit chain verifying after all of it.
- Pint; PHPStan level 5 against an empty baseline.
- The signed-in smoke opens every new page as the right person and refuses the others.
- The accessibility sweep was extended with the new pages: 534 states (guest, member, administrator and a person with no role; 1440, 390 and 320 px; light and dark) with 0 violations. Screenshots were read; the defects they showed (four icon names the set does not have, which drew a square, a row header with the heavy header rule, and the activate and end controls of a contract run together) are fixed, and a test now fails when a view names an icon that does not exist.
- PostgreSQL parity runs in CI (`tests-postgres`).

## Assumptions (owner decisions, none blocked the build)

- **Who approves:** the default approver roles and counts above (a normal change needs two, an emergency one). All editable at `/changes-policies`.
- **Release gate:** 95% of tests passed and no open defect of severity 1 or 2 (1 is the worst). Editable in the governance settings row; there is no screen for it yet.
- **Weekly capacity:** 40 hours (2,400 minutes), Monday to Sunday weeks.
- **Contract documents** (the spec asks for them) are not built; the contract carries the reference and the supplier, and the P10 document management will attach files to it.
- **Satisfaction rating:** 1 to 5 stars, no reminder to rate (that is a notification, P9).
- **Credits** are a share of one month's fee, counted in whole percentage points missed.

## Deferred

- Notifications (change waiting for a decision goes to the in-app notice only; e-mail is P9), contract documents (P10), availability (P9), the governance settings screen, and a per-person capacity.

## Owner items

- Confirm the default approver counts and roles, the 95% pass threshold and the 40-hour week.
- Decide how long timesheets, test evidence and defects are kept.
- Confirm the credit rule (whole points times a rate, capped, as a share of one month's fee) against a real contract.

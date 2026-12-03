# P4: reconciliation engine and exceptions

Phase P4 of `docs/ROADMAP.md`: set the register against finance. A run compares the asset register with the financial register, the general ledger, the last annual statement and the verification results, and every difference becomes a case someone owns, proposes an answer to and another person decides. Nothing here is a placeholder: every screen has a working backend, tests and an audit record behind it.

## What shipped

- **Two new import kinds**, through the same import engine as P2 (validated, checked, approved by a second person, all rows or none): `general_ledger` and `annual_financial_statement`, with the columns GL account, asset class, opening, additions, disposals, depreciation, closing (and an optional period). Disposals and depreciation are the amounts taken off; a bracketed or negative figure is read as the amount taken off. The file says the date the period ends (and optionally starts). A line that does not roll forward is a warning in the import. A snapshot a run was made from cannot be rolled back.
- **The matching engine**, in layers, each deterministic and switchable in the rules: a confirmed link first, then the asset number, the financial reference, the barcode, the RFID tag and the serial number. A number that two lines, or two assets, share is a duplicate case and never a guess. What is left on both sides is scored from 0 to 100 on description, cost, acquisition date and cost centre; a score above the "possible" line becomes a possible-match case (flagged "high" above the high line) and **is never merged without a person** unless the organisation sets an automatic threshold (0 = never, the default). Two lines never claim one asset; ties go to the lower ids, so the same inputs always give the same cases.
- **Differences found for a matched pair:** cost, carrying value, cost centre, description and acquisition date (each with tolerance rules: a fixed amount and/or a percentage, and days for dates), disposed in finance but present in the register, retired or disposed in the register but active in finance, and physically missing but financially active. Also: in the register and not in finance, in finance and not in the register, duplicate numbers and serial numbers, invalid finance lines.
- **Verification** (optional, one project): assets in scope and carried by finance that nobody verified, assets reported not found while finance still carries them, and codes found that are not in the register.
- **Ledger roll-forward** (`RollForward`): opening + additions - disposals - depreciation against the closing balance for every ledger and statement line; the ledger's closing against what the financial register and the asset register hold for the same GL account; and the previous statement's closing against the ledger's opening.
- **This year's additions** (`Additions`): ledger additions, register additions, financial register additions, how many were verified and how many not, how many have no financial record, duplicate additions and the value difference.
- **Cases.** Every difference is one case, `EX-000123`, numbered per organisation and never reused, with a typed reason, a first step in words, an owner and a due date (the rules say how many days), an age, and a history from the audit chain. A case is closed by a proposal one person makes and a different person decides (`ApprovalGuard`): update the register to agree with finance, flag the finance record, accept the variance with a reason, write the asset off, register it as a new asset, or confirm that two records are the same asset (a link every later run reads first). Anything that changes the register goes through `AssetChanges` with the second person's decision standing as the approval, and is refused if the register has moved since the difference was found. Bulk steps (assign, propose, approve, turn down) check every case on its own and list the ones refused.
- **Runs.** A run copies the rules in force and names the snapshots it was made from, so it can always be explained. Runs over the same period and scope are versions of one series: starting the same inputs while one is waiting returns that run; after one finished it needs an explicit "run again", which makes the next version and replaces the first version's open cases (owner and due date carry over). It runs on the queue with a phase and a count the page shows, one atomic claim so a second delivery does nothing, and a failed run leaves nothing behind.
- **Sign-off.** A run is signed off by someone other than the person who started it, once every case is resolved and only if it is the newest version. After that nothing in it can change: the service refuses, and a database trigger (SQLite and PostgreSQL) refuses any update or delete of its cases and roll-forward lines.
- **Pages.** Reconciliation (start a run, history), a run (cases with filters and bulk steps, ledger roll-forward, this year's additions, ageing, sign-off), a case (what differs, propose, decide, owner and due date, history) and the matching rules. CSV downloads of the cases and the roll-forward, spreadsheet formulas defused.
- **Permissions** (all for the whole company): `reconciliation.view`, `.run`, `.work`, `.decide`, `.signoff`, `.configure`, `.export` (golden files updated; see `docs/ROLES.md`).
- **Audit.** `reconciliation.run.started`, `completed`, `failed`, `signed_off`; `reconciliation.exception.assigned`, `proposed`, `approved`, `rejected`; `reconciliation.rules_changed`; `reconciliation.exported`. One entry per run, not one per case (a run can raise tens of thousands).

## Verified

- PHPUnit: 509 tests on SQLite (55 new for reconciliation: matching layers and thresholds against a planted-differences fixture, tolerance edges, ledger and statement imports, roll-forward arithmetic, additions, run versions, idempotent start and claim, carry-over, sign-off rules, immutability in the service and in the database, proposal and decision with segregation of duties, every resolution kind, bulk steps, organisation isolation, CSV, rules). The reconciliation, import, audit and access tests also pass on PostgreSQL 16 (this found two real differences, both fixed: the kind columns were too short for `annual_financial_statement`, and a date grouping that SQLite accepted).
- **Scale:** 50,000 assets against 50,000 financial lines with planted differences: every one found; the run used about 22 MB of memory above its start (bound asserted at 80 MB) and finished in seconds on SQLite.
- Pint, PHPStan level 5 against an empty baseline, `composer audit`, `npm audit`.
- The signed-in smoke (with production caches) opens the new pages as the right people and refuses the others.
- The accessibility sweep over the new pages (run, roll-forward, additions, case, rules, list) at 1440 and 390 px, light and dark: 0 blocking violations, no sideways scroll, also at 320 px. `impeccable detect` on the new views and styles reports nothing. Two defects the screenshots showed were fixed (a wrapping badge, a squeezed table caption on a phone).

## Assumptions (owner decisions, none blocked the build)

- **Ledger and statement layout.** Files with the columns above, amounts in rand, dates day first. The real extracts and their schedule are yours to confirm; a different column name is an alias, a different layout is a new handler.
- **What is not an exception.** A disposed finance line with no asset in the register agrees; an asset that is planned, procured, received, pending approval, archived (and not disposed) or in a duplicate group's second place is not listed as missing.
- **Fuzzy scoring weights** (description 40%, cost 30%, date 15%, cost centre 15%) are fixed; the thresholds, layers and tolerances are rules. A side with more than 5,000 unmatched records skips the possible-match layer and the run says so.
- **Verification** is one project per run and only the "present" and "not found" outcomes and unregistered codes are used.
- **Everything is for the whole company:** a role narrowed to a department or cost centre cannot reconcile.

## Deferred

- Scheduled and API-fed ledger and statement loads (P11); notifications of due and overdue cases (P9); dashboards and the report builder over reconciliation (P8); movement and disposal records that a write-off would create (P5). A write-off here retires and disposes the asset through the existing lifecycle.
- Re-matching an approved run's cases when a link is confirmed later happens in the next version, never in the approved one.

## Owner items

- Confirm the ledger and statement extract layouts and how often they arrive.
- Decide the default tolerances, and whether anything may link automatically (the default is never).
- The earlier items are unchanged: host `.env`, the `assets.infodot.co.za` subdomain, `ECOSYSTEM_SECRET_ASSETS`, the `assets` key in `backups.yml`, mail, approved legal text, how long import files and scan photographs are kept.

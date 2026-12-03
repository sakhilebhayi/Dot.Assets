# P5: movement, condition and disposal

Phase P5 of `docs/ROADMAP.md`: move assets under control, assess what state they are in, and dispose of them with two approvals. It also closes the deferrals that P3 and P4 recorded for this phase.

## What shipped

- **Movements** (spec section 16). A request names the assets (one or up to 200, by number or barcode), what changes (department, cost centre, location, custodian), why, the day they leave and the day they are expected. The same guards apply to every asset: the person must be allowed to move it, it must be approved and not archived, retired or disposed, it must not already be in another open movement or a disposal, and it must not already be there. If any asset fails, nothing is made and each failing asset is named with its reason. A second person approves or rejects (a rejection needs a reason, and an approver must be allowed to approve for every asset in it). Sending it off sets the expected day. At the other end each asset is scanned (asset number, barcode or RFID tag; scanning twice changes nothing), and only a confirmation applies the move: each scanned asset takes the new place through `AssetChanges` (one history row per field, one audit entry per asset, source `movement:MV-000001`). An asset the register changed in the meantime, or that was archived or disposed of, is skipped with a note and never overwritten; assets that were not scanned are marked not received and stay where the register says. A custodian who signs in is the only person who can acknowledge arrival; for one who does not, a holder of `movements.receive` does it on their behalf and the movement says so.
- **One asset, one open piece of work.** `open_asset_id` on movement lines and on disposals carries a unique index, so two requests at the same moment cannot both hold an asset. A retirement or disposal by the lifecycle form, and a reconciliation write-off, are refused while a movement or disposal is open.
- **Overdue.** A movement on the way and past its expected day is flagged on the list, the page and a filter (the day itself is not late). Notifications of overdue movements wait for P9.
- **Condition** (spec section 17). Assessments are dated, never edited, and record who looked, the condition, notes and up to four photographs (the same cleaning as scan photographs: identified by content, re-encoded as JPEG, metadata dropped, private disk, shown only through an authorised address). The asset's condition and `last_assessed_on` follow the newest assessment through `AssetChanges`; a late entry for an earlier day is kept in the history and changes nothing. The scale is code (new, excellent, good, fair, poor, damaged, beyond economical repair, obsolete, missing, ranked best to worst); each organisation chooses which it offers and what it calls them (a value that live assets hold cannot be switched off), how many steps down is a deterioration (default 2, 0 switches it off), how often assets are assessed (default 12 months, a category may set its own, 0 means not on a schedule) and how old a verification may be before it is stale (default 12 months). Pages: the condition overview with counts, what is due (never assessed first), what dropped at its latest assessment, recent assessments, the assess page with history, and the settings.
- **Disposal** (spec section 6). One asset per disposal, with the method (sale, auction, trade-in, donation, transfer out, scrap, loss or theft, write-off), the date, the proceeds (only for sale, auction and trade-in), the buyer or recipient (needed where there is one), a reason and supporting documents. The chain is: requested, approved for the asset side by a second person, approved for finance by a third (the default; switchable per organisation, then two people are enough), carried out. Carrying out moves the asset to Disposed through the lifecycle machine (retired first when it has to be), fixes the carrying value and the gain or loss (proceeds less carrying value), and leaves the audit trail. Nobody decides their own request, and the two approvers are different people. A disposal register page and CSV list them with totals.
- **Every road to Disposed leaves a disposal record.** An approved lifecycle request for Disposed and a reconciliation write-off (P4) both create a completed disposal. A write-off made from a case points back at it (`exception_id`, unique), and the case shows the disposal; the disposal shows the case.
- **Last verified** (P3 deferral). `assets.last_verified_at` follows the newest present scan by when it was made (a late replay of an older scan never moves it back); it is back-filled from existing scans and shown on the asset page.
- **Stale verification** (P3 deferral). The data-quality page now measures verification once any asset has been scanned present: the share of assets seen in the last N months, with a check that lists the ones that were not.
- **Documents** on movements and disposals: PDF or a picture, up to 8 MB and ten per record, identified by content, private disk, downloaded only as an attachment.
- **Asset page.** Last assessed and last verified, a Condition tab, a Movements tab, and Assess, Move and Dispose buttons for those allowed.
- **Permissions** (14, golden files updated; see `docs/ROLES.md`). **Audit:** `movement.requested`, `approved`, `rejected`, `dispatched`, `item.received`, `completed`, `cancelled`, `exported`; `condition.assessed`, `asset.condition_assessed`; `disposal.requested`, `asset_approved`, `finance_approved`, `rejected`, `completed`, `cancelled`, `recorded`, `exported`; `settings.register.updated`; `category.assessment_interval.updated`; `movement.document.added`, `disposal.document.added`.

## Verified

- PHPUnit on SQLite (new tests: movement and disposal state machines pinned, the lifecycle paths to Disposed pinned, every movement rule including bulk partial failure, approval and acknowledgement rules, overdue with a frozen clock, condition grades and deterioration, due lists against category intervals, the scale and its refusals, photographs, last-verified and the stale check, the whole disposal chain with proceeds and gain or loss, the other roads to Disposed, tenant isolation on every new page and download, formula guards on both exports); PostgreSQL parity runs in CI.
- Pint, PHPStan level 5 against an empty baseline.
- The signed-in smoke opens the new pages (with a movement, a disposal, two documents and an assessment in the seed) as the right people and refuses the others.
- The accessibility sweep over the new pages (guest, member, administrator and a person with no role, at 1440, 768 and 390 px, light and dark): 366 states, 0 blocking violations; a second round at 390 and 320 px, 122 states, 0 violations, no sideways scroll. `impeccable detect` on the new views and styles reports nothing. A look at the screenshots turned up two defects (the condition scale repeated its labels in a table that read badly on a phone, and history lines showed raw action names); both are fixed.
- 582 tests on SQLite (73 new for P5, 3 skipped, inherited).

## Assumptions (owner decisions, none blocked the build)

- **Condition values** are fixed in code and the organisation chooses which to offer and what to call them; adding a value of its own is not offered (it would touch every import, filter and scan). Say if you need it.
- **A disposal is one asset at a time**, so each has its own approval and its own gain or loss.
- **Disposal needs finance by default** (three people). The setting is on the Condition scale and schedule page.
- **Dates are plain days**, and "overdue" means the day after the expected day.
- **A movement changes only the fields it names**; the lifecycle (including "transferred") is not changed by a movement.

## Deferred

- Notifications of overdue movements, assessments that are due and disposals waiting for a decision (P9).
- Movement of an asset the register holds without a department (it is outside every department-confined role, as before).
- Custom condition values, and assessment photographs on the asset's own page (P10 with documents).
- Dashboards over movement, condition and disposal (P8).

## Owner items

- Confirm that three people for a disposal is what you want, or switch finance off.
- Decide how long condition photographs, movement documents and disposal documents are kept.
- The earlier items are unchanged: host `.env`, the `assets.infodot.co.za` subdomain, `ECOSYSTEM_SECRET_ASSETS`, the `assets` key in `backups.yml`, mail, approved legal text, and retention periods for import files and scan photographs.

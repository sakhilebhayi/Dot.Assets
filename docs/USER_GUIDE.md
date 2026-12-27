# User and administrator guide

How to do the work in Dot.Assets, area by area. Who may do what is in `docs/ROLES.md`; what is accepted as working is in `docs/uat/ACCEPTANCE.md`. Page addresses are given so a guide can be linked from a help desk. If a menu item is missing, your role does not include it.

## Signing in and the first visit

Sign in through InfoDot; Dot.Assets never sees a password. The InfoDot **owner** of a company becomes System Administrator the first time they open the register. Everyone else sees only the overview until an administrator gives them a role (`/access`). Switch company in the header if you belong to more than one; a personal workspace has no register.

## Asset management (`/assets`)

- **Register an asset**: Assets, New asset. Money is entered in rands. The number is made for you. A new asset, and any change to department, cost centre, location, custodian, cost, value, depreciation or GL account, waits for **a second person** (`/approvals`); you cannot approve your own request.
- **Equipment from Dot.Finance** (when switched on): a delivered order there has **Add to Dot.Assets** beside each item marked as equipment. It opens the same form with the description, supplier, order number, date and price filled in. Check the price against the supplier's bill. An order of three is three assets, one after the other, and no more can be added than were delivered. A second person approves each one, as always.
- **Find**: search box (number, barcode, serial, RFID, description, location, cost centre, custodian) and filters; the global search (`/search`) also finds calls, cases, incidents, changes, contracts, documents and work orders you may see. Typing exactly one asset's number or code opens it.
- **Lifecycle and condition**: the lifecycle runs from planned to disposed with allowed steps only; record condition on the asset or in `/conditions`.
- **Documents**: attach PDFs, Word, Excel or pictures on the asset page (`/documents` lists them all); a new version keeps the old ones; removing needs a reason.
- **Move** (`/movements`): request with a reason, a second person approves, dispatch, scan at the other end, confirm. The register changes only when the receiving end confirms.
- **Dispose** (`/disposals`): request, asset-side approval, finance approval (three people by default), complete.
- **Archive or restore** an asset from its page; nothing is ever erased.
- **Structure** (`/structure`): departments, cost centres, locations, categories, custodians. Archive instead of deleting.

## Importing data (`/imports`)

Upload a CSV or Excel file, choose the kind (asset register, structure, financial register, general ledger, annual statement), map its columns once (a saved mapping is reused), read the check report (bad rows are listed by row number; good rows are kept), submit. A second person approves; only then does anything change. A rollback withdraws exactly what the batch added. `/quality` shows data-quality checks over the whole register.

## Verification (`/verification`)

1. A manager drafts a project (scope by department, cost centre or location, dates), names verifiers and starts it.
2. Verifiers open **Scan station** on a phone (camera), a handheld reader or a serial RFID reader. It works offline and syncs when the connection returns; the same scan sent twice is one scan. Photograph, note and record condition, place and custodian.
3. Closing the project turns every asset never scanned into a finding.
4. An independent supervisor decides each finding; a decision that changes the register goes through the same approval route as any edit. Then the supervisor approves the results. Nobody who took part can.

## Reconciliation (`/reconciliation`)

Import the financial register (and ledger or statement if used), then **Start a run**. Each difference is one numbered case (cost difference, in finance not in the register, and so on). Give a case an owner and a due date, **propose** how it ends (accept the variance, update the register, flag to finance, write off), and a second person **decides**. A run is signed off when every case is decided, by someone who did not start it; after that it is frozen. Matching rules and tolerances are under `/reconciliation-rules`.

## Reports and dashboards (`/reports`, `/dashboards`)

Thirteen reports (assets, movements, condition, disposals, verification, discrepancies, exceptions, support, changes, releases, timesheets, quality, audit). Choose columns, filters, grouping and sort; print; export CSV or Excel (every export is on the audit trail). Save a report, share it with a role, and schedule it (it is e-mailed to you only). Each role has its own dashboard at `/dashboard` and `/dashboards`.

## Support, incidents and problems (`/support`, `/incidents`, `/problems`)

- **Log a call**: Support, New call (what, impact, urgency, the assets involved). You get a reference and see only your own calls.
- **Work a call** (service desk and engineers): assign, start, wait for someone, resume, **escalate with a reason** to the next line, resolve with a resolution and root cause. The requester confirms or the call closes itself after the quiet period; they may rate it.
- **Service levels**: targets are counted in business hours (hours and public holidays are on `/support/settings`). `/support/monitor` shows what is close to a target or past it; a warning and a breach are raised once each.
- **Incidents**: declare one for a major disruption with a severity, link calls, post updates (internal or public), mitigate, resolve, write the post-incident review, close. **Problems** group repeat incidents and record the root cause.

## Change, release and governance (`/changes`, `/releases`, `/contracts`, `/reviews`, `/timesheets`, `/governance`)

- **Change request (RFC)**: what changes, risk and impact, assessments, back-out plan, test plan, window and assets; submit; approvers decide (normal, standard and emergency changes have their own rules, `/changes-policies`); schedule, implement, review, close.
- **Release and UAT**: group approved changes into a release, add tests, move to UAT, run each test (pass, fail, blocked; only the latest run counts), log defects, move to Ready; an executive signs off the testing and a **different** executive approves deployment. The calendar is `/releases/calendar`.
- **Contracts**: service-level contracts with targets and a credit rule that is applied to the quarter's results.
- **Quarterly review**: generate for a finished quarter (figures are counted from the real calls and the recorded availability and then frozen), write the summary, a second executive signs. `/governance` is the executive view.
- **Timesheets**: enter your week by day and activity, submit; a manager approves or sends back with a reason.

## Search, documents, automation

`/search` (everything you may see), `/documents` (the library), `/automation` (twelve fixed checks that tell people when something needs attention: failed imports, open incidents past a number of days, service-level breaches, verification behind schedule, open reconciliation cases, a management summary, stale assets, support activity, a service-level report, a reconciliation summary, a quarterly draft review, integrations in trouble). Rules start **off**; dry-run shows what a rule would say without telling anyone; a rule never approves, signs off or edits the register.

## Notifications (`/account/notifications`)

Choose per category whether you want a heads-up in the app (always on) and by e-mail (opt-in), a daily digest instead of one at a time, and quiet hours. Heads-ups that arrive during your quiet hours, or that you chose to get as a digest, are kept and e-mailed together (when the quiet hours end, or once a day) even if you switched them off in the app. Quiet hours need both a start and an end. Every opt-in e-mail has an unsubscribe link, good for a year; opening it shows a button, and the e-mails stop only when you press it. You can add a mobile number for texts about the three urgent kinds (service-level breach, escalation, incident declared).

## Administration (System Administrator)

| Where | What |
| --- | --- |
| `/access` | Give and remove roles (narrowed to a department or cost centre if needed). The last administrator cannot be removed. |
| `/operations` | Health of the service: heartbeat, availability, failed notices, storage, last backup. |
| `/operations/backups` | Take a backup, restore-test one. |
| `/operations/availability` | Availability from heartbeats and recorded outages; record a planned or unplanned outage. |
| `/operations/storage`, `/operations/capacity` | Quota (default 5 GB per company), warnings at 80% and 95%, retention periods, orphan files, daily capacity figures. |
| `/operations/security` | Failed sign-ins, refused requests, active sessions (end one), the security settings in force. |
| `/operations/notifications`, `/operations/settings` | Delivery results (no message text), failed deliveries, the organisation's currency. |
| `/maintenance` | Maintenance plans and work orders. |
| `/integrations` | API tokens (`/integrations/api`), webhooks, scheduled import sources, SMS status. |
| `/audit` | The audit trail: filter, export, **Verify chain**. |
| `/support/settings`, `/conditions-settings`, `/changes-policies`, `/reconciliation-rules` | Business rules for each area. |

The API is described at `/api/v1/openapi.json` and `/integrations/api`; a token can do only what its owner may do, and stops working the moment the owner loses the role.

## If something looks wrong

Refused? You will be told why in plain words; an administrator can see refusals on `/operations/security`. Cannot see an asset? Your role is narrowed to a department or cost centre. A number looks wrong? Open its history; every change shows who, when and why. Anything else: `docs/RUNBOOK.md`.

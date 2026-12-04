# Dot.Assets roadmap

The spec of record is `docs/MASTER_BUILD_PROMPT.md` (54 sections). The prototype in `prototype/` proved the workflows in a browser; each phase below ports one slice into the Laravel platform with real storage, real permissions and an audit record, then deletes nothing from the prototype until the phase is live.

Rule for every phase: no UI without a working backend, one PR per phase, merge on green CI, deploy only after a verified backup.

| Phase | What ships | Spec sections |
| --- | --- | --- |
| **P0** (this chassis) | Sign-in through InfoDot, company access, profile and security, health checks (`/up`, `/ready`), shell, CI, deploy | 3 (stack), 26 (system administration, partly) |
| **P1** Foundation (done) | Organisations, departments, cost centres, locations, categories, custodians, roles and policies, segregation of duties, the hash-chained audit log, the asset register with lifecycle, approvals and change history. See `docs/programme/P1_REPORT.md` | 1, 2, 4, 5, 6, 28 |
| **P2** Import (done) | Controlled imports (all rows or none), validation report, mapping, import history, rollback, the financial register as a snapshot, the first data-quality checks | 29, 43 (data quality, first checks) |
| **P3** Verification (done) | Verification projects (scope, period, verifiers), the scan station (barcode reader, camera, RFID reader), the offline queue and sync, photographs, discrepancies decided by a second person, the close-out report | 7, 8, 9 |
| **P4** Reconciliation (done) | Layered matching engine with confidence, tolerances and configurable rules, register against financial register, ledger and statement roll-forward, current-year additions, exceptions as cases with owner, due date and a second person's decision, run versions and sign-off | 10, 11, 12, 13 |
| **P5** Movement and condition (done) | Movement requests with approval, sending off, scanning at the other end and confirmation; condition assessments with photographs, history, schedule and deterioration flags; disposals approved by the asset side and by finance and carried out; the last-verified column and the stale-verification check. See `docs/programme/P5_REPORT.md` | 6 (disposal), 16, 17 |
| **P6** Support (done) | Support calls with a gapless per-organisation reference, the workflow desk to confirmation with three lines of escalation that keep the reference, a service-level engine over business-hours calendars (hours, holidays and targets are data), warnings and breaches, a monitoring page, major incidents with a communication log and a post-incident review, problems and known errors | 18, 19, 20, 21, 22, 23 |
| **P7** Governance (done) | Change requests with approval by different people and clash detection on the same assets, releases with user acceptance tests, evidence, defects and a gate that must be met before sign-off, approval and deployment, a release and change calendar, SLA contracts with credits, weekly timesheets with utilisation, the quarterly service review (figures fixed once, signed off by an executive), the support rating, an executive dashboard of real counts | 24, 25, 37, 38, 39, 40 |
| **P8** Reporting (done) | A catalogue of thirteen reports built only from whitelisted columns and filters, a builder with grouping and totals, saved and shared reports, schedules kept as data (delivery needs P9), CSV, Excel and print views with an audit entry for every export, five role-aware dashboards and accessible charts that are also tables | 14, 15, 46 |
| **P9** Operations (done) | The notification engine (queued app and e-mail notices, preferences, digest, quiet hours, one-click unsubscribe, delivery log, failure alerts), maintenance plans and work orders, availability from heartbeats and outages, storage quotas and retention (default: keep for ever), capacity snapshots, verified SQLite backups with a restore test, the security log and sessions, scheduled-report delivery inside the organisation, the organisation's currency, trend charts | 27, 32, 33, 34, 35, 36, 49 |
| **P10** Search and documents | Global search, document management, automation engine | 41, 42, 44 |
| **P11** Integration | REST API and documentation, webhooks, ERP and SFTP scheduled imports, e-mail and SMS | 30, 31 |
| **P12** Hardening | Performance targets, reliability, acceptance tests for the twenty scenarios, enterprise audit | 45, 47, 48, 50, 51, 52, 53, 54 |

## Decisions needed before a phase can start

- **P1:** the account-deletion rule (anonymise; the audit trail keeps a reference), and which InfoDot roles map to register roles.
- **P3:** which scanner hardware the field staff use (HID barcode readers work everywhere; camera scanning needs Chrome, Edge or Android; serial RFID needs Web Serial).
- **P4 (assumed, to confirm):** the general ledger and the annual statement arrive through the import engine as files with the columns GL account, asset class, opening, additions, disposals, depreciation, closing (amounts in rand, dates day first). The real extract layouts and the schedule are the owner's to confirm; a new layout is a new column alias, not new code.
- **P11:** whether the ERP and SFTP integrations are in scope for the first customer.

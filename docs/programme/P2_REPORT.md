# P2: controlled imports and data quality

Phase P2 of `docs/ROADMAP.md`: bring an existing register in from CSV or Excel without ever half-importing it, and measure the register's quality. Nothing here is a placeholder: every screen has a working backend, tests and an audit record behind it.

## What shipped

- **Upload.** CSV (UTF-8 with or without a byte-order mark, or Windows-1252; comma, semicolon, tab or pipe; quoted cells with line breaks) and `.xlsx`. The file is identified by its first bytes, not its name; an old `.xls`, a workbook with macros, a password-protected one, a zip called CSV, a PDF or a program is refused with a plain reason. The file is kept on the private disk under the organisation and never served. The same file for the same kind is the same batch (its fingerprint is the batch key), so a double click or a retry cannot create a second one.
- **Safe readers.** Both stream: memory does not grow with the file (a 50,000-row file is checked in a few seconds with the peak held under 120 MB in the test). The `.xlsx` reader never calculates anything (a formula cell is read as the value Excel saved, and the person is told), refuses XML that declares a document type or entities, and refuses a workbook that unpacks past its limits (entry count, total unpacked size, unpacked-to-packed ratio, shared-string count). Dates are recognised from the cell's number format, in both the 1900 and 1904 systems.
- **Seven kinds of file.** Asset register, financial register, departments, cost centres, locations, asset categories and custodians. Each has a downloadable template with a sample row.
- **Column mapping.** Suggestions from the names people use, a saved mapping per company and kind, a choice of sheet for a workbook, a preview of the first rows, and the options each kind needs (update or create only; the lifecycle of new assets; the "as at" date of a financial register).
- **The check.** A read-only pass over every row that produces a row-level report: errors, warnings, duplicates in the file and against the register, unknown or archived or ambiguous locations, cost centres, departments, custodians and categories, bad dates and amounts, controlled lists, a cost centre that belongs to a different department. The counts are exact; the report keeps the first 20,000 lines. The report downloads as CSV with a formula guard.
- **Approval.** A file with errors cannot be sent for approval: an import is all rows or none. A second person approves or rejects (`ApprovalGuard`; the uploader can never decide their own batch, whatever their role). Approval starts the import.
- **The import.** One transaction (IMMEDIATE on SQLite). The step into "applying" is a single atomic update, so a second delivery of the job finds nothing to claim. The file is read again inside the transaction and every row re-checked against the register as it is now; if anything no longer passes, nothing is imported and the first reason is shown. Every created or changed asset goes through `AssetChanges` with the source `import:<batch>`: one audit entry per asset, a history row per field, `approved` status. The batch's approval stands for the per-asset approval of sensitive fields.
- **Rollback.** Only when nothing has touched what the import did. It checks every record first and, if anything changed, changes nothing and lists up to twenty reasons. Created assets are withdrawn (archived, with their number, barcode and RFID tag released as recorded changes) because an asset's history is never deleted; updated assets and structure rows go back to what they were; created structure rows are removed if nothing uses them; a financial register's lines are removed.
- **Financial register.** Kept as its own snapshot (`financial_register_lines`) as at a date and never touches the asset register. P4 reconciles against it.
- **Data quality.** `/quality`: completeness, uniqueness, location accuracy and (once a financial register is applied) financial match, as real counts with examples that link to the assets; plus odd asset numbers, archived location, cost centre, department and custodian, cost centre and department that disagree, and records not touched in 24 months. The score is the average of the parts that can be measured today; verification reads "not measured" until P3. A register with no assets has no score.
- **Imports page.** A state bar (uploaded, columns matched, checked, approved, imported), the facts of the check, the report, and the decision and rollback forms for those who may use them. A running check or import shows its row count and updates itself.
- **Permissions.** `imports.view`, `imports.upload`, `imports.approve`, `imports.rollback`, `quality.view` (golden files updated). They need a role that covers the whole company.
- **Audit trail.** `import.uploaded`, `mapped`, `validated`, `submitted`, `approved`, `rejected`, `applied`, `failed`, `cancelled`, `rolled_back`, plus `asset.imported`, `asset.import_withdrawn` and `asset.import_rolled_back` per asset.

## Verified

- PHPUnit: 401 tests on SQLite (3 skipped, inherited), including 60 for imports; the 72 import-directory tests also pass on PostgreSQL 16 locally.
- Pint, PHPStan level 5 against an empty baseline.
- The signed-in smoke with production caches opens the new pages as the right people (and refuses the others).
- The accessibility sweep: 204 states, 0 violations; checked at 320 and 390 px with no horizontal scroll. `impeccable detect` reports nothing.
- Failure paths: a forced failure on the third row leaves no asset, no history row and no audit entry from the apply, and the chain still verifies; a register that changed between the check and the approval stops the import whole.

## Assumptions

- Dates are read day first (`04/05/2025` is 4 May).
- Amounts are in rand; a negative amount is an error.
- A blank cell never clears a value that is already in the register, and an unmapped column is never touched.
- The lifecycle of an existing asset is never changed by an import (it moves through its own workflow): the column is ignored with a warning. New assets take the lifecycle in the file, or the one chosen on the mapping page (default In service).
- An asset number that differs from another only by capitals counts as the same number.
- A new asset that arrives through an approved import is registered as approved; the batch approval is the second person.

## Operational notes

- A large apply holds the database write lock for as long as it runs (one transaction): run big imports at a quiet time. The queue's `retry_after` is now 3,700 seconds (`DB_QUEUE_RETRY_AFTER`) so a long import is never started a second time; the two import jobs set their own timeouts.
- Imports need the queue worker, which the essential-only cron order keeps running.
- Applied files are kept (they are the evidence of what was imported); a cancelled or rejected file is deleted. A retention period for them is an owner decision.

## Deferred

| What | Why | Phase |
| --- | --- | --- |
| Scheduled and ERP/SFTP imports | Need the integration layer | P11 |
| Creating missing structure while importing assets | Deliberately not done: import the structure first, so a typo cannot create a department | not planned |
| E-mail to approvers when an import waits | Notifications arrive with P9 | P9 |
| Verification part of the quality score | Needs verification projects | P3 |
| Stale-record check by verification date | Needs verification history; today it uses the last change | P3 |
| Import of custom fields and attachments | Need the document store | P10 |

## Owner items

- Decide how long an applied import file is kept.
- Choose the day-first date rule (or tell us if the register uses month first).
- The same as before: host `.env`, subdomain, `ECOSYSTEM_SECRET_ASSETS`, the `assets` key in `backups.yml`, and approved legal text.

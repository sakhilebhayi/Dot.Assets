# P8: reports, dashboards and visualisation

Phase P8 of `docs/ROADMAP.md` (spec sections 14, 15 and 46): a report engine that cannot be talked into running anything it was not written to run, dashboards built from the same reports, and charts that are also tables. This repository is public, so this records what was built and checked, not how to attack it.

## What shipped

- **A catalogue of thirteen reports, as code.** Asset register, register gaps, movements, condition assessments, disposals, verification results, verification discrepancies, reconciliation exceptions, support calls and service levels, timesheet entries, changes, releases and the audit trail. Each report defines the table it reads, its joins, its columns, its filters, its default columns and sort, and the permission that already guards the same data.
- **A whitelist, not a query language.** A person chooses columns, filters, a sort and a grouping by key. `ReportSpec` checks every key against the report's own and every value against its filter kind (text, one of a list, a date, a tick box); anything else is refused with a message, never run. Values are bound as parameters; the keys only ever select SQL written in code. The audit trail report leaves the recorded before and after values out.
- **The two conditions no report can forget.** `ReportRunner` is the only place a report becomes SQL, and it adds the organisation, then the role scope: a role covering the whole organisation sees every row; a role narrowed to a department or cost centre sees only rows of assets inside it; data that is not about an asset is closed to a narrowed role. The same rule holds on the page, the totals, the groups, the print view, the exports and the dashboards.
- **The builder.** Choose a report, its filters, columns, sort and grouping; run it; sort by any column; page through the rows (50 a page); see the totals of the columns that add up over every row the filters leave, not only the page.
- **Saved reports.** The choices (never SQL) are stored per person, private until the owner shares them with the organisation; a stored choice the report no longer offers is refused, not trusted. Only the owner shares, schedules or removes one.
- **Schedules, as data.** Daily, weekly or monthly, as CSV or Excel. **Nothing is sent**: delivery by e-mail starts with the notification engine (P9), and the page says so where the schedule is kept.
- **Exports.** CSV (with a byte-order mark, a formula guard on every cell) and Excel (a small writer of our own: text is always an inline string, never a formula, a text that would read as one gets the same apostrophe, control characters are dropped, the sheet name is cleaned). Both stream a chunk at a time, so 50,000 rows never sit in memory together; the export holds the first 50,000 rows and the page says when there are more. **Every export is an audit entry** (who, which report, the choices, the number of rows, the format).
- **A print view** (up to 2,000 rows) without the menu, buttons or hint, with who printed it, when, and the filters in words.
- **Five role-aware dashboards.** Executive, Asset manager, Finance, Verification, Support. Every widget is a grouped run of a catalogue report, so a dashboard can only show what the same person could open as a report; a widget a person may not run is not there; a dashboard with nothing they may run is a 404. The ones made for a role the person holds are listed first. Each widget links to the report behind it.
- **Charts that are tables.** `<x-chart.bars>`: a list of words (label, bar, number) where the bar is an SVG shape sized by attributes (no inline style, no script, nothing for the nonce policy to refuse), so colour is never the only encoding; the same figures are offered as a table under every chart; an empty chart says why it is empty.
- **Permissions.** Three new ones (`reports.view`, `reports.build`, `reports.export`); the golden files were regenerated. `docs/ROLES.md` has the section.
- **Audit.** `report.saved`, `report.shared`, `report.unshared`, `report.scheduled`, `report.unscheduled`, `report.deleted` and `report.exported`.

## Cron

Nothing is scheduled. A report schedule is data until P9 delivers it.

## Verified

- PHPUnit on SQLite (747 tests, 3 skipped as before) with 32 report tests: unknown or malformed columns, sorts, groups and filters are refused; a value that tries to close a string or add a statement is bound and finds nothing; a department-confined person sees only that department on the report, the totals, the groups, the print view and the CSV; data that is not about an asset is closed to them; another organisation's rows and saved reports are never seen; the totals add up over every row; every report and every groupable column runs on an empty organisation; the CSV and Excel exports defuse formulas and write one audit entry each; the Excel file has no formula element; a read-only person can read but not save or export; the saved-report lifecycle (save, name clash, private then shared, only the owner shares or removes, schedule, remove); every figure on a bar is also in the table; and 50,000 rows stream with the peak memory growth under 40 MB.
- The same report, access and permission tests pass on PostgreSQL 16.
- Pint; PHPStan level 5 against an empty baseline.
- The signed-in smoke opens every new page (and a saved report) as the right person, and refuses a person with no role.
- The accessibility sweep was extended with the new pages: 612 states (1440, 390 and 320 px, light and dark, report builder, grouped report, print view and every dashboard) with 0 violations. Screenshots were read; the one defect they showed (a grouped report printed its figures twice, once under the chart and once in the table) is fixed.

## Assumptions (owner decisions, none blocked the build)

- **Export cap:** 50,000 rows per export (the same cap as the other exports), 2,000 on the print view.
- **Scope of non-asset reports:** support, change, release, timesheet and audit reports need a role that covers the whole organisation. A department-confined person does not see them.
- **Time zone:** date and time columns show in the organisation's time zone; a date filter on a time column compares the day as stored (UTC).
- **Charts:** one chart type (horizontal bars). Trend lines and stacked charts are not built; a chart that cannot be read as a list of words is not built.

## Deferred

- Delivery of scheduled reports by e-mail (P9).
- Printing to PDF on the server (the browser's print command is used).
- Trend charts over time and the availability figure in the quarterly review (P9).
- Per-column display formats and a pivot of two groupings.

## Owner items

- Decide whether a scheduled report should be e-mailed to people outside the organisation (the plan assumes it is only ever sent to the person who kept the schedule).
- Decide how long saved reports and export audit entries are kept.

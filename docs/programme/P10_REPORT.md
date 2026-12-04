# P10: search, documents and automation

Phase P10 of `docs/ROADMAP.md` (spec sections 41, 42 and 44), and the two deferrals P5 left for it (the organisation's own condition values, and photographs on the asset's own page).

## What shipped

- **Global search** (`/search`, a Search entry in the navigation). One box finds an asset by number, barcode, serial number, RFID tag, a word from its description, manufacturer or model, its **location, cost centre or responsible person** (and says which it matched), and finds support calls and tickets, reconciliation cases (`EX-000012`, `ex12`, `12`), verification projects, incidents, problems, changes, contracts, reviews, work orders and documents. Results come in groups; each group is only searched when the person's role covers it, and every row is checked against that area's own policy, so a department manager finds only their own assets, a requester only their own calls, and a service engineer (no register permission) no assets at all. A term that names exactly one asset (a typed or scanned asset number, barcode, serial or tag) opens the asset straight away. `%` and `_` are plain characters, a term is two to 80 characters, every group is limited to eight rows, and every query runs inside the organisation scope. There is no search engine to run or keep in step: the queries use the columns the pages already use (see Deferred for scale).
- **Document library** (`/documents`). A document belongs to one of eight kinds of thing: asset, verification record, reconciliation case, incident, problem, change request, SLA meeting or review, contract. It has a title, a category, notes, a checksum and its uploader. Files are identified by **content**: PDF, Word (`.docx`), Excel (`.xlsx`) and pictures (re-encoded as plain JPEG, which drops the metadata). A macro-enabled file, one with an embedded program or ActiveX, a path trick, a zip that unpacks to an absurd size, and the old binary `.doc`/`.xls` formats (whose macros cannot be inspected) are refused with a plain reason. A changed file is sent as a **new version**: the older ones stay readable and only the newest is current. **Removing** a document hides every version, needs a reason, and keeps the files until a retention period (below). The same exact file cannot be attached twice. Up to 25 current documents per thing, 15 MB each.
- **Signed, expiring downloads.** The page makes a link that works for ten minutes (`temporarySignedRoute`), only for a signed-in person, who must still be allowed to see the document; every download is an audit entry on the thing the document belongs to, and the file is always sent as an attachment (`nosniff`, a sandboxing CSP, no caching).
- **Documents where people work.** A Documents panel on the asset page (a tab), and on the incident, problem, change, contract, review and reconciliation-case pages, with the form to add one. Contract documents (the P7 contracts) are covered.
- **Audit.** `document.added`, `document.version_added`, `document.removed` and `document.downloaded` are written against the thing the document belongs to, so they appear in its history.
- **Retention hook.** A new retention category, "Removed documents" (Operations, storage): the number of days a removed document's files and rows are kept. **It is 0, which keeps them for ever**, like every other period. A file is only deleted when no remaining row points at it.
- **Automation engine** (`/automation`). A fixed catalogue of eleven checks, each a notice to the people whose role covers the area, on a schedule: daily (failed imports, incidents still open after N days, service level breaches, verification behind schedule), weekly (open reconciliation cases and how many are past due, a management summary, assets not verified for N months), monthly (support activity, service level report, reconciliation summary) and quarterly (a **draft** SLA review for the quarter that ended). A rule is only a switch, a threshold and one number: there is no expression, query, URL or script in a rule. Rules start **off**; the page makes them on first visit.
- **The guards.** *One voice per period*: a run claims its day, week, month or quarter with a unique row before it asks anything, so two servers, a retry or an overlap can never send a notice twice. *No loops*: rules run only from the schedule or a person's dry run, nothing a rule does can start a rule, and a run started inside a run is refused. *A cap*: at most 200 people are told per run. *A breaker*: three failed runs in a row switch the rule off and raise an operator alert. *A dry run* ("Try it now") asks the same question and shows the answer, but claims nothing, tells nobody and makes nothing. Every install, change, run and dry run is an audit entry.
- **Approvals respected.** Automation never approves, signs off or edits register data. The one check that makes something makes a **draft** review, in the name of the person who switched the rule on and only while that person may still generate reviews (otherwise the run is "skipped" and says why); signing off stays with people.
- **The organisation's own condition grades** (P5 deferral; `/conditions-settings`). Up to six names of your own ("Serviceable"), each counting as one of the fixed conditions. Assessors pick them; the register records the condition the grade counts as (so reports, deterioration flags and disposals still work), and the assessment keeps the grade's name, shown on the asset page and the assessment history. A grade cannot reuse a condition's name or count as a condition that is switched off.
- **Photographs on the asset page** (P5 deferral). The Condition tab lists the asset's condition photographs and the photographs taken when it was scanned (the latter only for people who may see that verification project, through ten-minute signed links).
- **Permissions.** Six new: `search.use`, `documents.view`, `.upload`, `.manage`, `automation.view`, `.manage`. The golden files are regenerated and `docs/ROLES.md` has the section.

## Cron

| Command | When | Classified | Why |
| --- | --- | --- | --- |
| `assets:automation-run` | hourly | essential | Sends notices and makes draft reviews; a rule speaks once per period, so hourly never repeats a notice |

## Verified

- PHPUnit: new tests for the library (accepted and refused files, versions, removal, retention, signed link and expiry, visibility by role, department scope, other company), search (every identifier, structure, groups by role, wildcards, other company, single-hit redirect), automation (install, validation, one voice per period, threshold, dry run, concurrent claim, breaker, no re-entry, quarterly draft and its skip, periods, other company, who may change what), condition grades and photographs, and reconciliation and verification documents. PostgreSQL runs the same suite in CI.
- Pint over the whole repository; PHPStan level 5 against an empty baseline; the signed-in smoke list (production caches) opens every new page and refuses a person with no role; the accessibility sweep covers the new pages at four widths in light and dark.

## Deferred

- **Integrations check** (the first daily item in spec section 44): there are no integrations until P11, so there is nothing to check yet.
- **Meeting minutes** as a generated artefact: the quarterly review draft is generated; minutes stay a document attached to the review.
- **Search at scale.** Every search is a bounded `LIKE` over indexed-by-organisation tables, which is fast at the sizes this platform targets (tens of thousands of assets). Past that, a search index is a P12 performance item, not a change to how search is used.
- **Searching inside documents** (their text). Titles and file names only.
- **A rule that calls out** (sends e-mail to people outside the organisation, calls a URL): not built, by design, until P11 decides what integrations may do.
- **Attaching documents to movements, disposals, support calls and releases through the library**: they keep their own forms; the library lists the eight kinds above.
- **Attaching to a verification record from its own page**: there is no record page; use the library with its number (`VR-123`).

## Assumptions (owner decisions, none blocked the build)

- A document is visible to anyone who may see the thing it belongs to; there is no separate "confidential" flag.
- Old `.doc` and `.xls` files are refused, and macro-enabled files are refused, rather than scanned.
- An upload may be 15 MB (`ASSETS_DOCUMENT_MAX_BYTES` is the switch in `config/assets.php`); 25 current documents per thing.
- The same file cannot be attached again after it was removed until retention deletes it.
- A rule starts off. Thresholds: 1 for the alarms (it stays quiet when there is nothing to say), 0 for the summaries (they always speak). "Open for more than 3 days" for incidents; the register's own stale period for assets.
- A notice from automation is a **heads-up** (in the app; e-mail only for people who opted in to heads-ups).
- The quarterly draft is made in the name of whoever switched the rule on.

## Owner items

- Decide whether to switch on any rule, and who should be told: they are all off.
- Set the retention period for removed documents (0 now, keeps for ever), alongside the others.
- Confirm that legacy Word and Excel files must be re-saved as `.docx` / `.xlsx` before they can be attached.
- Check the host's PHP `upload_max_filesize` and `post_max_size`: they must be at least 15 MB, or the host will refuse a large file before the platform sees it.
- Decide whether documents need a "confidential" level beyond the thing they belong to.
- Everything still open from earlier phases: the host `.env`, the `assets.infodot.co.za` subdomain, `ECOSYSTEM_SECRET_ASSETS`, the `assets` key in `backups.yml`, mail, approved legal text, retention periods, the public holidays check, the ledger formats.

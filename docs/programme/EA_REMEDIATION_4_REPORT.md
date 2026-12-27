# Enterprise audit, remediation round 4 (Dot.Assets)

Round 4 of the independent review (three fresh reviewers at `f4ee167`, scores 7.9, 8.4 and 8.25) found one more instance of the leak the central scope rule was meant to close, money and input handling that failed in unexpected places, six rules of the matching engine that could change without a test failing, e-mail that did not say which company it was about, and some interface and operations hardening. This report is before and after for each finding. The platform has **not** been re-scored; the reviewers' scores stand until fresh reviewers score the merged commit.

## 1. Scope

| Finding | Before | After |
| --- | --- | --- |
| F1 (High) Condition pages ignore department and cost-centre scope | `/conditions` (due, deteriorated, recent) and the headline counts read the whole company for a role narrowed to a department | `Conditions::due/deteriorated/summary` take the person and cut every query with `limitAssets`; the recent list uses `limitByAssetColumn`. The headline counts are the person's own department. Opening one asset was already refused |
| F2 Mixed movement shows another department's assets | A movement was visible when ANY asset was covered; the page, the list and the API then showed every item | Visibility is the all-inside rule support calls and changes use: policy, `Movements::visibleTo`, the API resource and search. A movement that also moves another department's assets is not shown to a narrowed role |
| F3 Empty scope fails open | A department-scoped assignment with no department and no cost centre produced an empty WHERE and covered everything | `limitAssets` adds `1 = 0` for such an assignment: it covers nothing |
| M4 Approvers told about records they cannot open | Every holder of the approve permission was told, whatever their scope | `NoticeEvents::holders` takes a `covers` check: only holders whose scope reaches one of the record's assets (or the verification project's department/cost centre). The movement notice is worked out after the commit, when its items exist |
| Guard cannot pass vacuously | `LinkedRecordScopeTest::ASSET_TABLES` classified tables with a comment string; `condition_assessments` claimed to be covered while its lists were not, and the seeded marker asset was in a status the condition pages exclude | Every table is classified by an EXECUTABLE entry: a `marker` that must be seeded and found by the administrator but by nobody narrowed, a `door` that must refuse a narrowed role, or a `parent` of a classified table. Markers now exist for condition notes, an in-service asset due for assessment, a mixed movement, a disposal, a pending approval, a document and a verification project. Verified by mutation: removing the scope from `due()` or `deteriorated()` fails the crawl; the `summary()` counts are covered by `RemediationRoundFourScopeTest` |

## 2. Money and input

| Finding | After |
| --- | --- |
| Contract fee and service levels used private float parsers (`1,234.56` stored as R1.23, `1e5` as R100 000, `abc` as 0) | `Contracts` uses `Cents::parse` and a new `Percent::basisPoints`; a bad value is refused with a plain message |
| `Cents` read `12 34` as R1 234 | A space is only a thousands separator (`12 500`, `1 234,56`); `12 34` and `1 2` are refused |
| A JSON number, list or boolean for an amount caused a 500 | `Cents::parse` takes `mixed` and returns null for anything but text (an integer is read as text); the asset request validates `bail`, so the answer is a 422 on the web and in the API |
| Query-string lists and giant page numbers caused 500s on at least a dozen pages | One door, `TidyQueryString`, drops list-valued query parameters unless the page takes lists by that name (`asset`, `columns`, `filters`) and drops a page number that is not a plain number up to seven digits. `QueryStringHardeningTest` opens every GET page as three roles with lists and oversize values in every common filter name and expects no 5xx (verified: without the door, 11 pages fail) |
| API PUT zeroed omitted amounts | An edit that leaves an amount out leaves it alone; a new asset with none is R0; the web form always sends the box |
| A stale approval overwrote a newer value | A request records the values the asset held when it was made (`payload.before`); approving it refuses, with a plain reason, if any of those fields has since changed. Requests made before this have no record and are decided as before |
| Case-variant asset numbers, barcodes and RFID tags | A new `UniqueInOrganisation` rule compares lower-case inside the company on the web and in the API (imports already did). `php artisan assets:identifier-duplicates` lists rows that already collide, read-only: nothing is renamed or deleted |
| Scan sync accepted any `verified_at`, and NUL bytes | A scan time must be no more than a day ahead and no more than two years behind; control characters are stripped from the code and the note |
| Documents library filtered only the newest 400 rows | The bounded answer (up to 20 000 candidate rows, three columns each) is walked in id order and only the ids the subject's policy allows are kept, then one page is read, so page 3 does not depend on how many newer rows were hidden |

## 3. Tests that can fail

Six rules were changed one at a time and the whole suite stayed green. Each is now pinned (`tests/Unit/ComparatorBoundariesTest.php` and `RemediationRoundFourInputTest`) and was verified by mutation: the tolerance edge (`<=` to `<`), the base of a percentage tolerance (`max` to `min`), the date-tolerance edge, the basis-point tolerance (ignored), the description threshold (50 to 0) and `before_or_equal:today` on the acquisition date. All six mutants now fail a test.

## 4. E-mail

- The subject names the company (`Assigned to you (Acme Ltd)`) and the first line says `Company: Acme Ltd`; the digest lists items under the company they belong to, and a digest about one company names it in its subject.
- Every mail a person needs ends with a link to choose which e-mails they get; heads-ups keep the one-click unsubscribe.
- The signed address ends the plain-text line (no full stop after it), and the plain text no longer repeats the button's address in a "trouble clicking" paragraph.
- Held notices are never stranded: the sweep now looks at everyone with a held notice, not only people who have quiet hours today. Once nothing holds a notice (digest switched off, quiet hours cleared) it goes out; if the person has since switched heads-up e-mail off, the hold is lifted without a mail.
- The unsubscribe link already only asked on GET and changed the choice on POST; `NotificationEngineTest` pins that. The reviewer's M7 did not need a change.

## 5. Interface

- The sidebar rail scrolls inside itself on a short window (`max-block-size`, `overflow-y: auto`), so all of its links are reachable by pointer and keyboard.
- Repeated ids removed: the asset page's lifecycle and archive reasons, and six fields on the support call page. `DuplicateIdsTest` opens every page the administrator can reach and fails on any repeated id.
- The password fields in the profile modals (close account, sign out other browsers, confirm password) have an accessible name.
- The asset register's eight selects and two tick boxes are folded into "More filters" (open by itself when one is in use), so the table starts on the first screen; Apply stays visible.
- The a11y sweep now also submits one invalid form per main form type (asset, movement, disposal, support call, change, department, verification project, contract, work order, notification preferences) and runs axe on the page it answers with.

## 6. Operations hardening (code only)

- The backup manifest is signed with an HMAC derived from `APP_KEY`; the restore test, the restore commands and the decrypt command refuse a manifest that was changed or made with another key, with a plain reason. A manifest from before signing is refused (take a new backup).
- `restoreFiles` writes a file only to the disk its folder really lives on (private disk, or the import disk for imports) whatever the manifest says.
- `assets:storage-clean` resets its counters for each organisation (the audit entry no longer records a running total), deletes only inside the organisation's own folder under a known folder, and says plainly whether it is a dry run.
- An import rollback is refused while an imported asset is in an open movement, a running verification project, an open work order or an open support call.

## Not fixed

- **Owner decisions:** turning backups on (the essential-only cron order), the off-host copy and a restore drill on a real host.
- **CSP `unsafe-eval`** and `style-src-attr 'unsafe-inline'`: moving the Alpine screens to the CSP-safe build is its own piece of work.
- **The a11y sweep's target-size finding after a failed submit** was investigated by extending the sweep to those states (see section 5); the result of that run is in the pull request.

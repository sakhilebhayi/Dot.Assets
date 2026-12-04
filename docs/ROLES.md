# Roles and access

A person's access in a company's register is the roles they hold in it. InfoDot decides who belongs to a company; Dot.Assets decides what each person may do there.

## Who gets what at first

- The InfoDot **owner** of a company becomes **System Administrator** the first time they open the register, once, and the grant is written to the audit trail (`access.bootstrapped`).
- **Everyone else has no access** until an administrator gives them a role on the Access page. A person with no role can sign in and sees only the overview, which says so.
- A person in a personal workspace has no register at all; they are asked to switch to a company.
- The last System Administrator cannot be removed, and cannot delete their account, until someone else holds the role.

## Roles

| Role | Works inside | Can |
| --- | --- | --- |
| System Administrator | The company | Everything |
| Asset Manager | The company | See, register, edit, archive and move assets; approve requests; export; manage the structure; upload, approve and roll back imports; see data quality; run verification projects, decide their findings and approve their results |
| Finance Manager | The company | See assets, approve requests, export; see and approve imports; see data quality; read verification results |
| Auditor | The company | Read-only: assets, requests, structure, who holds roles, the audit trail (and export and verify it), imports, data quality and verification results |
| Verification Officer | The company | See assets and structure; scan and verify in the verification projects they are named on, and nothing else |
| Department / User Unit Manager | One department | See, edit and move the assets of the department, export them |
| Cost Centre Manager | One cost centre | See and approve the assets of the cost centre, export them |
| Executive User | The company | See and export assets; see data quality; read verification results |
| Read-only User | The company | See assets and structure |
| ICT Service Desk, Service Provider Consultant, Service Provider Engineer | The company | Nothing in the register; they run support (see Support below) |

Any role can be narrowed to one department or cost centre when it is given (the department and cost-centre manager roles must be). A person never sees an asset outside what their roles cover, and an asset with no department is outside a department role.

**Scope of support calls and changes (round 2 review, 2026-12).** A role narrowed to a department or cost centre sees a support call or a change request only if it logged it, or if every asset it is about sits inside what the role covers (and it is about at least one). The lists, the search, the documents on them and the actions on them (work, assign, escalate, note, decide, implement) follow the same rule; a role that covers the whole company sees them all. A narrowed role also cannot register an asset in a department or cost centre outside its own (the service refuses, so the API and the import do too), is not told that an asset number is "already taken" by an asset it cannot see, and does not see the company headcount on the overview. **Nobody makes a company in Dot.Assets**: a company exists because InfoDot syncs it (with its uuid and entitlement); outside local development and tests a team without that uuid holds no register, and the create-team page answers 403.

**One rule for records that link to an asset (round 3 review, 2026-12).** The same leak turned up in a different sibling screen every review round, so the rule is now one and checked by a test that cannot be walked around. A record is one of three kinds: (1) **about one asset** (a work order, a maintenance plan): a role narrowed to a department or cost centre sees, raises, assigns and works it only for an asset it covers (`AccessResolver::limitByAssetColumn` for lists, `coversAsset` for one record); a maintenance plan for a whole category belongs to no asset, so it is company-wide and a narrowed role neither sees nor makes one. (2) **about several assets** (a support call, a change request): visible to a narrowed role only if every asset it is about is inside the role (`limitLinkedRecords`, `coversLinkedAssets`), as in round 2. (3) **gathering work across assets**: incidents, problems, releases (with their changes and defects), contracts, timesheets (the team view, approval and export), quarterly reviews and the governance dashboard. These are company-wide doors (`Permission::isOrganisationWide`): a role narrowed to one department or cost centre has none of them, so it neither reads them nor finds them in search or the API. A narrowed person still keeps their **own** timesheet, but cannot name a contract on it, and names only a support call they may see ("not found" otherwise, so a call reference reveals nothing across departments). The support-call trend on the dashboards counts only the calls the person may see. `tests/Feature/Security/LinkedRecordScopeTest` (1) fails for any table with an asset column that is not classified in it, and (2) seeds a record about department B of every kind, opens every page as every role narrowed to department A, and fails if any B marker appears, with the unrestricted administrator as the control that proves the crawl sees them.

**Who belongs to a company (round 3 review).** InfoDot is the only source of companies and of who is in them. The Jetstream team screens are closed for everyone, owners included: no inviting an address, removing a person, changing a member's team role, renaming or deleting a company here (`TeamPolicy` answers false, so `/teams/{id}` is a 403). What a person may do inside the register is the role list (`/access`), which only works on people InfoDot has already put in the company.

**Company-wide doors (changed after the independent review, 2026-12).** Some doors are about the whole company, not about an asset: who holds which role (`access.view`, `access.manage`), the audit trail (`audit.view`, `audit.export`, `audit.verify`), departments and cost centres (`structure.manage`), the support, change and reconciliation settings, operations, backups and security (`operations.*`, `backups.manage`, `security.*`), automation (`automation.*`), and setting up webhooks and import sources (`integrations.manage`, and the integrations overview, webhook and source pages). A role narrowed to one department or cost centre has none of them: `AccessResolver::can()` counts only an unrestricted assignment for a permission that `Permission::isOrganisationWide()` lists, so a narrowed System Administrator or Auditor is refused (403) at every one of these pages, and cannot give or take away roles, so it cannot widen itself. Reading the API documentation and making your own API token stay open to a narrowed role, because a token can only do what its owner's narrowed role may. `tests/Feature/Security/NarrowedRoleDoorsTest` walks every such page as every role narrowed to a department.

The exact permissions are code (`App\Enums\Role`, `App\Enums\Permission`) and are pinned by `tests/Feature/Access/golden/role-matrix.json`; every register route names the permission it needs (`route-doors.json`). Changing either means updating the golden file in the same change.

## Reconciliation

Seven permissions, all held for the whole company (a role narrowed to one department cannot reconcile): `reconciliation.view` (runs and cases), `.run` (start a run), `.work` (give a case an owner and a due date, propose how it ends), `.decide` (approve or turn down a proposal), `.signoff` (sign a run off), `.configure` (matching rules and tolerances) and `.export` (CSV). Asset Manager: view, run, work, decide, export. Finance Manager: all seven. Auditor: view and export. Executive: view. The person who proposes a resolution can never decide it, and the person who started a run can never sign it off.

## Verification

Five permissions: `verification.view` (see projects), `verification.manage` (draft, start and close a project, name its verifiers), `verification.perform` (scan), `verification.review` (decide findings, approve the results) and `verification.report` (the close-out report). Managing, reviewing and reporting need a role that covers the whole company; scanning needs one too, but only works inside a project the person is named on, and only while it runs. A verifier sees, and can open, only the projects they are named on.

Who may not decide what: nobody decides a finding they scanned themselves; nobody who started, closed, was named on or scanned in a project can approve its results. Accepting a finding about a place, a condition, a responsible person or a missing asset changes the register through the same single writer as any other edit, with the person who accepted it as the approver.

## Imports

Imports and the data-quality checks work on the whole register, so they need a role that covers the whole company: a role narrowed to one department or cost centre cannot open them. Uploading, mapping, checking and cancelling need `imports.upload`; a second person decides with `imports.approve`; an applied import is undone with `imports.rollback`. Only System Administrators and Asset Managers can upload, only System Administrators and Asset Managers can roll back, and System Administrators, Asset Managers and Finance Managers can approve. The person who uploaded a file can never approve it, whatever their role.

## Segregation of duties

The person who proposes a change can never decide it (`App\Services\Access\ApprovalGuard`), and an approver must hold the approve permission for that asset. These changes wait for a second person: a new asset, a department, cost centre or location change (transfer), a custodian change (reassignment), a change to cost, value, depreciation or GL account, and retiring or disposing of an asset (a disposal can be marked a write-off).

## Leaving

Deleting an account **anonymises** it: the name becomes "Former user", the address an unresolvable placeholder, and sign-in links, tokens, roles and memberships are removed. What the person did stays, attached to the same row, so the audit trail never loses who did what.

## Movement, condition and disposal (P5)

Fourteen permissions. **Movements:** `movements.view` (only the movements with an asset the person may see), `.request` (request, send off, cancel, attach a document), `.approve` (a second person decides), `.receive` (confirm at the other end that the assets arrived), `.export`. **Condition:** `conditions.view`, `.assess` (record an assessment for an asset the person may see), `.configure` (the scale, the intervals, whether a disposal needs finance: the whole company). **Disposals:** `disposals.view`, `.request`, `.approve` (the asset side), `.approve_finance` (finance), `.complete` (record that it was carried out), `.export`.

- Requesting, sending off, cancelling and approving a movement need the permission for **every** asset in it; a person confined to one department cannot move or approve another department's assets.
- **Seeing** a movement follows the same rule as support calls and changes (round 4): a person confined to a department or cost centre sees a movement only when **every** asset it carries is inside what the role covers, in the list, on its page, in search, in exports and in the API. A movement that also moves another department's assets is a company-wide matter. The approvers told that a movement is waiting are only the holders whose scope reaches one of its assets.
- **Condition** (round 4): the lists on the condition page (due, deteriorated, recent) and their counts cover only the assets the role covers; the headline numbers are the person's own department, not the company's.
- A custodian who signs in is the only person who can acknowledge that a movement arrived, and needs `movements.receive` to do it. For a custodian who does not sign in, a holder of `movements.receive` acknowledges on their behalf, and the movement says so.
- A disposal needs three different people when the organisation asks for finance (the default): the person who requests it, the asset-side approver and the finance approver. The asset-side approver and the finance approver cannot be the same person, even an administrator who holds both rights. With finance switched off, two people are enough.
- The Asset Manager can request, approve (not for finance) and carry out; the Finance Manager approves for finance; the Cost Centre Manager approves movements and disposals for the asset side; the Department Manager requests and receives; the Verification Officer receives and assesses.

The golden files (`role-matrix.json`, `route-doors.json`) pin all of it.

## Support (P6)

Eleven permissions. **Everyone who holds a role** opens the support area (`support.access`) and sees the calls they logged; nobody sees another person's call unless their role says so. `support.create` logs a call (every role but the Auditor). `support.view` sees every call, the internal notes, the service levels and the major incidents (the three support roles, the Asset Manager, the Executive and the Auditor). `support.work` takes a call, replies, adds internal notes, waits, resolves and changes the priority; it only works on calls at or below the person's own line. `support.assign` gives a call to someone else, and `support.escalate` hands it up a line. `support.export` downloads the calls as CSV. `support.configure` sets the support hours, the closed days and the service levels (System Administrator only). `incidents.manage` declares and runs major incidents; `problems.view` and `problems.manage` read and run problems and known errors.

- **The three lines.** ICT Service Desk is line 1, Service Provider Consultant line 2 and Service Provider Engineer line 3. A person can work a call whose line is at or below the highest line they hold, so an engineer can pick up any call and a desk agent cannot take a line-2 call. The System Administrator covers every line.
- **The service desk also assigns**, because it runs the queue. The consultant and the engineer take calls for themselves and hand them up.
- **The requester** replies, attaches, cancels while the call is open, confirms a fix and reopens a call (a closed call for seven days). They never see internal notes or the service-level clocks.
- **The Auditor** reads every call, note, incident and problem and changes nothing.
- A person with **no role** sees no support area at all.

## Governance (P7)

Twenty permissions, in six groups. Everything is organisation-scoped; a person with no role sees none of it.

- **Changes** (`changes.view`, `.request`, `.approve`, `.implement`, `.configure`). Everyone who holds a role can read the change list. The desk, consultant, engineer, department managers and asset managers ask for changes. A change is decided by the roles its type names (Normal: asset manager, finance manager, cost centre manager, executive; Emergency: asset manager, executive; Standard changes are pre-approved), never by the person who asked, never twice by the same person, and as many different people as the type needs (Normal 2, Emergency 1). `changes.configure` (asset manager, System Administrator) edits who approves and how many.
- **Releases** (`releases.view`, `.manage`, `.test`, `.signoff`, `.deploy`). The asset manager manages releases. The service roles, department managers and the desk run the tests and log defects. Finance managers and executives sign the testing off; executives approve deployment. The release manager cannot sign the testing off, anyone who ran a test cannot, and whoever signed the testing off cannot also approve deployment.
- **Contracts** (`contracts.view`, `.manage`): asset and finance managers manage; the service roles, executives and the auditor read.
- **Timesheets** (`timesheets.submit`, `.view`, `.approve`, `.export`): the desk, consultant and engineer keep their own weeks; asset managers approve and export; executives, finance managers and the auditor read. Nobody approves their own week, and an approved week is locked.
- **Quarterly reviews** (`reviews.view`, `.generate`, `.signoff`): asset managers generate; only an executive (or the System Administrator) signs, and never the person who generated it. A signed review cannot change.
- **Dashboard** (`governance.view`): asset managers, finance managers, executives and the auditor.
- **Rating**: the person who logged a call rates it once it is resolved (`support.access`); the service refuses everyone else.

## Reports and dashboards (P8)

Three permissions. Everyone who holds a role can open the reports page and the dashboards (`reports.view`); **what a report shows is decided by the data behind it**, not by this permission: each report names the permission that already guards the same data (the asset register needs `assets.view`, movements `movements.view`, the audit trail `audit.view`, and so on), and a report the person may not run is a 403 (like every other door; an unknown report is a 404).

- **Scope.** A role that covers the whole organisation sees every row. A role narrowed to a department or cost centre sees only the rows of assets inside it, in the report, its totals, its groups, the print view, the exports and the dashboards alike. Support calls and changes follow the rule above (the ones about assets the role covers); timesheets and the audit trail are closed to a narrowed role.
- **Build** (`reports.build`): saving a report, sharing it with the organisation and keeping a schedule. Asset, finance and cost-centre or department managers and the auditor and executive hold it. Only the owner can share, schedule or remove a saved report.
- **Export** (`reports.export`): CSV and Excel. A module's own export right is needed as well where it has one (`assets.export`, `movements.export`, `disposals.export`, `reconciliation.export`, `support.export`, `timesheets.export`, `audit.export`). Every export is an audit entry (who, which report, the choices, the rows, the format).

## Operations (P9)

Eight permissions. Everything is organisation-scoped except the availability record, which belongs to the platform and is the same for every organisation.

- **Maintenance** (`maintenance.view`, `.manage`, `.work`): everyone with a role can read plans and work orders. Asset managers and the service desk plan and raise work; asset managers, the consultant and the engineer carry it out (start and finish it). Work can only be given to someone who may do it.
- **Operations** (`operations.view`, `.manage`): asset managers, finance managers, executives, the auditor and the service roles read availability, storage, capacity and the notice log. Only the System Administrator records outages, sets the quota, the retention periods, the notice rules and the organisation's currency.
- **Backups** (`backups.manage`): the System Administrator takes a backup and runs a restore test from the page.
- **Security** (`security.view`, `.manage`): the auditor reads the security log and the active sessions; only the System Administrator ends someone else's session (never their own, which is the account menu's job).
- **Your own notices** (`/account/notifications`) need no permission: they are about the person. Anyone can change how they are told; a notice that needs them always reaches the app.

## Search, documents and automation (P10)

Six permissions. Search and the library are open to everyone who holds a role, because what they return is cut down by what the person may see.

- **Search** (`search.use`): everyone with a role. A group of results (assets, support calls, reconciliation cases, verification projects, incidents, problems, changes, contracts, reviews, work orders, documents) is only searched when the person's role covers that area, and every row is then checked against that area's own policy: a department or cost-centre manager finds only the assets inside their scope, a person who only holds the right to log calls finds only their own calls, a service engineer (who holds no register permission) finds no assets.
- **Documents** (`documents.view`, `.upload`, `.manage`): everyone with a role may open the library. **A document is exactly as visible as the thing it is attached to**: the asset's policy for an asset document, the contract's for a contract document, and so on, checked again on the page, the list and the download. Asset managers and the service desk attach, replace (new version) and remove; the service consultant and engineer, the verification officer and the finance manager attach and replace; the auditor, executive, department and cost-centre managers and the read-only role read only. Documents of movements, disposals, support calls and releases (attached before the library) are still read through their own pages.
- **Automation** (`automation.view`, `.manage`): the System Administrator and asset managers switch rules on and off, set their threshold and try them; the service desk, the auditor and the executive read the rules and what they did. A rule never changes the register, approves or signs anything off.

## Integration (P11)

Three permissions. The API never widens what a person may do: a token carries a list of permissions chosen from what its owner holds today, and every request is checked against both the token and the owner's role in the token's organisation, so taking a role away takes its tokens' power with it at once.

- **Integrations** (`integrations.view`): asset managers, finance managers, the auditor and the executive can read the API documentation, the webhooks, the scheduled import sources and their logs. (Nobody sees a secret after it is made.)
- **Tokens** (`integrations.tokens`): asset managers, finance managers and the auditor make and revoke their own API tokens, and add their own SMS number. A token can only carry permissions the person holds and the API offers (`assets.view`, `.create`, `.update`, `structure.view`, `access.view`, `verification.view`, `movements.view`, `reconciliation.view`, `support.view`, `reports.view`, `integrations.tokens`). A department or cost-centre role gets a token that sees only that department or cost centre.
- **Manage** (`integrations.manage`): only the System Administrator sets up webhooks and scheduled import sources, rotates their secrets, switches them on, and revokes anyone's token. These send data out and pull files in.


# P1: foundation

Phase P1 of `docs/ROADMAP.md`: the organisation structure, roles and policies, the audit chain and the asset register. Nothing here is a placeholder: every screen has a working backend, tests and an audit record behind it.

## What shipped

- **Organisations.** One per InfoDot company (`teams`). Every register model carries `organisation_id` and a global scope that **fails closed**: with no organisation a query returns nothing and a write is refused. The one sanctioned way round it is `forOrganisation($id)`; a test fails if any other code removes the scope. A row cannot be created for, or moved to, another organisation.
- **Structure.** Departments, cost centres, locations (nested up to five levels), asset categories and custodians, maintained on one screen driven by `StructureKinds`, archived rather than deleted, each change audited.
- **Roles.** Twelve roles from the spec as code, assigned per person per company and optionally narrowed to a department or cost centre (`docs/ROLES.md`). Policies for every model; a golden file pins the role matrix and the permission each register route needs.
- **Segregation of duties.** `ApprovalGuard`: nobody decides a request they made, and an approver needs the approve permission for that asset.
- **Audit trail.** A hash chain per organisation, append-only (database triggers on SQLite and PostgreSQL), writes serialised, `AuditLog::verify()` and `assets:audit-verify`, a trail page with filters, a verify button and a CSV export with a formula guard. Logged: sign-in and sign-out, every asset change, approvals and rejections, structure and permission changes, exports and anonymisation.
- **Asset register.** All the spec's section 5 fields that belong to P1; create, edit, archive, restore, the lifecycle state machine from section 6, a list with search, eight filters, sorting and pagination (an index on every filter column), a CSV export, and a detail page with history and requests. Every field change leaves a row in `asset_changes` and an entry in the chain, through the one writer `AssetChanges`.
- **Approvals.** New assets, transfers, reassignments, value changes, retiring and disposing (and write-offs) wait for a second person; the queue shows what will change and who asked.
- **Overview.** Real counts of what the person may see and of the requests waiting for them.
- **Account deletion** anonymises (`AnonymiseUser`) instead of deleting.

## Verified

- PHPUnit: 325 tests on SQLite (3 skipped, inherited) and 197 on PostgreSQL 16 run locally, including tamper detection, removal and truncation of the chain, six processes writing one chain at once, cross-company isolation and the permission and route golden files.
- Pint, PHPStan level 5 against an empty baseline, `composer audit` and `npm audit`.
- The signed-in smoke with production caches opens 42 pages as the right people.
- The accessibility sweep: 174 states (guest, member, administrator and a person with no role; 1440, 390 and 320 px; light and dark), 0 violations. `impeccable detect` reports nothing.

## Deferred

| What | Why | Phase |
| --- | --- | --- |
| Verification status, last and next verified date, verification history | Needs verification projects | P3 |
| Custom fields, attachments, photographs | Need the document store | P10 |
| Import of an existing register | Needs the import engine; today assets are entered one by one | P2 |
| Currency per organisation | One currency per installation (`ASSETS_CURRENCY_SYMBOL`) until an organisation setting exists | P9 |
| Login failures and sessions on the audit trail | Sign-in and sign-out are logged; failed attempts arrive with security administration | P9 |
| Support-role permissions | The roles exist and hold nothing until support exists | P6 |
| Legal text (terms, policy, cookies) | Still Emall's wording; the owner approves new text | before launch |

## Owner items

- Decide the InfoDot-to-register role mapping if the first-sign-in rule (owner becomes System Administrator, nobody else gets a role) is not what you want.
- Approve the retention period for audit entries (none is deleted today) and the privacy wording for anonymised people.
- Create the `assets` key in `backups.yml`, the host `.env`, the subdomain and `ECOSYSTEM_SECRET_ASSETS` before the first deploy (see `docs/deployment.md`).

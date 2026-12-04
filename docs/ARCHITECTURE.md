# Architecture

## Shape

A Laravel 13 application (PHP 8.3 or newer; CI runs 8.4) on the Dot chassis shared by the other platforms: server-rendered Blade pages with Livewire only where Jetstream brings it, Tailwind and the `dot-ui` header, Vite for assets. Sign-in is InfoDot's (`packages/dot-sso-client`, OIDC); this application stores no passwords. Production is **SQLite** (WAL, 5-second busy wait, IMMEDIATE transactions); CI runs the whole suite a second time on **PostgreSQL 16**.

```
browser / handheld / phone ──▶ Laravel (web group: session, CSRF, SecurityHeaders, EnsureOrganisation, RequiresPermission)
API client (token)         ──▶ Laravel (api group: Sanctum token, ApiGate: token + owner role + organisation, throttles)
cron (every minute)        ──▶ schedule:run ──▶ assets:* commands (routes/console.php)
queue worker (optional)    ──▶ jobs: validate/apply import, run reconciliation, deliver webhook, backup
```

## Layers

- `app/Http/Controllers/<Area>`: thin; authorise (route door + policy), validate, call a service, return a view or redirect.
- `app/Services/<Area>`: every business rule. One service writes each table family (`AssetChanges` is the only writer of the register; `AuditLog` the only writer of the audit trail). Services throw named refusals (`ApprovalRefused`, `ReconciliationRefused`, `GovernanceRefused`, `SupportRefused`, `VerificationRefused`) that pages turn into plain messages.
- `app/Models`: Eloquent; every register model carries `BelongsToOrganisation` (fail-closed global scope).
- `app/Enums`: states, roles and permissions; state machines are pinned by golden files in tests.
- `app/Jobs`, `app/Console/Commands`: background work; each job is idempotent and has a `failed()` hook or an alert.
- `app/Support`: `CurrentOrganisation`, `OperatorAlert`, `EssentialCron`, formatting.

## Tenancy

One organisation is one InfoDot company (`teams` row). A request resolves its organisation from the person's current team (`CurrentOrganisation::forUser`), the scope filters every model by it, and a query with no organisation returns nothing and a write is refused. The only sanctioned bypass is `forOrganisation($id)`; `ScopeTest` fails if any other code removes the scope; `TenantIsolationTest` fails if a table has an `organisation_id` and no scoped model, and fuzzes every record address across two companies. Roles are per organisation and may be narrowed to a department or a cost centre (`AccessResolver::limitAssets`).

## Authorisation

Twelve roles, 97 permissions (`app/Enums/Role.php`, `Permission.php`, `docs/ROLES.md`). Three layers: the route's **door** (`permission:x`, one per route, pinned by `route-doors.json`), the **policy** for the record (scope), and the **service** (separation of duties through `ApprovalGuard`: proposer is never approver). `AuthorisationMatrixTest` runs every door with every role against the running application.

## Data

Money is integer cents. Dates are stored UTC and shown in the organisation's time zone. The audit trail is a hash chain per organisation (`audit_entries`, `audit_chains`), append-only in the database (triggers refuse UPDATE and DELETE on `audit_entries` on SQLite and PostgreSQL). `audit_chains` is only the head pointer of each chain (the last number and hash); it moves with every entry, so it cannot be made append-only the same way. It is protected the other way round: `assets:audit-verify` walks every entry from the start and then compares the pointer with where the walk ended, and the backup restore test compares it with the head recorded in the manifest, so a changed, wound-back or deleted pointer is found (`AuditVerifyCommandTest`). Frozen records (approved reconciliation runs, signed reviews, applied imports) are also guarded in the database. About 100 tables; migrations are in `database/migrations` in phase order; the register (`assets`) has one index for each filter the page offers, each led by `organisation_id`.

## Integrations

- **In**: REST API `/api/v1` (OpenAPI at `/api/v1/openapi.json`), scheduled imports (SFTP, https), file uploads.
- **Out**: webhooks (signed HMAC, https only, SSRF-guarded by `UrlGuard`, retried with backoff), e-mail, SMS (interface, off).
- **Identity**: InfoDot OIDC (sign-in, back-channel logout, entitlements).
- Nothing reaches into another system's database.

## Security controls (where to look)

| Control | Where |
| --- | --- |
| Headers, nonce CSP (enforced), HSTS | `app/Http/Middleware/SecurityHeaders.php` |
| Host and proxy pinning | `TRUSTED_HOSTS`, `TRUSTED_PROXIES`, `config/security.php` |
| CSRF | `web` group; three named exceptions pinned by `StaticSecurityTest`: `csp-report` and the signed unsubscribe link (both in `validateCsrfTokens(except:)`) and `POST /auth/ecosystem` (the InfoDot hand-off, which takes the CSRF middleware off itself and checks an exact same-origin test instead) |
| Rate limits | per route (`throttle:`), per token and per address on the API |
| Upload checks | `app/Services/Media`, `Documents`: type by content, size caps, private disk, served as attachment with nosniff |
| SSRF | `app/Services/Webhooks/UrlGuard` |
| Secrets | encrypted at rest (webhook, SFTP); API tokens hashed; no secret in logs |
| Logging of refusals | `SecurityLog`, `/operations/security` |
| Static guards | `tests/Feature/Security/StaticSecurityTest.php` |

## Testing

`php -d memory_limit=2G vendor/bin/phpunit` (about 1,000 tests): unit and feature tests per area, the permission and route golden files, the authorisation matrix, tenant isolation, the twenty UAT scenarios, import and reconciliation scale tests, API tests, a second run on PostgreSQL, the accessibility sweep (`npm run a11y`, axe over every page in light and dark at 1440, 390 and 320 px), the signed-in smoke with production caches (`sh tests/Support/signed-in-smoke.sh`) and the load check (`sh tests/Support/perf.sh`). PHPStan level 5 runs with an **empty baseline**; Pint formats the whole repository.

## CI/CD

`ci.yml` (tests, tests-postgres, Pint and PHPStan, dependency audit, a11y, signed-in smoke), `deploy.yml` (manual, reuses CI on the exact commit, snapshot, maintenance mode, migrate, caches, smoke), `drift.yml` (compares the host with the repository), Dependabot. Nothing deploys on a merge.

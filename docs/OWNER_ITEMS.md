# Owner items: everything only the owner can do or decide

One list, consolidated from every phase report (P1 to P12). Nothing here is claimed as done. **A. Go-live blockers** must be done before the first deploy; **B. Decisions** have a default that is in force until changed; **C. Switches** are off until the owner turns them on.

## A. Go-live blockers

**State on 2026-12-04: the platform is live at https://assets.infodot.co.za.** A1 to A6 and A11 are done (marked below). **Still open: A7 (mail is `log`, so no mail leaves the host), A8 (legal text is still the Emall wording), A9 (check PHP upload limits), A10 (queue worker: the cron runner runs `queue:work --stop-when-empty` every minute, so a worker exists in practice) and the owner's first sign-in** (the InfoDot owner of a company becomes System Administrator on first visit). The logos and brand images InfoDot shows for Dot.Assets are placeholders to replace.

| # | What | Exactly what to do | Where |
| --- | --- | --- | --- |
| A1 | Subdomain | Create `assets.infodot.co.za` in cPanel with document root `<app>/public`. | cPanel **DONE 2026-12-04. Subdomain exists; the docroot is `~/assets.infodot.co.za` with the app in `assets/` (same layout as Emall).** |
| A2 | Production `.env` | Copy `.env.example` on the host. Set `APP_KEY` (`php artisan key:generate --show`), `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://assets.infodot.co.za`, an **absolute** `DB_DATABASE` outside every web root, `TRUSTED_HOSTS`, `SESSION_SECURE_COOKIE=true`. | Host **DONE 2026-12-04. Production `.env` written on the host (mode 600, SQLite inside the app folder like Emall, mail `log` like Emall).** |
| A3 | SSO secret | Choose a secret; set it as `INFODOT_SERVICE_SECRET` here and as `ECOSYSTEM_SECRET_ASSETS` in InfoDot; set `DOTSSO_ENABLED=true`, `DOTSSO_CLIENT_ID`, `DOTSSO_CLIENT_SECRET`. | Host and InfoDot **DONE 2026-12-04. Shared secret set on both sides; SSO client registered with `sso:platform register assets`; `DOTSSO_ENABLED=true`.** |
| A4 | Entitlement | Make sure InfoDot knows the platform key `assets` (`config/ecosystem.php`, entitlements). | InfoDot **DONE 2026-12-04. InfoDot PR 383 registered the `assets` platform and was deployed.** |
| A5 | Deploy secrets | Repository secrets `DEPLOY_HOST`, `DEPLOY_USER`, `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS`. | GitHub **DONE 2026-12-04. All five repository secrets are set (`DEPLOY_PATH` too).** |
| A6 | Backups key | Add the `assets` key to InfoDot's `backups.yml`; run `mode=run` then `mode=verify` before every deploy. | InfoDot **DONE 2026-12-04. The `assets` key backs up and verifies through InfoDot `backups.yml`.** |
| A7 | Mail | Finish the host's Mail Config (`MAIL_MAILER` not `log`); check with `php artisan assets:mail-check`. Set `ASSETS_ALERT_EMAIL` so critical events reach a person. | Host |
| A8 | Legal text | Replace the privacy policy, terms and cookie text (still the Emall wording) with approved text (`resources/markdown/`). | Repo **Dot.Assets text written 2026-12-09 (PR fix/assets-legal-text); live once the owner approves the wording and it is deployed.** |
| A9 | Upload limits | PHP `upload_max_filesize` and `post_max_size` at least 15 MB (the largest document). | Host |
| A10 | Queue worker or not | `QUEUE_CONNECTION=database` needs a worker for the first attempt at webhooks and background imports. Without one the sweeps still deliver, more slowly. | Host |
| A11 | First deploy | `drift.yml`, read it, then **Deploy to Production** with `confirm=adopt` once. | GitHub **DONE 2026-12-04. First release ran with `confirm=deploy` (the folder was already a checkout of main, so `adopt` was not needed). Its smoke check failed on `/favicon.svg`; the four root files were linked by hand and PR 29 makes every release keep them in step.** |

## B. Decisions (the default applies until you change it)

| # | Decision | Default in force |
| --- | --- | --- |
| B1 | Role mapping | The InfoDot owner of a company becomes System Administrator on first visit; nobody else gets a role until an administrator gives one. |
| B2 | **Cron order** | Essential-only: **no nightly backup, capacity snapshot or retention prune runs.** Set `DOT_CRON_ESSENTIAL_ONLY=false` to switch them on, or accept manual backups only. |
| B3 | Off-host backups | None. A backup on the same server is lost with it. Copy `storage/app/private/backups/` (database copies, manifests and the private-files archives) off the host on a schedule, and run a restore drill (`docs/DISASTER_RECOVERY.md`). Optional: `ASSETS_BACKUP_ENCRYPT=true` encrypts the copies with a key from `APP_KEY` (keep `APP_KEY` off the host too). |
| B4 | Retention periods | Every one is 0 (keep for ever): import files, scan photographs, condition photographs, closed-call attachments, removed documents, notices and delivery log, security log, API log, webhook delivery log, saved reports and export audit entries, timesheets, test evidence, defects, audit entries. |
| B5 | Dates and money | Day-first dates; rand. Tell us if the register uses month first. |
| B6 | Disposals | Three people (requester, asset manager, finance) unless finance is switched off. |
| B7 | Verification | Photographs may show people in the background (POPIA): decide whether a note on the scan station is wanted. |
| B8 | Reconciliation | Default tolerances; nothing links automatically; confirm the ledger and statement extract layouts. |
| B9 | Support | Business hours 08:30 to 16:30 SAST; check the seeded 2026 and 2027 public holidays; confirm the Standard and Executive targets. |
| B10 | Governance | Default approver counts and roles, 95% UAT pass threshold, 40-hour week, the credit rule (whole points times a rate, capped, as a share of one month's fee) against a real contract. |
| B11 | Scheduled reports | E-mailed only to the person who kept the schedule; confirm they must never leave the organisation. |
| B12 | Documents | A document is exactly as visible as the thing it belongs to (no "confidential" level); old `.doc` and `.xls` must be re-saved as `.docx` and `.xlsx`; 15 MB and 25 current documents per thing. |
| B13 | API | Tokens last 90 days (a year at most), ten live per person; webhooks and sources are System Administrator only; no OAuth, no address allow-list. |
| B14 | Anonymising people | Account deletion anonymises; confirm the privacy wording. |
| B15 | Audit retention | No audit entry is ever deleted. Decide a period if the law requires one. |

## C. Switches (all start off)

| # | What | How |
| --- | --- | --- |
| C1 | Automation rules | `/automation`, Install, then switch each rule on and choose who is told. |
| C2 | Webhooks | `/integrations/webhooks`: add, "Send a test", then switch on. |
| C3 | Scheduled import sources | `/integrations/sources`. **SFTP needs your approval of `composer require phpseclib/phpseclib`** and one real test with the pinned host key. An https export works now. Decide whether ERP/SFTP are in scope for the first customer at all. |
| C4 | SMS | Choose a provider (a class implementing `SmsProvider`) and set `ASSETS_SMS_DRIVER`; until then the driver is `none`. |
| C5 | Notifications by e-mail | Heads-up e-mail is opt-in per person; the in-app notice is always on. |
| C7 | Equipment from Dot.Finance | `ASSETS_FROM_FINANCE_ENABLED=true` here and `FINANCE_ASSETS_LINK_ENABLED=true` in Dot.Finance, with purchase orders, stock and Dot Connect on. |
| C6 | Dependabot majors | tailwind 4, livewire 4 and phpunit 13 pull requests are left open on purpose: each is a migration of its own. |

## D. Known limits to accept or schedule

- **CSP allows `unsafe-eval`** because Jetstream's Alpine screens (profile, sessions, two-factor) use Alpine's standard build. Output is escaped and scripts need a nonce; moving those screens to Alpine's CSP build removes it. (Low.)
- **/quality and /governance** work out their figures live over the whole register: about 0.3 to 0.4 seconds at 100,000 assets. Above roughly 500,000 assets they should be cached or computed nightly.
- **Search** is a substring match on indexed organisation-scoped rows (about 0.1 seconds at 100,000 assets). A search index is worth building only past roughly 500,000 assets.
- **SQLite** is one writer at a time (WAL, 5-second busy wait, IMMEDIATE transactions). It suits one company's operational load; a very large multi-company host should move to PostgreSQL, which the CI already runs.

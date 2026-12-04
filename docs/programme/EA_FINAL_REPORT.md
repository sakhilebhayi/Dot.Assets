# Enterprise-readiness audit: Dot.Assets (final report)

Method: `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md`, applied to Dot.Assets at the end of P12 (main at the P11 merge plus this phase). Weights: security 20, functional 15, UX 15, accessibility 10, e-mail 10, performance 10, code 10, operations 10.

> **Read this first.** The method asks for three fresh, independent reviewers. The worker that built P12 cannot start other workers, so **the scores below are the builder's own assessment, not an independent verification.** They are evidence-based (every score cites what was run), but a builder scoring its own work is the weakest kind of evidence. `EA_REVIEWER_BRIEF.md` is the brief for the three independent reviewers; their scores replace these. Until then the honest status is **self-assessed 8.7 out of 10; the 9.5 target is not claimed.**

## 1. Executive summary

Dot.Assets is a complete platform for the spec's twenty workflows, 327 routes, 97 permissions and 12 roles, with 993 automated tests, a hash-chained audit trail, tenant isolation proved two ways, and measured performance at 100,000 assets. What keeps it below 9.5 is not code: the platform has **never run on a real host** (no subdomain, `.env`, mail, cron or backup exists), the nightly backup is paused by the host's cron order with no off-host copy, no restore drill has been done, nothing has been screen-reader tested or user-tested, and the legal text is still another platform's. Those are owner actions (`docs/OWNER_ITEMS.md`), and the score cannot honestly pass about 9 until they are done and independently seen.

## 2. Initial findings (what P12 found by testing, not assuming)

| Severity | Finding | Status |
| --- | --- | --- |
| Medium | The integrations automation check counted failed texts of **all companies** (unscoped delivery log). | Fixed, tested |
| Medium | Failed backup/import jobs and failed scheduled commands raised no alert; only failed notices did. | Fixed, tested |
| Medium | Two report exports were 6 to 9 seconds at 100,000 assets (missing indexes). | Fixed, measured (1.3 and 1.6 s) |
| Low | The unused framework `/storage/{path}` route (signed GET and PUT) was live on the private disk. | Removed |
| Low | The security page read other companies' user names (not shown) and carried stale text about the API. | Fixed |
| Low | Movements and disposals lists matched every row against the whole register for whole-organisation roles (252 ms at 100,000). | Fixed |
| Low (test) | The signed-in smoke depended on a row id coincidence and broke on PostgreSQL once another test ran first. | Fixed |
| Low (test) | `BackchannelLogoutTest` flakes about 1 run in 8: login and logout stamped in the same millisecond. A test fault in the vendored InfoDot package, not a production fault. | Root-caused; the fix belongs in InfoDot (one line, in `P12_REPORT.md`) |
| Accepted | CSP allows `unsafe-eval` for the Jetstream Alpine screens. | Documented residual (Low) |

No Critical or High finding was found. That is a statement about what was tried (below), not a proof.

## 3. Security audit and remediation

Tried: every permission door with every role against the running application (pages, and writes on records that do not exist); every record address opened as another company's administrator; a schema-to-scope check; static checks for shell, eval, raw SQL, unescaped output and CSRF coverage; a read of every upload, download, URL-fetch, token, webhook and session path; header and CSP review; dependency audits in CI. Held: no role is served a door it lacks; no company sees another's record; the audit chain verifies and the database refuses edits to it; uploads are identified by content, re-encoded (images) and served only as attachments; webhooks and fetches cannot reach private addresses; API tokens only narrow their owner's rights and die with them; secrets are encrypted or hashed. Not tried: an external penetration test, fuzzing the file parsers (xlsx, pdf) with hostile corpora, a dependency-confusion review, load-based denial of service.

## 4. Functional and regression

The twenty scenarios of spec section 51 are automated end to end (`tests/Feature/Acceptance`, 20 tests, 138 assertions) and documented with criteria and a sign-off table (`docs/uat/ACCEPTANCE.md`). Full suite: 993 tests on SQLite, 861 on PostgreSQL. Not done: the manual walk on a real host; real scanner hardware; the real SFTP client and any SMS provider.

## 5. UX and design system

One design system (`DESIGN.md`, `dot-ui`), consistent tables, filters, status chips, plain refusal messages that say why, empty and first-use states, mobile layouts at 390 and 320 px swept for overflow. Not done: a usability study with real operators, and a heuristic review by someone other than the builder.

## 6. Accessibility

The axe sweep covers every page in light and dark at 1440, 390 and 320 px (WCAG 2.2 A and AA). Not done: a screen-reader pass (NVDA, VoiceOver) and a keyboard-only walk of the scan station on a handheld; an automated scan does not prove accessibility.

**Result: 756 states checked, 0 blocking violations, 0 other** (run on this phase's code).

## 7 and 8. E-mail and notification audit

An engine with per-person preferences, daily digest, quiet hours, a one-click unsubscribe on every opt-in message, a delivery log that never keeps message text, plain-text alternatives, queued sending with retries, and critical alerts when sending fails. In-app notices are always on; e-mail is opt-in. Not done: delivery to real mailboxes (no mail config exists), a rendering check across mail clients, spam-score and SPF/DKIM/DMARC for the sending domain (the host's, owner item A7).

## 9. Performance and scalability

Measured with the load check at 100,000 assets and 200,000 audit entries: register pages 15 to 100 ms, search about 100 ms, API pages 10 to 80 ms, reports under 110 ms, the heaviest pages 0.4 s, exports 0.6 to 3.5 s, chain verify 1.5 s. Limits stated plainly: SQLite is one writer at a time; whole-register aggregates and substring search are fine to about 500,000 assets and want caching or an index beyond that.

## 10. Code quality and architecture

38,500 lines in 436 files; controllers thin, rules in services, one writer per table family; PHPStan level 5 with an **empty baseline**, Pint over the whole repository, no file over 760 lines; state machines and permission matrices pinned by golden files; static guards against reintroducing banned patterns. Level 5 is not the strictest level; some arrays are typed loosely.

## 11. Infrastructure and operational readiness

Written and tested: backup with a restore test that walks the audit chain, health and readiness endpoints, heartbeat and availability, critical alerts for any failed job or task, a runbook, a disaster-recovery plan with RPO 24 h and RTO 4 h, a deploy pipeline with rollback. **Not in place:** the host itself, the nightly backup (paused by the cron order), an off-host copy, an encrypted copy of `.env` and `APP_KEY`, and a recorded restore drill. This is the weakest area and the reason for the overall score.

## 12. Automated testing and CI/CD

CI: tests (SQLite), tests (PostgreSQL), Pint and PHPStan, dependency audit, station logic, accessibility, signed-in smoke with production caches, and (new) the load check. Deploys are manual, gated on CI for the exact commit, and preceded by InfoDot's backup.

## 13. Weighted scorecard (self-assessment, not independent)

| Area | Weight | Score | Evidence | What stops 9.5 |
| --- | --- | --- | --- | --- |
| Security | 20 | 8.7 | matrix, tenant fuzz, static guards, SSRF guard, CSP enforced, audit chain | `unsafe-eval`; no external pen test; no hostile-file fuzzing |
| Functional | 15 | 9.0 | 20 scenarios, 993 tests, PG | never run on a host; SFTP and SMS unverified |
| UX | 15 | 8.3 | design system, states, mobile sweep | no usability study, no outside review |
| Accessibility | 10 | 8.8 | axe sweep clean | no screen-reader or handheld keyboard pass |
| E-mail and notifications | 10 | 8.5 | engine, preferences, unsubscribe, log | no real delivery, no client rendering, no SPF/DKIM check |
| Performance | 10 | 9.0 | measured at 100,000 with budgets in CI | SQLite single writer; aggregates live |
| Code quality | 10 | 9.0 | PHPStan 5 empty baseline, Pint, guards | level 5 not 8; loose array types |
| Operations | 10 | 7.8 | runbook, DR plan, alerts, restore test | backups paused, no off-host copy, no drill, no host |

Weighted total = (8.7x20 + 9.0x15 + 8.3x15 + 8.8x10 + 8.5x10 + 9.0x10 + 9.0x10 + 7.8x10) / 100 = **8.65 out of 10 (self-assessed).**

## 14. Outstanding risks and external dependencies

Everything in `docs/OWNER_ITEMS.md`, sections A (go-live blockers), B (decisions with defaults), C (switches), D (accepted limits). The three that matter most: the host and its `.env` (A1 to A3), the cron order and off-host backups (B2, B3), and the legal text (A8).

## 15. Maintenance and monitoring plan

Daily five-minute check, weekly look at Security and Notifications failures, monthly `assets:backup-verify`, quarterly restore drill and `perf.sh` at full size, a yearly review of retention periods, role holders and API tokens (`docs/RUNBOOK.md`). Dependency pull requests weekly (Dependabot); majors as their own work. Re-run this audit with independent reviewers after the first month on the host.

## Prioritised remaining improvements

1. Owner: stand up the host and run the manual walk (A1 to A11, then `docs/uat/ACCEPTANCE.md`). Raises operations and functional.
2. Owner: switch the cron order or accept manual backups; arrange the off-host copy; do the first drill. Raises operations by about 1.5 points.
3. Independent reviewers (`EA_REVIEWER_BRIEF.md`). Replaces these scores.
4. A screen-reader pass and a short usability session with three real operators. Raises UX and accessibility.
5. Move Jetstream's Alpine screens to the CSP build and drop `unsafe-eval`. Raises security.
6. An external penetration test and hostile-file fuzzing of the xlsx and pdf readers. Raises security.
7. Apply the one-line fix to InfoDot's `BackchannelLogoutTest`.

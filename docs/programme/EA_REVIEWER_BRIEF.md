# Brief for the independent reviewers (enterprise-readiness audit, Dot.Assets)

The enterprise audit method (`~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md`) asks for **three fresh, independent reviewers** to score the platform. The build fork that wrote `EA_FINAL_REPORT.md` could not start them (a worker cannot start more workers), so **its scores are a self-assessment and are labelled so**. This is the brief to give each reviewer. Give them the repository and this file, not the self-assessment's conclusions.

## Rules for a reviewer

1. You have never seen this code. Read it; run it; do not take any document's word for what it does.
2. Work in `~/Dot/Dot.Assets` on `main`. Read-only: do not change the code, do not deploy, do not touch any other Dot platform, do not run anything against a real database.
3. Score **eight areas** from 0 to 10 with the weights below, each with evidence: a file and line, a command and its output, a test, or a page you opened. A score without evidence does not count. A 9.5 or above needs you to have tried and failed to break it.
4. List findings with a severity (Critical, High, Medium, Low) and the exact place. A finding you could not reproduce is marked "unverified".
5. Report: the eight scores, the weighted total, the findings, and the three things that would raise the score most.

## Areas and weights

| Area | Weight | Look at |
| --- | --- | --- |
| Security | 20 | `docs/ARCHITECTURE.md` (controls), `tests/Feature/Security`, `app/Http/Middleware`, `app/Services/Webhooks/UrlGuard.php`, `app/Services/Api`, uploads in `app/Services/Documents`, `app/Services/Media`; try to read another company's record, to act without the right role, to inject through a filter, sort, upload or URL |
| Functional | 15 | the twenty scenarios in `docs/uat/ACCEPTANCE.md`; use the application, not only the tests |
| UX | 15 | open every main page as three different roles; first-use, empty, error and refused states; `DESIGN.md` |
| Accessibility | 10 | keyboard-only use of the scan station, a form, a table; screen-reader names; `npm run a11y`; zoom to 200% |
| E-mail and notifications | 10 | `app/Notifications`, `resources/views/vendor/mail`, the preferences page, one-click unsubscribe, the delivery log, quiet hours and digest |
| Performance | 10 | `sh tests/Support/perf.sh 100000 200000`; read the query plans of the slowest pages |
| Code quality | 10 | structure, duplication, naming, types, `phpstan-baseline.neon` (empty), the size of the biggest files, test quality (do the tests fail when the code is wrong? try breaking one rule) |
| Operations | 10 | `docs/RUNBOOK.md`, `docs/DISASTER_RECOVERY.md`, `docs/deployment.md`, backups and the restore test, alerts, cron, CI workflows; could a stranger recover the platform from the docs alone? |

Weighted score = sum(score x weight) / 100. The target is 9.5 to 10 earned by evidence; anything lower needs a reason and a fix list.

## Things the author already knows are open (do not count them as discoveries, do check they are honestly stated)

`docs/OWNER_ITEMS.md` sections A, B, C and D. In particular: the nightly backup is paused by the host's cron order; there is no off-host copy; the legal text is not yet approved; SFTP cannot be switched on until its library is approved; CSP still allows `unsafe-eval` for the Jetstream Alpine screens.

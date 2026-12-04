# Dot.Assets

Asset register, verification, reconciliation and support management for the Dot ecosystem. One register of what the organisation owns, checked against what is on the floor and what the ledger says, with every change recorded: who, what, the previous and new value, when, source, reason and approval.

**State of this repository:** the platform chassis is built (sign-in through InfoDot, company access, profile and security, health checks, shell, CI and deploy). The register and everything in `docs/MASTER_BUILD_PROMPT.md` arrive phase by phase (`docs/ROADMAP.md`). `prototype/` is the browser prototype that proved the workflows; it is reference only.

## Stack

| Layer | Technology |
|---|---|
| Framework | Laravel 13 |
| Language | PHP 8.3 or newer (`composer.json` allows `^8.3`; CI runs 8.4) |
| Frontend | Livewire 3, Alpine.js, Tailwind CSS, the shared dot-ui header, Roboto |
| Database | SQLite in production (WAL mode); PostgreSQL 16 is the second engine the test suite runs against |
| Auth | Laravel Jetstream and Sanctum; InfoDot is the only sign-in (shared `dot-sso-client`), company access from InfoDot entitlements |
| Realtime | Laravel Reverb (available; nothing uses it yet) |
| Quality gates | Pint, PHPStan level 5 with an empty baseline, PHPUnit, an axe accessibility sweep, `composer audit` and `npm audit` |

## Run

```bash
composer setup            # install, .env, key, migrate, build
composer dev              # server, queue worker, logs and Vite together
```

## Test

```bash
php -d memory_limit=2G vendor/bin/phpunit                 # the suite (SQLite, in memory)
vendor/bin/pint --test                                    # style
env -u CLAUDECODE -u AI_AGENT -u CLAUDE_CODE_ENTRYPOINT vendor/bin/phpstan analyse --memory-limit=2G --no-progress
sh tests/Support/signed-in-smoke.sh                       # every page, with the production caches on
npm run build && sh tests/a11y/run.sh                     # rendered accessibility sweep (axe, WCAG 2.2 A/AA)
```

## Deploy

By hand, after a verified InfoDot backup: see `docs/deployment.md`. Merging does not deploy.

## Where things are

- `docs/USER_GUIDE.md`, `docs/RUNBOOK.md`, `docs/DISASTER_RECOVERY.md`, `docs/ARCHITECTURE.md`, `docs/OWNER_ITEMS.md`, `docs/uat/ACCEPTANCE.md`: the guides, the plan for a lost host, the architecture, the owner's checklist and the acceptance framework.
- `docs/programme/`: one report per phase (P1 to P12) and the final enterprise-readiness report.

- `docs/MASTER_BUILD_PROMPT.md`: the owner's specification (54 sections).
- `docs/ROADMAP.md`: the phases that port it.
- `DESIGN.md`: the design system (the Dot control-room direction).
- `CLAUDE.md`: rules for anyone, human or agent, working in this repository.
- `packages/dot-sso-client` and `dot-ui`: the shared sign-in package and header, kept in step with the other Dot platforms by drift tests.

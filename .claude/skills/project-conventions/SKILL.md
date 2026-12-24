---
name: project-conventions
description: Stack, coding, testing, queue and git conventions for this calendar sync app. Use when writing, reviewing or planning code here.
---

# Project conventions

Product scope and data model: `PLAN.md`. Repo: `hellofromahmed/short-term-rentals`.

## Stack
Laravel 13, PHP 8.3+ (the lock file needs 8.4.1+; CI runs 8.4 and 8.5), PHPUnit 12, Pint, PHPCS (`phpcs.xml`). Planned: MySQL, Redis queues, Horizon, sabre/vobject. Check `composer.json` before assuming a package is installed.

## Code
- Thin controllers and commands; logic in plain classes under `app/`.
- Form requests for validation, API resources for JSON, migrations for every schema change.
- Jobs: idempotent, explicit `tries`, `backoff`, `timeout`; unique where duplicates would hurt; `timeout` below the connection's `retry_after`.
- Dispatch jobs and events that depend on a transaction after commit.

## Tests
- Every behaviour change has a test. Fake HTTP, queue, mail and time; no real network calls.
- Tests use in-memory SQLite and the sync queue, so verify MySQL or Redis specific behaviour separately.

## Git
- `trunk`: releases, merged only by the owner. `develop`: integration.
- Work on `feature/<issue>-<slug>` from `develop`, PR into `develop`.

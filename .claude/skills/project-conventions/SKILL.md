---
name: project-conventions
description: Stack, coding, testing, queue and git conventions for this calendar sync app. Use when writing, reviewing or planning code here.
---

# Project conventions

Product scope and data model: `PLAN.md`. Repo: `hellofromahmed/short-term-rentals`.

## Stack
Laravel 13, PHPUnit 12, Pint, PHPCS (`phpcs.xml`). Code must run on PHP 8.4 (the lock file needs 8.4.1+; CI runs 8.4 and 8.5; Sail runs 8.5). MySQL 8.4, Redis (queues and cache) and Horizon (runs the queue workers) are in use through Sail. sabre/vobject reads the calendar feeds. Check `composer.json` before assuming a package is installed.

## Commands and data
- On the host: `php artisan test`, `vendor/bin/phpcs`, `vendor/bin/pint --test`, `composer audit` (developers also `vendor/bin/pint`).
- Through Sail (`vendor/bin/sail`): Artisan against the app, anything needing MySQL or Redis, and Node or Composer installs after setup.
- Check-only roles (review, QA, security) use `vendor/bin/pint --test`, never `pint` without `--test` or `phpcbf`.
- Use only fake data locally: Boost's database and log tools put rows and logs into agent context.

## Code
- Thin controllers and commands; logic in plain classes under `app/`.
- Form requests for validation, API resources for JSON, migrations for every schema change.
- Jobs: idempotent, explicit `tries`, `backoff`, `timeout`; unique where duplicates would hurt; `timeout` below the connection's `retry_after`.
- The worker stops jobs at 60 s, so every job `$timeout` is below 60. These project limits override generic skill examples.
- Dispatch jobs and events that depend on a transaction after commit.

## Tests
- Every behaviour change has a test. Fake HTTP, queue, mail and time; no real network calls.
- Tests use in-memory SQLite and the sync queue, so verify MySQL or Redis specific behaviour separately.

## Git
- `trunk`: releases, merged only by the owner. `develop`: integration.
- Work on `feature/<issue>-<slug>` from `develop`, PR into `develop`.

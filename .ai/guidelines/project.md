# Project

## Local data
- Use only fake data locally. Boost's database and log tools put rows and log entries into agent context.
- Never log feed URLs. They are secrets.

## Queue
- MySQL and Redis are in use, both through Sail.
- The `queue` service runs Horizon (`config/horizon.php`): 3 processes for the `default` queue and exactly 1 for `conflicts`, which `DetectConflicts` and `SendConflictEmail` use so that detection never runs during a send. A new queue needs a supervisor there.
- Workers stop jobs at 60 seconds, so every job's `$timeout` must be below 60. A timeout ends that worker process, Horizon starts another, and the job is retried unless it sets `failOnTimeout`.
- Horizon does not reload code, so run `vendor/bin/sail restart queue` after code changes. After `.env` changes, run `vendor/bin/sail restart queue scheduler`, adding `laravel.test` for an `APP_ENV` change (the web server keeps the value it started with). After `compose.yaml` changes, run `vendor/bin/sail up -d`.

## Precedence
- These project limits override generic skill examples, such as `$timeout = 120` in `queue-jobs.md`.

## Agent instructions
- Change these guidelines in `.ai/guidelines/`, then regenerate. Do not edit the generated block in `CLAUDE.md`.
- Review changes to `.ai/**` and `config/boost.php` like code.

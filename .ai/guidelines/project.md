# Project

## Local data
- Use only fake data locally. Boost's database and log tools put rows and log entries into agent context.
- Never log feed URLs. They are secrets.

## Queue
- MySQL and Redis are in use, both through Sail.
- The worker runs `queue:work` and stops jobs at 60 seconds, so every job's `$timeout` must be below 60. A timeout restarts the worker container, and the job is retried unless it sets `failOnTimeout`.
- The worker does not reload code, so run `vendor/bin/sail restart queue` after code changes. After `.env` changes, run `vendor/bin/sail restart queue scheduler`. After `compose.yaml` changes, run `vendor/bin/sail up -d`.

## Precedence
- These project limits override generic skill examples, such as `$timeout = 120` in `queue-jobs.md`.

## Agent instructions
- Change these guidelines in `.ai/guidelines/`, then regenerate. Do not edit the generated block in `CLAUDE.md`.
- Review changes to `.ai/**` and `config/boost.php` like code.

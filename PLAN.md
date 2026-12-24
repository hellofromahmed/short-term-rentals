# Calendar sync for short-term rentals

## Problem
A host lists one property on several sites. If the calendars are not in sync, two guests can book the same nights.

## Version 1 (in scope)
- Properties, each with several iCal feed URLs
- Import feeds on a schedule, using queued jobs
- Store bookings without duplicates; handle changed and removed bookings
- Detect overlapping bookings and send one email per new conflict
- Artisan commands and a small JSON API
- Tests, Docker setup, README, CI

## Out of scope
UI, user accounts, payments, direct Airbnb/Booking.com APIs, writing back to calendars.

## Stack
Latest Laravel, MySQL, Redis queues, Horizon, Pest or PHPUnit, sabre/vobject for iCal.

## Data
- properties: name, timezone
- feeds: property_id, url (encrypted), url_hash (SHA-256 of the trimmed URL), last_synced_at, last_error, etag; unique (property_id, url_hash)
- bookings: feed_id, uid, starts_on, ends_on (exclusive), cancelled_at; unique (feed_id, uid)
- conflicts: booking_a_id, booking_b_id, notified_at, resolved_at

## Rules to get right
- The end date is the checkout day, so `ends_on` is exclusive: a checkout and a check-in on the same day is not a conflict.
- A UID over 512 bytes is never truncated: the importer skips that event, records an app-defined message and imports the rest.
- Importing the same feed twice changes nothing.
- A failed or broken download must never delete bookings.
- Feed URLs are secrets and user input: never commit real ones; block private network addresses (SSRF), including after redirects.

## Phases
| Phase | Build | Done when | You practise | Rough hours |
|---|---|---|---|---|
| 0 Setup | Laravel app, Docker (MySQL, Redis), CI | A test passes in CI | Current Laravel structure | 2-3 |
| 1 Import | Models, iCal parsing, `feed:add`, `feed:sync` (no queue yet) | Fixture feed imports twice with no duplicates | Eloquent, migrations, testing | 4-6 |
| 2 Queues | SyncFeed job, scheduler, retries with backoff, timeouts, unique jobs, failed jobs | A broken feed retries, is recorded, and others still sync | Core queue skills | 5-7 |
| 3 Conflicts | Detection, events, queued email | One email per new conflict, even if a job runs twice | Events, idempotency, transactions | 4-6 |
| 4 Production | Horizon, batches, rate limit per host, logs, SSRF protection | 500 fake feeds sync and you can explain the numbers | Scaling and observability | 4-6 |
| 5 Publish | JSON API, README, licence, release | A stranger can run it from the README | Documentation | 3-4 |

# Calendar sync for short-term rentals

## Problem
A host lists one property on several sites. If the calendars are not in sync, two guests can book the same nights.

## Version 1 (in scope)
- Properties, each with several iCal feed URLs
- Import feeds on a schedule, using queued jobs
- Store bookings without duplicates; handle changed and removed bookings
- Detect overlapping bookings and email the host about new conflicts, grouped per property
- Artisan commands and a small JSON API
- Tests, Docker setup, README, CI

## Out of scope
UI, user accounts, payments, direct Airbnb/Booking.com APIs, writing back to calendars.

## Stack
Latest Laravel, MySQL, Redis queues, Horizon, Pest or PHPUnit, sabre/vobject for iCal.

## Data
- properties: name, timezone, email (optional), conflicts_emailed_at, checks_paused_at, checks_paused_notified_at
- Host email addresses are stored as plain text in version 1 (owner decision); feed URLs are encrypted
- feeds: property_id, url (encrypted), url_hash (SHA-256 of the trimmed URL), last_synced_at, last_error, etag; unique (property_id, url_hash)
- bookings: feed_id, uid, starts_on, ends_on (exclusive), cancelled_at; unique (feed_id, uid)
- conflicts: booking_a_id, booking_b_id, notified_at, resolved_at

## Rules to get right
- The end date is the checkout day, so `ends_on` is exclusive: a checkout and a check-in on the same day is not a conflict.
- A UID over 512 bytes is never truncated: the importer skips that event, records an app-defined message and imports the rest.
- Importing the same feed twice changes nothing.
- A failed or broken download must never delete bookings.
- Feed URLs are secrets and user input: never commit real ones; block private network addresses (SSRF), including after redirects.

## Conflict rules
- A conflict is two bookings of one property, from different feeds, both not cancelled and ending after today (property timezone), whose nights overlap (`ends_on` is exclusive).
- Identical start and end dates are not a conflict, because sites that import each other's calendars repeat stays. An exact-date double booking is therefore not reported.
- Overlaps within one feed are ignored.
- Each pair has one row, lower booking ID first. It is resolved when it no longer holds, and re-opened if it returns, to be emailed again unless the carry-over rule below applies.
- A property has at most 1,000 open conflicts; further ones are recorded once some resolve.
- A property with more than 10,000 upcoming bookings (not cancelled, ending after today) is not searched: no conflict is added or re-opened, and a warning is logged. Open conflicts that no longer hold are still resolved.

## Email rules
- A new conflict waits 30 minutes (`CONFLICT_NOTIFY_AFTER_MINUTES`) before it is emailed, so that a false alarm can disappear. Keep the wait longer than the sync interval, so that both calendars are read again first.
- One email per property holds all its waiting conflicts that still hold when it is sent. It lists the 50 earliest and summarises the rest per pair of calendars.
- A property gets at most one email in 60 minutes; conflicts found in between go in the next one. The hour is taken before sending and given back when the send fails, so a lost reply from the mail server can repeat an email (up to 3 copies). A send killed by a timeout keeps the hour. A changed address resets it.
- A job makes 3 attempts; once it is given up, the property is left for an hour.
- At 1,000 open conflicts, an email that lists conflicts says there may be more.
- A property over the 10,000 upcoming booking limit is told once that new double bookings are not being checked, in the same email as waiting conflicts or alone, and it counts toward the hour. Going back under and over again, or a changed address, tells them again.
- Delivery is at-least-once: a crash just after sending may repeat an email, but none is silently lost that way.
- A property without an address gets no email, and its conflicts stay unsent. A changed address is told about all open conflicts.
- A re-opened conflict is emailed again, unless the carry-over rule applies.
- Carry-over: a feed can change its event IDs, which cancels a booking and creates another. A new or re-opened pair with the same two feeds and the same dates for each as a conflict open at the start of the detection run takes over its age and `notified_at` (an emailed one wins, otherwise the oldest). A conflict resolved on an earlier run is not carried over.
- Accepted: a cancellation and a rebooking with the same dates are not emailed again unless a sync cancels the old booking and detection runs before the new one appears, which can take weeks (empty calendar, events without a usable ID, failing syncs, lost detection). A second identical pair counts as already emailed. So does an emailed booking that was moved and then given a new ID, although the new dates were never sent.
- Accepted: at 1,000 open conflicts, and after a pause above the booking limit, a recreated conflict can be treated as new.
- Over SMTP, a mail server that is not local gets the email only over TLS (STARTTLS or implicit) with certificate and host name checks, whatever `MAIL_URL` says; with the checks off, nothing is sent. Local is exactly `127.0.0.1`, `localhost` or `[::1]`, plus `mailpit` in the `local` and `testing` environments. No exceptions for a server without TLS or with a self-signed certificate.
- That rule is applied where the conflict email is sent, so any new mail path must apply it. Non-SMTP transports are not checked; revisit when a mail provider is added.

## Queue rules
- Horizon runs the workers. `default` (feed syncs) has exactly 3 processes; `conflicts` (detection and conflict email) has exactly 1, so detection never runs during a send. A slow mail server therefore delays detection.
- Every job timeout is below the worker's 60 seconds, which is below `retry_after` (90).
- A sync of all feeds is queued in batches of 100 that allow failures. A sync job holds a lock for its feed for up to 4,500 seconds, so a feed has one job waiting, retrying or running. Batch rows older than 7 days are pruned.
- Each feed host (the one in the stored link) gets at most `FEED_HOST_RATE_LIMIT` (10 by default) queued syncs in a window of 10 seconds. Redirect targets and `feed:sync` without `--queue` are not counted, and each host name counts by itself.
- A sync over the limit is released and logs `Feed sync released.` (`feed_id`, `delay_seconds`; at most 300). If it cannot get a slot within an hour of its dispatch, it logs `Feed sync deferred.` (`feed_id`) and ends; the next scheduled run tries again.
- A release is not an attempt: a sync job is given up after 3 exceptions or runs whose worker was killed (counted together), or one timeout.
- Accepted: the same feed synced twice side by side (a job waiting over 4,500 seconds, or a retry) is serialised by the feed row lock, but the older download can be applied last, until the next sync.
- The dashboard has no login: it answers only with `APP_ENV=local` and the host `localhost`, `127.0.0.1` or `[::1]`. This is not authentication. It loads a stylesheet from `fonts.bunny.net`.
- Each sync attempt that ends in the process logs one `Feed sync finished.` line: `feed_id`, `result` (`imported`, `failed`, `discarded`, `stopped`), `duration_ms` (null when stopped) and, when failed or discarded, `reason` (only a `FeedImportException` message). It holds no URL, host, UID or feed text. A `FeedImportException` is not reported with a trace.
- Accepted: no line for a feed already gone when the job starts, or for a killed attempt followed by a successful one; a rare double line (timeout between the line and job completion); a timeout during clean-up logs `stopped` although the import is committed; a removed feed whose job times out logs `stopped`.
- While Redis cannot be reached, its connection failures are logged as one line a minute. Other Redis errors are reported as usual.

## API rules
- One bearer token (`API_TOKEN`, at least 32 characters) protects every route under `/api`; there are no accounts. It may delete properties and feeds permanently and set the host's email address.
- 60 requests per one-minute window per IPv4 address or IPv6 /64, counted before the token is checked. Requests without a valid address share one allowance. The count is exact under parallel requests only with a Redis store, and even then it resets when a request stamped just before a window start reaches Redis after it.
- Before any Laravel Cloud deployment, verify the proxy chain and that `$request->ip()` is the caller's address, not a proxy's or one the caller can choose.
- No response holds a feed link, its hash, a booking UID or an email address. Errors have fixed messages, and the log gets only the exception class, file and line.
- A feed link and property fields are read from the request body only. No other origin is allowed (CORS).
- Creating a property, adding a feed and both changes refuse a multipart body, because PHP applies a cut-off one as if it were complete.
- A property change needs at least one of `name`, `timezone`, `email` in a JSON or urlencoded body.
- Lists hold 50 entries a page. Bookings are `upcoming` (default: not cancelled, ending after today in the property timezone) or `all`, ordered by start date then ID.
- Conflicts are `open` (default: unresolved, neither stay cancelled or ended; the overlap is not checked again), `resolved` (`resolved_at` set) or `all`, ordered by ID.

## Import rules

### A broken feed changes nothing
The importer throws, and writes neither bookings nor feed status (the sync then records the reason in `last_error`), when:
- the feed is empty, over 1 MiB, over 30,000 lines (a final newline does not add a line) or has an unfolded line over 64 KiB
- it holds over 20,000 semicolons, which bounds the parameters the parser builds in memory
- it names over 100 different timezones in event times, or a timezone definition has several IDs or one over 255 bytes
- a component name holds anything but letters, digits and hyphens
- any property uses quoted-printable encoding, which can make the parser drop the lines after it
- it is not exactly one complete `VCALENDAR`, or cannot be parsed
- it has over 2,000 events or 50 timezone definitions, or an event inside another component
- the property timezone is not valid, or the database fails (reported apart, so it can be retried)
- the import would leave the feed with more than 4,000 upcoming bookings (not cancelled, ending after today in the property timezone)

A download also writes nothing, to bookings or feed status, when the feed's link was replaced or the feed removed while it ran.

### Events
- A missing, repeated, empty, non-text, non-UTF-8 or over-512-byte UID skips the event. All but over-512 also stop that run cancelling absent bookings.
- A UID with `RRULE`, `RDATE` or `RECURRENCE-ID` is skipped. A lone `EXDATE` is ignored.
- Events sharing a UID: identical dates count once; active beats cancelled; differing active dates, or unusable ones, skip the UID.
- All-day without an end, and a timed event starting and ending on one day, are one night.
- Skipped: an all-day end on or before the start, a timed end before the start, mixed date and date-time values, unreadable values, and dates outside 1970-2100 inclusive.
- Times are converted to the property timezone. Floating times, and unknown timezones (with a warning), are read as property time.
- `TENTATIVE` and `TRANSPARENT` events are imported.

### Bookings
- A skipped event leaves its stored booking unchanged.
- `STATUS:CANCELLED` cancels a stored booking, past ones too, and never creates one. An active event reactivates it.
- A booking absent from the feed is cancelled only if it ends after today (property timezone).
- A valid calendar with no events cancels nothing.
- `last_error` holds only counts and app-defined text. `uid` is untrusted text: keep it out of email headers and logs.

### Old bookings
- A booking is old when it is cancelled, or ends on or before today (property timezone). A feed keeps about 10,000; the rest, and their resolved conflicts, are deleted permanently.
- Cancelled bookings go first, then past ones, earliest checkout first in each.
- Never deleted: a booking listed in the calendar just imported (skipped events included), a booking in an open conflict (either side), an active upcoming booking.
- A calendar that is empty or has no usable ID deletes nothing.
- Deleting happens after the import has committed, in its own transaction, at most 5,000 bookings and 20,000 resolved conflict rows a run. A feed therefore converges to the limit over several successful imports.
- Only a feed that may be over the limit locks the property (checked first without a lock). The run waits up to 3 seconds for that lock.
- A run is skipped when the property stays locked longer than that (conflict detection or another feed's run holds it), the feed link changed or a newer import ran. Known limit: a property held for more than about 3 seconds still skips the run. `last_synced_at` is stored to the second, so two imports within one second pass that last check. A skipped or failed run leaves the import in place; the next successful sync tries again.
- Accepted: the limit does not preserve history against a broken or hostile feed, and resolved conflicts and feeds per property stay uncapped (#42).

## Phases
| Phase | Build | Done when | You practise | Rough hours |
|---|---|---|---|---|
| 0 Setup | Laravel app, Docker (MySQL, Redis), CI | A test passes in CI | Current Laravel structure | 2-3 |
| 1 Import | Models, iCal parsing, `feed:add`, `feed:sync` (no queue yet) | Fixture feed imports twice with no duplicates | Eloquent, migrations, testing | 4-6 |
| 2 Queues | SyncFeed job, scheduler, retries with backoff, timeouts, unique jobs, failed jobs | A broken feed retries, is recorded, and others still sync | Core queue skills | 5-7 |
| 3 Conflicts | Detection, queued email, scheduled notify command | New conflicts are emailed grouped per property, once each even if a job runs twice; a crash just after sending may repeat an email | Idempotency, transactions | 4-6 |
| 4 Production | Horizon, batches, rate limit per host, logs, SSRF protection | 500 fake feeds sync and you can explain the numbers | Scaling and observability | 4-6 |
| 5 Publish | JSON API, README, licence, release | A stranger can run it from the README | Documentation | 3-4 |

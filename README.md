# Short-term rentals calendar sync

A host who lists one property on several sites can get double-booked. This app imports the iCal feeds, detects overlapping bookings and emails the host. It is built with Laravel and queues. See [PLAN.md](PLAN.md) for the scope.

**Status:** early development. You can add properties and manage their feeds by command or through a [JSON API](#json-api), which also lists bookings and double bookings, and import the bookings by command. Feeds are synced on a schedule. Overlapping bookings are detected after a sync, and the host is emailed about new ones. Email goes to a local fake inbox only.

## Run it locally

[Laravel Sail](https://laravel.com/docs/sail) runs the app, MySQL 8.4, Redis, [Laravel Horizon](https://laravel.com/docs/horizon) for the queue workers and a scheduler in Docker. You need Docker with Compose, plus PHP 8.4.1+ and Composer on your machine for the first install. On Windows, run everything inside WSL2.

This setup is for local development only. Ports are published on `127.0.0.1`, and the database credentials in `.env.example` are throwaway values. Never expose it with `sail share`.

### First run

```bash
composer install
cp .env.example .env
vendor/bin/sail up -d                  # the first run builds a large image
vendor/bin/sail artisan key:generate
vendor/bin/sail restart queue scheduler  # so both read the new key
vendor/bin/sail artisan migrate
```

The app is then on http://localhost:8000, and the local inbox for its email on http://localhost:8025. After that, `vendor/bin/sail up -d` starts everything and `vendor/bin/sail stop` stops it. `vendor/bin/sail logs queue` shows the worker output.

The `queue` service runs Horizon, whose workers keep the app loaded. After changing code, run `vendor/bin/sail restart queue`, or they keep running the old version. After changing `.env`, run `vendor/bin/sail restart queue scheduler`. A change to `compose.yaml` needs `vendor/bin/sail up -d`, because `restart` does not apply it.

All services come back by themselves after Docker or the computer restarts. `vendor/bin/sail stop` is the off switch: what you stopped stays off until the next `vendor/bin/sail up -d`. This needs Docker itself to start at boot; if it does not, start Docker and, should the services not return, run `vendor/bin/sail up -d`.

### Upgrading an existing checkout

1. Set `LOG_STACK=daily` in your `.env`. An `.env` that says `single` keeps writing one log file that is never rotated.
2. Run `vendor/bin/sail up -d` once. It adds the `scheduler` service and applies the restart policy.
3. Run `vendor/bin/sail restart queue scheduler`.

The old `storage/logs/laravel.log` is left in place; delete it when you no longer need it. Feeds are then fetched without any command from you.

After updating the code, also run `vendor/bin/sail artisan migrate` and `vendor/bin/sail restart queue scheduler`. Until new columns exist, `conflict:notify` fails.

#### Upgrading to Horizon

Install the new packages before anything restarts the worker, or the `queue` service keeps restarting until they are there:

```bash
vendor/bin/sail composer install
vendor/bin/sail up -d                  # recreates the queue service, which now runs Horizon
```

Do not `queue:retry` conflict jobs (`DetectConflicts`, `SendConflictEmail`) that failed before the upgrade: they would run on the `default` queue, beside the `conflicts` worker.

### Turning on conflict emails in an existing checkout

Do this in order, before you give any property an address:

1. In your `.env`, set `MAIL_MAILER=smtp`, `MAIL_HOST=mailpit` and `MAIL_PORT=1025`. The old `log` mailer writes mail into the log files, so conflict emails are not sent with it.
2. Run `vendor/bin/sail up -d` (it adds the `mailpit` service), `vendor/bin/sail artisan migrate` and `vendor/bin/sail restart queue scheduler`.
3. Check that `vendor/bin/sail artisan config:show mail.default` says `smtp`.
4. Only then set addresses with `property:email`.

### Queue workers and the Horizon dashboard

Horizon runs two groups of workers, set in `config/horizon.php`:

| Queue | Processes | Jobs |
|---|---|---|
| `default` | 3 | feed syncs |
| `conflicts` | 1 | conflict detection and conflict emails |

The single `conflicts` process means a property is never checked while an email is being sent, which could send a conflict twice. The price is that a slow mail server delays the checks.

The dashboard is at http://localhost:8000/horizon. It shows the workers, the waiting and finished jobs and the failed jobs, which you can retry there.

- There is no login. It answers only when `APP_ENV=local` **and** you open it as `localhost`, `127.0.0.1` or `[::1]`; every other request gets 403. This stops a web page from reaching it under a name of its own, but it is **not authentication**: anything that can reach the port can view and retry jobs. So it does not work from another device or on a hosted server.
- A retry from the dashboard leaves the job's row in `vendor/bin/sail artisan queue:failed`. `vendor/bin/sail artisan queue:retry` removes that row, but the dashboard keeps its own entry. The two lists can differ for up to 7 days, and a job can be retried twice, which is safe: running a job again changes nothing that is already done.
- Horizon keeps job payloads and exception text in Redis for up to 7 days. Jobs carry only IDs.
- The dashboard page loads a font stylesheet from `fonts.bunny.net`.
- The scheduler records figures for its metrics pages every 5 minutes.

While Redis cannot be reached, the log gets one line a minute that says so, not one for every failed attempt. Workers and syncs carry on by themselves once it is back.

### Front-end assets (optional)

```bash
vendor/bin/sail npm ci --ignore-scripts
vendor/bin/sail npm run build          # or: vendor/bin/sail npm run dev
```

### Another port

If port 8000 is taken, set `APP_PORT` (and `APP_URL` to match) in `.env`, for example `APP_PORT=8080`, then run `vendor/bin/sail up -d` and `vendor/bin/sail restart queue scheduler`. `VITE_PORT` does the same for the Vite server (default 5173).

### Already have a `.env`?

Do not run the `cp` step above, which would overwrite it. Run `composer install`, then copy these values into your `.env`. Without `APP_PORT`, Sail publishes the app on port 80.

```dotenv
APP_URL=http://localhost:8000
APP_PORT=8000
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=laravel
DB_USERNAME=sail
DB_PASSWORD=password
QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_HOST=redis
LOG_STACK=daily
MAIL_MAILER=smtp
MAIL_HOST=mailpit
MAIL_PORT=1025
```

Then start the stack and migrate the MySQL database. Data in an earlier SQLite database is not copied.

```bash
vendor/bin/sail up -d
vendor/bin/sail artisan key:generate   # only if APP_KEY is empty
vendor/bin/sail restart queue scheduler
vendor/bin/sail artisan migrate
```

### Agent tooling

[Laravel Boost](https://laravel.com/docs/boost) provides the guidelines in `CLAUDE.md` and an MCP server (`.mcp.json`). The server runs inside Sail, so start it with `vendor/bin/sail up -d` first.

The guidelines block in `CLAUDE.md` is generated. Do not edit it: change the files in `.ai/guidelines/`, regenerate, and commit the result.

```bash
vendor/bin/sail artisan boost:update --no-discover
```

`config/boost.php` turns these off for every machine, whatever `.env` says:

- project rules and the `record-rule` tool
- the `tinker` and `browser-logs` tools
- the browser logs watcher
- the generated test-enforcement guideline
- the `infer-conventions` skill
- custom executable paths

Use only fake data locally, because Boost's database and log tools put rows and logs into agent context.

## Usage

With the stack running and the database migrated, add a property, give it a feed and import the bookings.

```bash
vendor/bin/sail artisan property:add "Sea View Flat" Europe/Athens --email=host@example.com   # prints the property ID
vendor/bin/sail artisan feed:add 1                                   # 1 is the property ID; asks for the URL
vendor/bin/sail artisan feed:sync 1                                  # 1 is the feed ID; omit it to sync all feeds
```

A feed URL is a secret, so `feed:add` asks for it at a hidden prompt. Do not put it on the command line. It must start with `http://` or `https://`, for example `https://calendar.example.com/sea-view.ics`.

The command also reads the URL from standard input. If you use a file, keep it outside the repository and delete it afterwards. Create it with an editor, never with `echo URL > file`, which puts the URL in your shell history. `umask 077` keeps the new file private to you:

```bash
(umask 077 && nano ~/feed-url.txt)                   # paste the URL, save and exit
vendor/bin/sail artisan feed:add 1 < ~/feed-url.txt
rm ~/feed-url.txt
```

Feeds are synced on a schedule, so `feed:sync` is only needed when you want fresh bookings right away. A failed sync keeps the existing bookings.

### Conflict emails

A property gets conflict emails once it has an address. Give it with `--email=` when you add the property, or set and replace it later:

```bash
vendor/bin/sail artisan property:email 1 host@example.com           # 1 is the property ID
```

Use only fake addresses locally. No command prints an address back, so if you mistype one, run the command again. An address cannot be removed yet. Write `--email=host@example.com` with the `=`; a bare `--email` counts as leaving it out.

- Every 5 minutes the scheduler runs `conflict:notify`, and a queue worker sends one email per property with all the conflicts that are waiting, at most once an [hour](#one-email-an-hour). Read it in the local inbox, http://localhost:8025.
- A new conflict first waits 30 minutes, so that the other calendar is read again and a false alarm can disappear. This does not cover how long another booking site takes to refresh its own calendar, which can be hours.
- To change the wait, set `CONFLICT_NOTIFY_AFTER_MINUTES` in `.env` and run `vendor/bin/sail restart queue scheduler`. Keep it longer than `FEED_SYNC_INTERVAL`.
- An email lists the 50 earliest conflicts and summarises the rest per pair of calendars. A calendar's number is its feed ID in `feed:list`.
- A conflict is emailed once, and again if it goes away and comes back, unless it [counts as one you already know](#calendars-that-change-their-event-ids). An email **may arrive more than once**, for example when the worker dies just after sending it.
- A new address is told about all open conflicts, and about paused checks. While a property has no address, they wait.
- If the mail server is down or refuses the address, the conflicts stay unsent. A job makes 3 attempts, waiting 1 minute and then 5; after that the property is left for an hour. So after a mail outage or wrong mail settings are fixed, emails can take up to an hour.
- A property has at most 1,000 open conflicts. An email that lists conflicts for a property at that number says there may be more.
- A property with more than 10,000 upcoming bookings is not checked for new double bookings. Its host is told once, in the same email as any waiting conflicts or in one of its own, and again if the property drops to 10,000 or fewer and later goes over again.
- With the `log` mailer, or any `failover` or `roundrobin` mailer, nothing is sent, whether `MAIL_MAILER` or `MAIL_URL` selects it: an address, a message or the SMTP username could end up in the log files. The conflicts stay unsent and the worker logs a warning. Use a single mailer, such as `smtp`.
- `MAIL_URL` is optional and replaces the matching `MAIL_*` settings. Start it with `smtp://`, not `smtps://`, and use port 465 for implicit TLS. An empty `MAIL_URL` is ignored.
- A mail server that is not local must use TLS with a certificate the app can verify: the app requires STARTTLS (ports 587 and 25) or implicit TLS (port 465), whatever `MAIL_URL` says. Without it the send fails and the conflicts stay unsent. With certificate checks turned off (`verify_peer=0`) nothing is sent and the worker logs a warning. There is no exception for your own server without TLS or with a self-signed certificate.
- Local means a mail host of exactly `127.0.0.1`, `localhost` or `[::1]`, plus `mailpit` when `APP_ENV` is `local` or `testing`. A tunnel listening on one of these is trusted.
- This rule covers SMTP and the conflict email, the only mail the app sends. Anything new that sends mail must apply it too, and other mail transports are not checked.

#### One email an hour

After an email is sent without an error, the same address gets no other one for that property for 60 minutes. What is found in between goes in the next email, which the 5-minute schedule can put up to 65 minutes after the last. Two limits:

- If the mail server takes an email and its reply is lost, the app sees a failed send and tries again, so up to 3 copies can arrive.
- Giving a property a new address starts afresh, so it can be emailed at once.

A send cut off by the worker's time limit uses up the hour, because the email may have gone out.

#### Calendars that change their event IDs

Some calendars give their events new IDs on every download, so each sync replaces the bookings. A new double booking counts as one that is still open if it has the same two calendars and the same dates in each. It keeps that one's waiting time, and is not emailed again if that one was. Other dates or another calendar make it new.

**So you can miss a new booking.** If a guest cancels and another books exactly the same dates, you get no new email unless a sync cancelled the old booking, and conflicts were checked, before the new one appeared. That can take weeks, for example while the calendar is empty, holds an event without a usable ID or fails to sync. A second booking with the same dates, added while the first double booking is open, also counts as already emailed.

### Managing feeds

```bash
vendor/bin/sail artisan feed:list                                    # ID, property, last sync, active bookings, last error
vendor/bin/sail artisan feed:update 1                                # 1 is the feed ID; asks for the new URL
vendor/bin/sail artisan feed:remove 1                                # asks first; add --force to skip the question
```

None of these prints a URL. In `feed:list`, the last sync is in UTC, and a booking is active when it is not cancelled and ends after today in the property's timezone.

`feed:update` replaces the link and keeps the feed's ID and bookings. It takes the URL the same way `feed:add` does, from the hidden prompt or standard input, and clears the last sync time and error. The bookings change only at the next successful sync of the new link: a booking with the same event ID stays, and a future booking that the new calendar does not list is cancelled. If the calendar holds an event without a usable ID, that sync cancels no unlisted bookings.

- Check the link before you give it. A wrong link that is still a valid calendar with events cancels your future bookings at the next sync. Giving the right link and syncing again brings back those whose event IDs match.
- A new link that serves a calendar with no events cancels nothing, so the old future bookings stay active.

`feed:remove` permanently deletes the feed, all its bookings (past ones too) and their conflicts. If you answer no, or run it with `--no-interaction` and without `--force`, nothing is deleted and it exits with status 1.

A sync that is already downloading when you change or remove a feed imports nothing.

#### A feed over the booking limit

A feed can hold up to 4,000 upcoming bookings (not cancelled, ending after today). A sync that would leave more imports nothing and says so in the feed's last error, so the calendar's cancellations and date changes are not applied either. It recovers by itself once a calendar brings the feed to 4,000 or fewer. It can stay stuck if old bookings are never cancelled because the calendar holds an event without a usable ID:

1. Use `feed:update` to give it a link to a calendar without such events. The next sync cancels the future bookings that the calendar does not list.
2. Only if the calendar always has one, use `feed:remove`, then `feed:add`. Removing deletes the feed's bookings and conflicts.

#### Old bookings are removed

**The app permanently deletes old bookings.** A booking is old when it is cancelled, or its checkout day is today or earlier in the property's timezone. Each feed keeps about 10,000 of them. When a successful sync finds more, it deletes the extra ones and their resolved double-booking records: cancelled bookings first, then past ones, the earliest checkout first in each.

It never deletes a booking that the calendar just synced still lists, one in a double booking that is still open, or an upcoming booking that is not cancelled. A calendar with no events, or none with a usable ID, deletes nothing.

One sync deletes at most 5,000 bookings and 20,000 double-booking records, so a large backlog takes several syncs, and a feed can stay over the limit meanwhile. A sync can also skip the clean-up, for example while conflicts are being checked, and the next successful one tries again.

The limit does not preserve history against a broken or hostile calendar: one that keeps sending past events with new IDs can push out real stays. The number of resolved double-booking records and of feeds per property is not limited.

### Scheduled syncing

While the stack is running, the `scheduler` service asks the queue workers to sync every feed every 15 minutes. It downloads nothing itself; the jobs are those of [queued syncing](#queued-syncing). A feed that keeps failing is tried again each time; it is not paused.

To change the interval, set `FEED_SYNC_INTERVAL` in `.env` to a number of minutes (5, 6, 10, 12, 15, 20, 30 or 60) and run `vendor/bin/sail restart queue scheduler`. Any other value syncs every 15 minutes and logs a warning on each run. `vendor/bin/sail artisan schedule:list` shows the schedule.

- `vendor/bin/sail logs scheduler` shows only which scheduled commands ran. Sync results are in the worker output, in the app log and on the feed.
- Each sync, scheduled or by command, writes a `Feed sync finished.` line to the app log with `feed_id`, `result` and `duration_ms`. `result` is `imported`, `failed`, `discarded` (the feed was removed or its link replaced during the sync) or `stopped` (the job was given up after a timeout or too many killed runs; `duration_ms` is null). `failed` and `discarded` lines also say why in `reason`. The line holds no link, host, event ID or calendar text.
- A feed already gone when its job starts gets no line, nor does an attempt whose worker was killed if a later attempt succeeds. Rarely a sync gets a second, `stopped` line, or says `stopped` although its bookings were imported.
- The app writes its log to `storage/logs/laravel-YYYY-MM-DD.log` and keeps 14 daily files (`LOG_DAILY_DAYS`). Container output (`sail logs`) is not rotated by this.
- Failed jobs older than 7 days are deleted by an hourly task. The last error stays on the feed.

### Queued syncing

```bash
vendor/bin/sail artisan feed:sync --queue            # or: feed:sync 1 --queue
```

This downloads nothing itself. It requests one job per feed, in batches of 100 when you ask for all feeds, and the queue workers run them, up to 3 at a time. A feed has at most one job waiting, retrying or running, so asking again adds nothing for that feed. `vendor/bin/sail logs queue` shows the worker output.

- A failure that may pass (network, DNS, database or unexpected error, HTTP status 408, 429 or 5xx) is tried 3 times, waiting 1 minute and then 5 minutes (5 minutes both times if the rate limit below had already put the sync back). Other feeds sync in the meantime.
- A failure that will not pass by itself (refused address or redirect, other status, oversized or encoded response, a calendar that cannot be read) is not retried.
- One feed host gets at most 10 queued syncs in each window of 10 seconds (60 a minute), so up to 20 can fall within 10 seconds where two windows meet. Set `FEED_HOST_RATE_LIMIT` (1 to 1000, per 10 seconds) in `.env` and run `vendor/bin/sail restart queue scheduler` to change it. Any other value counts as 10 and logs a warning on each scheduled sync. A sync over the limit waits on the queue and writes `Feed sync released.` to the log. One that gets no turn within an hour is skipped until the next scheduled run, with a `Feed sync deferred.` line. Redirect targets and `feed:sync` without `--queue` are not limited.
- A job that runs for 55 seconds is stopped and not retried. "The sync took too long or the worker stopped." is stored on the feed, and Horizon replaces that worker process.
- If a worker dies in the middle of a job, for example because its container is killed, the job runs again after 90 seconds and is given up after 3 such runs (errors that are retried count toward the same 3). Run `vendor/bin/sail up -d` if you killed the container yourself.
- The reason for the last failure is stored on the feed, and a job that was given up is listed by `vendor/bin/sail artisan queue:failed`.

Limits:

- A feed must be at a public address. Links to loopback, private network and other reserved addresses, such as your database or Redis, are refused. The same applies to every redirect.
- Only ports 80 and 443 are allowed, and a link cannot hold a `user:password@` login. `feed:add` and `feed:update` refuse such links; where a host name points is checked at each sync.
- A host name with non-ASCII characters must be written in its punycode (`xn--`) form.
- Up to 3 redirects are followed, but never from `https://` to `http://`.
- Downloads use no proxy, so a machine that reaches the internet only through one cannot sync.
- A download, redirects included, is given 20 seconds.
- A feed larger than 1 MiB is refused.
- A feed can hold up to 4,000 upcoming bookings (see [above](#a-feed-over-the-booking-limit)).
- A property with more than 10,000 upcoming bookings is not searched for new overlaps. A warning is logged, the host is emailed about it, and conflicts that no longer hold are still resolved.

For what the limit and batches do with 500 feeds, and how to repeat that run, see [docs/load-test.md](docs/load-test.md).

## JSON API

The API manages properties and feeds, and lists bookings and double bookings. Every request needs one token, and whoever holds it can read, change and delete everything, including where conflict emails go. Make one and put it in `.env` as `API_TOKEN`:

```bash
openssl rand -hex 32
```

While `API_TOKEN` is empty or shorter than 32 characters, every request is refused. To revoke a token, replace it.

Send it as a bearer token. The command below reads it from a variable, so it does not end up in your shell history:

```bash
read -rs API_TOKEN                                   # paste the token
curl -H "Authorization: Bearer $API_TOKEN" -H 'Accept: application/json' http://localhost:8000/api/properties
```

| Method and path | Does | Body fields |
|---|---|---|
| `GET /api/properties` | list | |
| `POST /api/properties` | create | `name`, `timezone`, `email` (optional) |
| `GET /api/properties/{id}` | show | |
| `PATCH /api/properties/{id}` | change | at least one of `name`, `timezone`, `email` |
| `DELETE /api/properties/{id}` | delete | |
| `GET /api/properties/{id}/feeds` | list its feeds | |
| `POST /api/properties/{id}/feeds` | add a feed | `url` |
| `GET /api/properties/{id}/bookings` | list its bookings | |
| `GET /api/properties/{id}/conflicts` | list its double bookings | |
| `GET /api/feeds/{id}` | show | |
| `PATCH /api/feeds/{id}` | replace the link | `url` |
| `DELETE /api/feeds/{id}` | delete | |

- **A feed link is a secret. Send it in the request body only**, never in the query string, which ends up in access logs. A `url` in the query string is ignored. No response holds a link.
- **Send property fields in the body too**, as JSON or urlencoded. They are ignored in the query string, so an email address does not end up in access logs.
- The `POST` and `PATCH` routes above take a JSON or urlencoded body. A multipart body (`curl -F`) is refused with a 422 and nothing is stored or changed, because a cut-off one would be applied as if it were complete.
- **Send links and email addresses as JSON, or with curl's `--data-urlencode`.** Plain `-d` sends the value unencoded, so a `&` cuts it short and a `+` becomes a space.
- A `PATCH` of a property also returns 422 and changes nothing when its body cannot be read or holds none of `name`, `timezone` and `email`.
- A response never holds a host's email address, only `has_email`.
- `DELETE` is permanent and asks nothing. Deleting a property removes its feeds, bookings and conflicts; deleting a feed removes its bookings and their conflicts.
- A new or changed link is downloaded at the next scheduled sync. A feed's `last_synced_at` and `last_error` say how that went.
- Lists hold 50 entries a page; use `?page=2`.
- One IPv4 address, or one IPv6 /64, may send 60 requests per one-minute window, whatever the token. Requests whose address is missing or invalid share one such allowance. A burst that spans two windows can pass up to 120 in a few seconds. More than the limit can also pass in two cases: with parallel requests when the rate limiter's cache store is not Redis (`CACHE_STORE=redis`), and with Redis when a request stamped just before a new window reaches Redis after that window has started, which restarts the count.
- Changing a property's timezone leaves the stored dates until the next successful sync.
- Before deploying to Laravel Cloud, or behind any other proxy, check the proxy chain: which proxies are trusted, and that `$request->ip()` is the caller's address. A proxy's address would put all callers in one allowance, and an address the caller can choose (test with a forged `X-Forwarded-For`) would avoid the limit.

### Bookings and double bookings

Choose what a list holds with `?status=`. Dates are `Y-m-d`, and `ends_on` is the checkout day.

| List | `status` | Holds |
|---|---|---|
| bookings | `upcoming` (default) | not cancelled, ending after today in the property's timezone |
| bookings | `all` | every stored booking, cancelled and past ones too |
| conflicts | `open` (default) | not resolved, and neither stay cancelled or ended |
| conflicts | `resolved` | `resolved_at` is set |
| conflicts | `all` | every stored double booking |

Bookings are ordered by start date, double bookings by when they were first recorded (oldest first). A double booking holds its two bookings as `booking_a` and `booking_b`.

Limits:

- A conflict not yet resolved by detection, whose stay has ended or been cancelled, appears only under `all`.
- `resolved` includes past stays, and shows the bookings' current dates.
- `open` can briefly list a pair that no longer overlaps. The conflict email checks the overlap again before it is sent.
- Not every double booking is listed while a property has 1,000 open conflicts or while its checks are paused (`checks_paused_at` is set; see [conflict emails](#conflict-emails)).
- History is limited, because [old bookings are removed](#old-bookings-are-removed) with their resolved double bookings.

## Checks

```bash
vendor/bin/sail test                   # PHPUnit
vendor/bin/sail bin phpcs              # PSR-12 (phpcs.xml)
vendor/bin/sail bin pint --test        # Laravel code style; drop --test to fix
vendor/bin/sail composer audit         # known vulnerabilities in dependencies
```

Tests use in-memory SQLite, whatever `DB_*` variables your shell exports. Only `TEST_DB_CONNECTION=mysql` runs them on MySQL. `EXPECTED_DB_DRIVER=mysql` tells `DatabaseDriverTest` that MySQL is expected, so a MySQL run needs both. For a run on the host, set both on the command itself (do not put them in `.env`, and do not `export` them, or later test runs in that shell also use MySQL). The host needs a MySQL it can reach: the one in Sail publishes no port, so use the Sail command below for that one, or set `DB_HOST` (and the port and credentials if needed) to another server:

```bash
TEST_DB_CONNECTION=mysql EXPECTED_DB_DRIVER=mysql php artisan test
```

Sail does not forward your shell's variables, so `vendor/bin/sail test` stays on SQLite. In Sail, pass both to the container:

```bash
vendor/bin/sail exec -u sail -e TEST_DB_CONNECTION=mysql -e EXPECTED_DB_DRIVER=mysql laravel.test php artisan test
```

A MySQL run erases the database it uses: `testing`, or `TEST_DB_DATABASE`, never `DB_DATABASE`. Host, port and credentials still come from `DB_*`. The database must already exist and the `DB_USERNAME` user needs access to it.

Sail creates `testing` and gives that user access when it first creates the MySQL volume. If your volume is older, run these two commands once. They keep your data:

```bash
vendor/bin/sail up -d
vendor/bin/sail exec mysql bash /docker-entrypoint-initdb.d/10-create-testing-database.sh
```

GitHub Actions runs the tests, PHPCS, Pint and `composer audit --locked` on pull requests and pushes to `develop` and `trunk`. An advisory published for a locked package fails the audit check, even on a change that touches no dependency.

## Delivery process

Work is tracked on the [delivery board](https://github.com/users/hellofromahmed/projects/2) and run by [Claude Code](https://claude.com/claude-code) agents from `.claude/`.

### Commands

| Command | What it does |
|---|---|
| `/create-issue <idea>` | Creates a GitHub issue in Needs Grooming |
| `/orchestrate <issue number>` | Takes one issue from grooming to Done |
| `/release <version>` | Opens the release PR; after it is merged, publishes the release |

The commands need the GitHub CLI (`gh`) signed in with the `repo` and `project` scopes.

### Board

The orchestrator first decides the issue's size. **S** (a few files, obvious approach, easy to revert) gets a short grooming note and code review only, with no architect, challenger, test plan or QA. **M or larger** goes through every step below. A change that handles feeds, secrets or the API also gets a security review, whatever its size. When unsure, it is M.

Every new issue lands in **Needs Grooming**, however it was created. After that the orchestrator moves it, and comments on the issue at each move.

| Column | What happens |
|---|---|
| Needs Grooming | Waiting |
| Grooming In Progress | The architect proposes an approach, the developer checks effort, the challenger pushes back until it approves. Security joins for feeds, secrets or the API |
| Todo | Approach, acceptance criteria and effort are posted on the issue |
| In Progress | The developer branches from `develop` and opens a draft PR. QA posts the test plan on the issue meanwhile |
| Ready for Review | PR open and CI green |
| Review In Progress | The code reviewer (and security) post a verdict on the PR. Changes requested goes back to In Progress |
| Ready for QA | Review approved |
| QA In Progress | QA runs the test plan and posts results on the PR. Rejected goes back to In Progress, then through review again |
| QA Done | PR marked ready. Follow-up issues are opened from review and QA comments. **The orchestrator waits for the owner to check and approve the merge** |
| Done | Merged into `develop` and the issue closed |

Approve the merge by replying in the Claude Code chat. Claude Code also asks for permission before running `gh pr merge` (`.claude/settings.json`).

After three failed rounds in any loop, the orchestrator stops and asks the owner.

### Team

Product manager, solution architect, challenger, Laravel developer, DevOps engineer, code reviewer, security analyst, QA engineer and docs engineer. Each is defined in `.claude/agents/`.

### Branches and releases

- `feature/<issue>-<slug>` is cut from `develop` and squash-merged back.
- `trunk` holds releases. Only the owner merges into it.

1. `/release` opens a PR from `develop` into `trunk`.
2. The owner merges it with a merge commit.
3. `/release` again: the docs engineer writes the user-facing changelog and the developer publishes the GitHub release with it.

A review approval is a PR comment ending in `Verdict: APPROVED`, because GitHub does not let an account approve its own PR.

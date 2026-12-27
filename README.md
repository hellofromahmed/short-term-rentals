# Short-term rentals calendar sync

A host who lists one property on several sites can get double-booked. This app imports the iCal feeds, detects overlapping bookings and sends an email. It is built with Laravel and queues. See [PLAN.md](PLAN.md) for the scope.

**Status:** early development. You can add properties, manage their feeds and import the bookings by command. Feeds are synced on a schedule. Overlapping bookings are detected and stored after a sync; email is not built yet.

## Run it locally

[Laravel Sail](https://laravel.com/docs/sail) runs the app, MySQL 8.4, Redis, a queue worker and a scheduler in Docker. You need Docker with Compose, plus PHP 8.4.1+ and Composer on your machine for the first install. On Windows, run everything inside WSL2.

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

The app is then on http://localhost:8000. After that, `vendor/bin/sail up -d` starts everything and `vendor/bin/sail stop` stops it. `vendor/bin/sail logs queue` shows the worker output.

The worker runs `queue:work`, which keeps the app loaded. After changing code, run `vendor/bin/sail restart queue`, or the worker keeps running the old version. After changing `.env`, run `vendor/bin/sail restart queue scheduler`. A change to `compose.yaml` needs `vendor/bin/sail up -d`, because `restart` does not apply it.

All services come back by themselves after Docker or the computer restarts. `vendor/bin/sail stop` is the off switch: what you stopped stays off until the next `vendor/bin/sail up -d`. This needs Docker itself to start at boot; if it does not, start Docker and, should the services not return, run `vendor/bin/sail up -d`.

### Upgrading an existing checkout

1. Set `LOG_STACK=daily` in your `.env`. An `.env` that says `single` keeps writing one log file that is never rotated.
2. Run `vendor/bin/sail up -d` once. It adds the `scheduler` service and applies the restart policy.
3. Run `vendor/bin/sail restart queue scheduler`.

The old `storage/logs/laravel.log` is left in place; delete it when you no longer need it. Feeds are then fetched without any command from you.

### Front-end assets (optional)

```bash
vendor/bin/sail npm install --ignore-scripts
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
vendor/bin/sail artisan property:add "Sea View Flat" Europe/Athens   # prints the property ID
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

### Scheduled syncing

While the stack is running, the `scheduler` service asks the queue worker to sync every feed every 15 minutes. It downloads nothing itself; the jobs are those of [queued syncing](#queued-syncing). A feed that keeps failing is tried again each time; it is not paused.

To change the interval, set `FEED_SYNC_INTERVAL` in `.env` to a number of minutes (5, 6, 10, 12, 15, 20, 30 or 60) and run `vendor/bin/sail restart queue scheduler`. Any other value syncs every 15 minutes and logs a warning on each run. `vendor/bin/sail artisan schedule:list` shows the schedule.

- `vendor/bin/sail logs scheduler` shows only which scheduled commands ran. Sync results are in the worker output and on the feed.
- The app writes its log to `storage/logs/laravel-YYYY-MM-DD.log` and keeps 14 daily files (`LOG_DAILY_DAYS`). Container output (`sail logs`) is not rotated by this.
- Failed jobs older than 7 days are deleted by an hourly task. The last error stays on the feed.

### Queued syncing

```bash
vendor/bin/sail artisan feed:sync --queue            # or: feed:sync 1 --queue
```

This downloads nothing itself. It requests one job per feed and the queue worker runs them. A feed has at most one job waiting, retrying or running, so asking again adds nothing for that feed. `vendor/bin/sail logs queue` shows the worker output.

- A failure that may pass (network, DNS, database or unexpected error, HTTP status 408, 429 or 5xx) is tried 3 times, waiting 1 minute and then 5 minutes. Other feeds sync in the meantime.
- A failure that will not pass by itself (refused address or redirect, other status, oversized or encoded response, a calendar that cannot be read) is not retried.
- A job that runs for 55 seconds is stopped and not retried. "The sync took too long or the worker stopped." is stored on the feed, and the worker container restarts and carries on with the next job.
- If the worker dies in the middle of a job, for example because its container is killed, the job runs again after 90 seconds and is given up after 3 tries. Run `vendor/bin/sail up -d` if you killed the container yourself.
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
- A property with more than 10,000 upcoming bookings is not searched for new overlaps. A warning is logged, and conflicts that no longer hold are still resolved.

## Checks

```bash
vendor/bin/sail test                   # PHPUnit
vendor/bin/sail bin phpcs              # PSR-12 (phpcs.xml)
vendor/bin/sail bin pint --test        # Laravel code style; drop --test to fix
vendor/bin/sail composer audit         # known vulnerabilities in dependencies
```

GitHub Actions runs the tests, PHPCS and Pint on pull requests and pushes to `develop` and `trunk`.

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

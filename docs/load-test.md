# 500-feed load run

This run syncs 500 fake feeds through the queue, to see what the batches and the per-host limit do. It never reaches a real feed host.

## Result

Measured on 31 December 2026 on one laptop (14 CPU threads, 15 GB of memory), Docker Engine 29.10.2, PHP 8.5.14 in the `queue` container, 3 workers on `default` and 1 on `conflicts`, `FEED_HOST_RATE_LIMIT=10`. The 500 feeds were on 5 hosts: 300 on `host-1` and 50 on each of `host-2` to `host-5`. Each feed had 3 events.

Run 1 imported into an empty database. Run 2 asked for the same feeds again, unchanged.

| Measure | Run 1 | Run 2 |
| --- | --- | --- |
| Duration, first batch created to last batch finished | 374 s | 368 s |
| Throughput, all hosts (500 / duration) | 1.34 syncs/s | 1.36 syncs/s |
| `host-1`, first to last request | 371 s, 0.81 requests/s | 368 s, 0.82 requests/s |
| `host-2` to `host-5`, first to last request | 59 to 63 s | 50 to 60 s |
| Most requests in any 10 s, `host-1` | 19 | 19 |
| Most requests in any 10 s, each other host | 10 | 10 |
| `duration_ms` p50 / p95 / max | 17 / 27 / 70 | 15 / 24 / 33 |
| Syncs imported | 500 | 500 |
| `Feed sync released.` lines | 1314 | 1357 |
| Feeds released at least once | 450 | 450 |
| Most releases of one feed | 20 | 13 |
| `delay_seconds`, lowest and highest | 1 and 290 | 1 and 289 |
| `Feed sync deferred.` lines | 0 | 0 |
| Failed or stopped syncs, `failed_jobs` rows, feeds with `last_error` | 0 | 0 |
| Largest `conflicts` backlog seen (ready jobs) | 50 | 40 |

After run 1 there were 1500 active bookings. After run 2 every booking row was identical.

## Reading the numbers

- **The limit sets the duration.** A sync takes about 17 ms, so without a limit 3 workers would finish 500 of them in seconds. With 10 per 10 s, the 300 feeds of `host-1` need 30 windows, at least 290 s.
- **The rate stays under the limit.** A window is fixed, not sliding, so a sliding 10 s can cross two windows and hold up to 20 requests. The most seen was 19.
- **A busy host gets about 0.8 requests/s, not 1.** Its requests came in 30 groups, about 12.8 s apart on average (10.1 s to 18.2 s). A likely cause, not measured, is Horizon's default worker sleep of 3 s, which `config/horizon.php` does not change: an idle worker may pick up a released job up to 3 s after it is due. A window also starts with the first sync to reach it, and released jobs come back after whole seconds. So plan for about 2,900 feeds per host in an hour at the default, less than the 3,600 the limit allows.
- **Other hosts are not held behind the busy one.** Each had 50 feeds, over its own limit, and finished in about a minute.
- **Releases are normal.** All but the first 10 feeds of each host waited. A release is not an attempt, so nothing was given up.
- **`conflicts` keeps up.** Its one worker fell at most 50 jobs behind, and the queue was empty at the first sample (about 1 s later) after its last backlog.
- **Not covered:** deferral (no sync waited an hour), slow or failing feed hosts, large feeds, conflict emails, and the scheduler.

A batch row stays in `job_batches` after the data is removed. The hourly `queue:prune-batches` deletes it after 7 days.

## How it stays off the network

`compose.load.yaml` is opt-in. With it:

- `queue` is only on the `load` network. That network is internal, in isolated gateway mode, so it has no route out and the host has no address on it.
- A `fake-feeds` container answers for `host-1.feeds.test` to `host-5.feeds.test`. It publishes no port and gets no `.env`; only its router file is mounted, read-only.
- The network uses `11.11.0.0/24`, because the app refuses feeds at private addresses. The app's protection is unchanged.

Check it before seeding, with `queue` running (add the `-p` and `-f` options of the procedure you use):

```sh
docker compose exec -u sail queue php -r '
foreach (["1.1.1.1:443", "172.17.0.1:80", "host.docker.internal:80"] as $target) {
    echo $target, @stream_socket_client("tcp://$target", $code, $message, 3) ? " REACHED" : " unreachable", PHP_EOL;
}
foreach (range(1, 5) as $n) {
    echo "host-$n ", json_encode(array_column(dns_get_record("host-$n.feeds.test", DNS_A), "ip")), PHP_EOL;
}'
docker compose exec queue cat /proc/net/route
```

Every target must be `unreachable`, every host must resolve to an address in `11.11.0.0/24`, and the route table must have no default route (no line with destination `00000000`). Stop if any of these fails.

## Run it in a separate Compose project

This is how the numbers above were measured. It has its own database and volumes, so your local data is not touched. Use a second checkout (for example `git worktree add ../load-run`) with `vendor/` installed and its own `.env`: copy `.env.example`, then run `php artisan key:generate`. The `sail-8.5/app` image must already be built.

```sh
export WWWUSER=$(id -u) WWWGROUP=$(id -g)
load="docker compose -p load11 -f compose.yaml -f compose.load.yaml"

# Name the services: laravel.test, mailpit and scheduler would publish ports or add work.
$load up -d --no-build mysql redis queue fake-feeds
# Run the check above now.
$load exec -u sail queue php artisan migrate --force
$load exec -u sail queue php artisan db:seed --class=LoadTestSeeder
$load exec -u sail queue php artisan feed:sync --queue
```

The run is over when every row of `job_batches` has a `finished_at`. A batch with a failed sync never gets one: it is over when its `pending_jobs` equals its `failed_jobs`. Duration comes from those timestamps, the request rate from `$load logs fake-feeds` (one `feed-request <time> <host>` line each), and `duration_ms`, releases and deferrals from `storage/logs`.

Teardown:

```sh
$load exec -u sail queue php artisan db:seed --class=LoadTestCleanupSeeder
$load down -v   # only the load11 project and its volumes
```

Then delete the second checkout.

## Run it on your local stack

This uses your local MySQL and Redis. It was not run for the numbers above. It needs an empty `feeds` table, `APP_ENV=local`, and empty queues. Keep `SAIL_FILES` set on **every** `sail up` until the teardown, in any terminal you use, or `queue` goes back on the normal network.

```sh
export SAIL_FILES=compose.yaml:compose.load.yaml
vendor/bin/sail up -d
vendor/bin/sail stop scheduler
# Run the check above now.
vendor/bin/sail artisan db:seed --class=LoadTestSeeder
vendor/bin/sail artisan feed:sync --queue
```

Teardown, after every batch has finished:

```sh
vendor/bin/sail artisan db:seed --class=LoadTestCleanupSeeder
docker compose -f compose.yaml -f compose.load.yaml rm -sf fake-feeds
unset SAIL_FILES
vendor/bin/sail up -d                  # puts queue, mysql, redis and mailpit back
docker network rm <project>_load       # see `docker network ls`
vendor/bin/sail ps                     # queue and scheduler must be up
```

Do not add `-v` to any of these, and never use `migrate:fresh` to clean up: both delete your local data. The cleanup seeder deletes only properties named `Load test ...` whose feeds are all on `*.feeds.test`, with their bookings.

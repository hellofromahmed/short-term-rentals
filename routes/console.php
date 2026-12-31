<?php

use App\Ical\FeedHostRateLimit;
use App\Ical\SyncInterval;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$syncCron = SyncInterval::cron(config('feeds.sync_interval'));

// Only queues the jobs. The unique lock of each job is what stops duplicates; the short expiry keeps
// a killed scheduler from blocking syncs for the default 24 hours.
$sync = Schedule::command('feed:sync --queue')
    ->cron($syncCron ?? SyncInterval::DEFAULT_CRON)
    ->withoutOverlapping(5);

if ($syncCron === null) {
    // The value is left out: it comes from .env and could be anything.
    $sync->before(fn () => Log::warning('FEED_SYNC_INTERVAL is not valid, so feeds sync every 15 minutes.'));
}

if (FeedHostRateLimit::parse(config('feeds.host_rate_limit')) === null) {
    // The value is left out here too.
    $sync->before(fn () => Log::warning(
        'FEED_HOST_RATE_LIMIT is not valid, so each feed host gets 10 syncs per 10 seconds.',
    ));
}

// Emails hosts about conflicts that have waited long enough. A run that is missed or fails is made
// good by the next one, because unsent conflicts stay unsent.
Schedule::command('conflict:notify')->everyFiveMinutes()->withoutOverlapping(5);

// The figures behind the metrics pages of the Horizon dashboard. The overlap lock also means that,
// while Redis is down, the run stops before the command starts and no stack trace is logged.
Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping(5);

// Hourly, because a local machine is often asleep at any fixed time of day.
Schedule::command('queue:prune-failed --hours=168')->hourly();

// The rows of the batches that syncs are queued in. A batch with a failed sync is never finished.
Schedule::command('queue:prune-batches --hours=168 --unfinished=168 --cancelled=168')->hourly();

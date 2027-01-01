<?php

namespace App\Jobs\Middleware;

use App\Ical\FeedHostRateLimit;
use App\Jobs\SyncFeed;
use App\Models\Feed;
use Closure;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Lets each feed host have only so many queued syncs in a window of 10 seconds.
 *
 * A sync over the limit is put back on the queue. One that cannot get a slot within an hour of its
 * dispatch is skipped until the next scheduled run. The host is part of a secret, so the limiter
 * key holds only its keyed hash, and no log line names it.
 */
class LimitFeedHost
{
    private const MAX_DELAY_SECONDS = 300;

    private const RELEASE_WINDOW_SECONDS = 3600;

    public function handle(SyncFeed $job, Closure $next): void
    {
        $key = $this->key($job->feedId);

        // Without a host there is nothing to limit. The job records what is wrong with the feed.
        if ($key === null) {
            $next($job);

            return;
        }

        $limit = FeedHostRateLimit::parse(config('feeds.host_rate_limit')) ?? FeedHostRateLimit::DEFAULT_REQUESTS;

        // Counted and compared in one step, so that workers side by side cannot overshoot.
        $overflow = RateLimiter::hit($key, FeedHostRateLimit::WINDOW_SECONDS) - $limit;

        if ($overflow <= 0) {
            $next($job);

            return;
        }

        // Spread over the coming windows, so that not all of them come back at once.
        $delay = min(self::MAX_DELAY_SECONDS, max(
            1,
            RateLimiter::availableIn($key) + intdiv($overflow - 1, $limit) * FeedHostRateLimit::WINDOW_SECONDS,
        ));

        // A job queued before this limit existed has no dispatch time and may only try so often.
        if (
            $job->dispatchedAt === null
            || now()->getTimestamp() + $delay > $job->dispatchedAt + self::RELEASE_WINDOW_SECONDS
        ) {
            $this->log('Feed sync deferred.', ['feed_id' => $job->feedId]);

            return;
        }

        $job->release($delay);
        $this->log('Feed sync released.', ['feed_id' => $job->feedId, 'delay_seconds' => $delay]);
    }

    /**
     * Null when the feed is gone or its link cannot be read. Never throws.
     */
    private function key(int $feedId): ?string
    {
        try {
            $url = Feed::query()->find($feedId)?->url;
            $host = $url === null ? '' : $this->host($url);
        } catch (Throwable) {
            return null;
        }

        return $host === '' ? null : 'feed-host:'.hash_hmac('sha256', $host, (string) config('app.key'));
    }

    private function host(#[\SensitiveParameter] string $url): string
    {
        // `example.com.` is the same host as `example.com`.
        return rtrim(strtolower((new Uri($url))->getHost()), '.');
    }

    /**
     * @param  array<string, int>  $context
     */
    private function log(string $message, array $context): void
    {
        try {
            Log::info($message, $context);
        } catch (Throwable) {
            // A log that cannot be written must not change what happens to the sync.
        }
    }
}

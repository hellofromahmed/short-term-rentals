<?php

namespace App\Ical;

use App\Jobs\SyncFeed;
use App\Models\Feed;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use Throwable;

/**
 * Queues the syncs of many feeds as batches of at most 100 jobs.
 *
 * A batch ignores `ShouldBeUnique`, so the unique lock of each job is taken here, and only the jobs
 * that got theirs are queued.
 */
class FeedSyncDispatcher
{
    public const BATCH_NAME = 'Feed sync';

    private const BATCH_SIZE = 100;

    public function __construct(private Cache $cache)
    {
        //
    }

    /**
     * @param  iterable<Feed>  $feeds
     * @return int how many feeds a sync was asked for, those whose sync is already waiting included
     */
    public function dispatch(iterable $feeds): int
    {
        $requested = 0;

        foreach (LazyCollection::make($feeds)->chunk(self::BATCH_SIZE) as $chunk) {
            $ids = $chunk->map(fn (Feed $feed): int => $feed->id)->values()->all();
            $this->dispatchBatch($ids);
            $requested += count($ids);
        }

        return $requested;
    }

    /**
     * A push that fails leaves no lock behind, so the next run can queue these feeds again.
     *
     * @param  list<int>  $feedIds
     */
    private function dispatchBatch(array $feedIds): void
    {
        $lock = new UniqueLock($this->cache);
        $jobs = [];

        try {
            foreach ($feedIds as $feedId) {
                $job = new SyncFeed($feedId);

                if ($lock->acquire($job)) {
                    $jobs[] = $job;
                }
            }

            if ($jobs !== []) {
                // One failed sync must not cancel the rest of its batch.
                Bus::batch($jobs)->name(self::BATCH_NAME)->allowFailures()->dispatch();
            }
        } catch (Throwable $exception) {
            foreach ($jobs as $job) {
                try {
                    $lock->release($job);
                } catch (Throwable $releaseException) {
                    // The push failure is what the caller must see. This lock runs out by itself.
                    try {
                        // Never the message or the object: either can hold a secret.
                        Log::warning('Releasing a feed sync lock failed.', [
                            'feed_id' => $job->feedId,
                            'exception' => $releaseException::class,
                        ]);
                    } catch (Throwable) {
                        // A failing logger must not stop the other releases.
                    }
                }
            }

            throw $exception;
        }
    }
}

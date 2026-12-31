<?php

namespace App\Ical;

use App\Jobs\DetectConflicts;
use App\Models\Feed;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Downloads one feed, imports it and records a failure on the feed row. This is the one place
 * where errors are stripped of secrets, so it only ever throws a FeedImportException.
 * After a successful import it queues conflict detection for the property, before old bookings are
 * removed.
 * Each call writes one line that says how it ended.
 *
 * On success the importer writes the feed row through its own instance, so refresh `$feed`.
 * Do not call it inside a transaction: the importer's retries need to own theirs.
 */
class FeedSynchronizer
{
    public function __construct(private FeedFetcher $fetcher, private FeedImporter $importer)
    {
        //
    }

    /**
     * @throws FeedImportException
     */
    public function sync(Feed $feed): ImportResult
    {
        $startedAt = hrtime(true);
        $failure = null;

        try {
            // The contents are never held in a variable, only passed as a sensitive parameter.
            $result = $this->importer->import(
                $feed,
                $this->fetcher->fetch($feed->url),
                fn () => $this->queueConflictDetection($feed),
            );
        } catch (FeedImportException $exception) {
            $failure = $exception;
        } catch (Throwable $exception) {
            $this->logFailure('Feed sync failed.', $feed, $exception);
            $failure = new FeedImportException(
                FeedImportException::UNEXPECTED_MESSAGE,
                FeedImportException::UNEXPECTED_FAILURE,
            );
        }

        if ($failure !== null) {
            $this->recordFailure($feed, $failure);

            if ($this->wasRemovedOrRelinked($feed)) {
                $failure->markDiscarded();
            }

            $outcome = $failure->isDiscarded() ? SyncOutcome::Discarded : SyncOutcome::Failed;
            $outcome->log($feed->id, $startedAt, $failure->getMessage());

            throw $failure;
        }

        SyncOutcome::Imported->log($feed->id, $startedAt);

        return $result;
    }

    /**
     * The import is committed, so failing to queue must not fail the sync. The next successful sync
     * of the property queues it again.
     */
    private function queueConflictDetection(Feed $feed): void
    {
        try {
            // Keep this a bare statement: the job is pushed when the pending dispatch is destroyed.
            DetectConflicts::dispatch($feed->property_id);
        } catch (Throwable $exception) {
            $this->logFailure('Queuing conflict detection failed.', $feed, $exception);
        }
    }

    /**
     * `last_synced_at` is left alone, so it keeps the time of the last successful sync.
     */
    private function recordFailure(Feed $feed, FeedImportException $failure): void
    {
        try {
            // Not through the model, which skips a write when the value it loaded already matches.
            // The hash keeps the failure of a link that was replaced meanwhile off the feed.
            Feed::query()
                ->where('url_hash', $feed->url_hash)
                ->whereKey($feed->getKey())
                ->update(['last_error' => $failure->getMessage()]);
        } catch (Throwable $exception) {
            $this->logFailure('Saving the feed error failed.', $feed, $exception);
        }
    }

    /**
     * If this cannot be checked, the sync counts as failed, so that it can still be retried.
     */
    private function wasRemovedOrRelinked(Feed $feed): bool
    {
        try {
            return ! Feed::query()->where('url_hash', $feed->url_hash)->whereKey($feed->getKey())->exists();
        } catch (Throwable $exception) {
            $this->logFailure('Checking the feed link failed.', $feed, $exception);

            return false;
        }
    }

    /**
     * Never the message or the object: either can hold the URL or feed text. Never throws.
     */
    private function logFailure(string $message, Feed $feed, Throwable $exception): void
    {
        try {
            Log::error($message, [
                'feed_id' => $feed->id,
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
        } catch (Throwable) {
            // A log that cannot be written must not change what happens to the sync.
        }
    }
}

<?php

namespace App\Jobs;

use App\Ical\FeedImportException;
use App\Ical\FeedSynchronizer;
use App\Ical\SyncOutcome;
use App\Jobs\Middleware\LimitFeedHost;
use App\Models\Feed;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\CountCrashesAsExceptions;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Syncs one feed on the queue. It carries only the feed ID, so no secret is stored with it, and
 * everything it stores or throws is free of URLs and feed text.
 *
 * The number of attempts is unlimited, because the rate limit per host releases jobs. A job is given
 * up after 3 exceptions or 3 runs whose worker was killed.
 *
 * The timeout stays below the worker's 60 seconds and the connection's `retry_after`. The unique
 * lock outlasts the hour in which a job may be released, and the three attempts and their backoff.
 */
#[Tries(0)]
#[MaxExceptions(3)]
#[CountCrashesAsExceptions]
#[Backoff([60, 300])]
#[Timeout(55)]
#[FailOnTimeout]
#[UniqueFor(4500)]
class SyncFeed implements ShouldBeUnique, ShouldQueue
{
    use Batchable;
    use Queueable;

    /** Short enough that the importer's three transaction attempts fit inside the timeout. */
    private const LOCK_WAIT_SECONDS = 3;

    private const STOPPED_MESSAGE = 'The sync took too long or the worker stopped.';

    /** Unix time. Not a promoted property, so that a job queued before it existed still unserializes. */
    public ?int $dispatchedAt = null;

    public function __construct(public int $feedId)
    {
        $this->dispatchedAt = now()->getTimestamp();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [app(LimitFeedHost::class)];
    }

    public function uniqueId(): string
    {
        return (string) $this->feedId;
    }

    /**
     * Opens no transaction, because the importer's retries need to own theirs.
     *
     * @throws FeedImportException when a retry may succeed
     */
    public function handle(FeedSynchronizer $synchronizer): void
    {
        try {
            $this->sync($synchronizer);
        } catch (FeedImportException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Thrown on as a new exception: the original could hold SQL or feed text.
            $this->logFailure('Feed sync job failed.', $exception);

            throw new FeedImportException(
                FeedImportException::UNEXPECTED_MESSAGE,
                FeedImportException::UNEXPECTED_FAILURE,
            );
        }
    }

    /**
     * Records why the job was given up, which the synchronizer cannot do after a timeout or a crash.
     * A feed that no longer exists is left alone. It also logs an attempt that was stopped.
     */
    public function failed(?Throwable $exception): void
    {
        $message = match (true) {
            $exception instanceof FeedImportException => $exception->getMessage(),
            $exception instanceof MaxAttemptsExceededException => self::STOPPED_MESSAGE,
            default => FeedImportException::UNEXPECTED_MESSAGE,
        };

        try {
            $this->limitLockWait();

            Feed::query()->whereKey($this->feedId)->update(['last_error' => $message]);
        } catch (Throwable $failure) {
            $this->logFailure('Saving the feed error failed.', $failure);
        }

        // A timeout is one of these too. Any other failure was logged by the attempt itself.
        if ($exception instanceof MaxAttemptsExceededException) {
            SyncOutcome::Stopped->log($this->feedId, null);
        }
    }

    /**
     * @throws FeedImportException
     */
    private function sync(FeedSynchronizer $synchronizer): void
    {
        $startedAt = hrtime(true);

        try {
            $feed = Feed::query()->find($this->feedId);

            if ($feed === null) {
                return;
            }

            $this->limitLockWait();
        } catch (Throwable $exception) {
            // The synchronizer, which logs how an attempt ended, was not reached.
            SyncOutcome::Failed->log($this->feedId, $startedAt, FeedImportException::UNEXPECTED_MESSAGE);

            throw $exception;
        }

        try {
            $synchronizer->sync($feed);
        } catch (FeedImportException $exception) {
            // Removed, or given another link, while it was syncing: there is nothing to retry,
            // because the failure belongs to a link the feed no longer has.
            if ($exception->isDiscarded()) {
                return;
            }

            if ($exception->isRetryable()) {
                throw $exception;
            }

            $this->fail($exception);
        }
    }

    /**
     * MySQL waits 50 seconds for a locked row by default. SQLite has no such setting.
     */
    private function limitLockWait(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);
        }
    }

    /**
     * Never the message or the object: either can hold the URL or feed text. Never throws.
     */
    private function logFailure(string $message, Throwable $exception): void
    {
        try {
            Log::error($message, [
                'feed_id' => $this->feedId,
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
        } catch (Throwable) {
            // A log that cannot be written must not change what happens to the sync.
        }
    }
}

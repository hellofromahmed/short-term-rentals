<?php

namespace App\Jobs;

use App\Conflicts\ConflictEmailException;
use App\Conflicts\ConflictNotifier;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one property's conflict email on the queue. It carries only the property ID, so no address
 * is stored in Redis. What is to be sent is read when it runs, so a second run finds nothing.
 *
 * A property has at most one job waiting, retrying or running. A run that is given up holds the
 * property for an hour, so an address that is always refused is not tried all day, and is then made
 * good by `conflict:notify`.
 */
#[Queue('conflicts')]
#[Tries(3)]
#[Backoff([60, 300])]
#[Timeout(30)]
#[FailOnTimeout]
#[UniqueFor(900)]
class SendConflictEmail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Short enough that the three transaction attempts fit inside the timeout. */
    private const LOCK_WAIT_SECONDS = 3;

    public function __construct(public int $propertyId)
    {
        //
    }

    public function uniqueId(): string
    {
        return (string) $this->propertyId;
    }

    /**
     * @throws ConflictEmailException
     */
    public function handle(ConflictNotifier $notifier): void
    {
        try {
            $this->limitLockWait();

            $notifier->notify($this->propertyId);
        } catch (Throwable $exception) {
            $this->logFailure('Sending a conflict email failed.', $exception);

            throw new ConflictEmailException(ConflictEmailException::MESSAGE);
        }
    }

    /**
     * Runs once the job is given up, after its last attempt or a timeout.
     */
    public function failed(?Throwable $exception): void
    {
        try {
            $this->limitLockWait();

            app(ConflictNotifier::class)->holdHour($this->propertyId);
        } catch (Throwable $failure) {
            $this->logFailure('Holding conflict emails for an hour failed.', $failure);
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
     * Never the message or the object: an SMTP error often quotes the recipient.
     */
    private function logFailure(string $message, Throwable $exception): void
    {
        Log::error($message, [
            'property_id' => $this->propertyId,
            'exception' => $exception::class,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);
    }
}

<?php

namespace App\Jobs;

use App\Conflicts\ConflictDetector;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\DB;

/**
 * Detects the conflicts of one property on the queue. One run per property waits at a time, and an
 * import that commits while a run is in progress queues another.
 *
 * A run that is lost or given up is made good by the next successful sync of the property.
 */
#[Queue('conflicts')]
#[Tries(3)]
#[Backoff([10, 60])]
#[Timeout(50)]
#[FailOnTimeout]
#[UniqueFor(900)]
class DetectConflicts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Short enough that the detector's three transaction attempts fit inside the timeout. */
    private const LOCK_WAIT_SECONDS = 3;

    public function __construct(public int $propertyId)
    {
        //
    }

    public function uniqueId(): string
    {
        return (string) $this->propertyId;
    }

    public function handle(ConflictDetector $detector): void
    {
        // MySQL waits 50 seconds for a locked row by default. SQLite has no such setting.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);
        }

        $detector->detect($this->propertyId);
    }
}

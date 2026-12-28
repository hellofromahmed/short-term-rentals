<?php

namespace App\Console\Commands;

use App\Conflicts\ConflictNotifier;
use App\Jobs\SendConflictEmail;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Only asks the queue worker to send; it sends nothing itself. The scheduler runs it.
 */
#[Signature('conflict:notify')]
#[Description('Queue an email for each property with conflicts or paused checks its host should be told about')]
class ConflictNotify extends Command
{
    public function handle(ConflictNotifier $notifier): int
    {
        $propertyIds = $notifier->propertiesToNotify();

        foreach ($propertyIds as $propertyId) {
            SendConflictEmail::dispatch($propertyId);
        }

        $this->info("Properties to email: {$propertyIds->count()}.");

        return self::SUCCESS;
    }
}

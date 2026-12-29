<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsFeedInput;
use App\Models\Feed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Removes a feed for good. The database deletes its bookings, and their conflicts, with it. No
 * output holds the URL, and no message repeats the argument, which could be one typed by mistake.
 */
#[Signature('feed:remove
    {feed : The feed ID}
    {--force : Remove without asking}')]
#[Description('Remove a feed and its bookings')]
class FeedRemove extends Command
{
    use ReadsFeedInput;

    public function handle(): int
    {
        $id = $this->readId($this->argument('feed'));
        // The URL is not needed, so it is not loaded.
        $feed = $id === null ? null : Feed::query()->with('property:id,name')->find($id, ['id', 'property_id']);

        if ($feed === null) {
            $this->error('No feed has that ID.');

            return self::FAILURE;
        }

        $bookings = $feed->bookings()->count();
        $name = OutputFormatter::escape($feed->property->name);
        $this->line("Feed {$feed->id} ({$name}): {$bookings} ".Str::plural('booking', $bookings).'.');

        // Without a person to answer, the question takes its default: no.
        if (! $this->option('force') && ! $this->confirm('Remove the feed and its bookings?', false)) {
            $this->line('Nothing was removed.');

            return self::FAILURE;
        }

        try {
            // One delete is atomic already. The transaction is there to retry it after a deadlock.
            DB::transaction(fn () => $feed->delete(), attempts: 3);
        } catch (Throwable $exception) {
            // Never the message or the object: a database error repeats the statement and its values.
            Log::error('Removing a feed failed.', [
                'feed_id' => $feed->id,
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
            $this->error('The feed could not be removed because of an unexpected error. Check it with feed:list.');

            return self::FAILURE;
        }

        $this->info("Feed {$feed->id} removed.");

        return self::SUCCESS;
    }
}

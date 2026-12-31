<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsFeedInput;
use App\Ical\FeedImportException;
use App\Ical\FeedSyncDispatcher;
use App\Ical\FeedSynchronizer;
use App\Ical\ImportResult;
use App\Jobs\SyncFeed;
use App\Models\Feed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Downloads and imports feeds one at a time, or with `--queue` hands them to the queue worker. No
 * output holds a URL, a host or a UID, and no message repeats the argument, which could be a URL
 * typed by mistake.
 */
#[Signature('feed:sync
    {feed? : The feed ID; all feeds when omitted}
    {--queue : Ask the queue worker to sync, instead of syncing now}')]
#[Description('Download and import one feed, or all of them')]
class FeedSync extends Command
{
    use ReadsFeedInput;

    public function handle(FeedSynchronizer $synchronizer, FeedSyncDispatcher $dispatcher): int
    {
        $argument = $this->argument('feed');

        // No argument means all feeds, which is not the same as a bad ID.
        if ($argument !== null) {
            $id = $this->readId($argument);
            $feed = $id === null ? null : Feed::find($id);

            if ($feed === null) {
                $this->error('No feed has that ID.');

                return self::FAILURE;
            }

            if ($this->option('queue')) {
                // The job is unique per feed, so a request for a feed already waiting adds nothing.
                SyncFeed::dispatch($feed->id);

                return $this->reportRequested(1);
            }

            return $this->sync($synchronizer, $feed) ? self::SUCCESS : self::FAILURE;
        }

        if ($this->option('queue')) {
            return $this->reportRequested($dispatcher->dispatch(Feed::query()->lazyById()));
        }

        $synced = $failed = 0;

        foreach (Feed::query()->with('property')->lazyById() as $feed) {
            $this->sync($synchronizer, $feed) ? $synced++ : $failed++;
        }

        if ($synced + $failed === 0) {
            $this->line('There are no feeds yet.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function reportRequested(int $requested): int
    {
        $this->line($requested === 0
            ? 'There are no feeds yet.'
            : "Sync requested for {$requested} ".Str::plural('feed', $requested).'.');

        return self::SUCCESS;
    }

    private function sync(FeedSynchronizer $synchronizer, Feed $feed): bool
    {
        // The property may have been removed since the feed was read.
        $name = $feed->property?->name;
        $label = "Feed {$feed->id}".($name === null ? '' : ' ('.OutputFormatter::escape($name).')');

        try {
            $result = $synchronizer->sync($feed);
        } catch (FeedImportException $exception) {
            $this->error("{$label}: {$exception->getMessage()}");

            return false;
        }

        $this->printResult($label, $feed, $result);

        return true;
    }

    private function printResult(string $label, Feed $feed, ImportResult $result): void
    {
        $this->line(sprintf(
            '%s: %d created, %d updated, %d cancelled, %d reactivated, %d events skipped.',
            $label,
            $result->created,
            $result->updated,
            $result->cancelled,
            $result->reactivated,
            $result->skipped,
        ));

        // The importer wrote its notes on its own instance of the feed. The feed may be gone by now.
        $notes = Feed::query()->whereKey($feed->getKey())->value('last_error');

        if ($notes !== null) {
            $this->line($notes);
        }
    }
}

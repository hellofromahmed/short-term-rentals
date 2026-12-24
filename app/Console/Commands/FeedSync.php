<?php

namespace App\Console\Commands;

use App\Ical\FeedImportException;
use App\Ical\FeedSynchronizer;
use App\Ical\ImportResult;
use App\Models\Feed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Downloads and imports feeds one at a time. No output holds a URL, a host or a UID, and no
 * message repeats the argument, which could be a URL typed by mistake.
 */
#[Signature('feed:sync {feed? : The feed ID; all feeds when omitted}')]
#[Description('Download and import one feed, or all of them')]
class FeedSync extends Command
{
    public function handle(FeedSynchronizer $synchronizer): int
    {
        $id = $this->argument('feed');

        if ($id !== null) {
            $feed = ctype_digit($id) ? Feed::find($id) : null;

            if ($feed === null) {
                $this->error('No feed has that ID.');

                return self::FAILURE;
            }

            return $this->sync($synchronizer, $feed) ? self::SUCCESS : self::FAILURE;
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

    private function sync(FeedSynchronizer $synchronizer, Feed $feed): bool
    {
        $label = "Feed {$feed->id} (".OutputFormatter::escape($feed->property->name).')';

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

        // The importer wrote its notes on its own instance of the feed.
        $notes = $feed->refresh()->last_error;

        if ($notes !== null) {
            $this->line($notes);
        }
    }
}

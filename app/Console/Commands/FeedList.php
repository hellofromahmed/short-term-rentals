<?php

namespace App\Console\Commands;

use App\Models\Feed;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * The feed URL is a secret, so neither it nor its hash is even loaded.
 *
 * `extra` catches arguments typed by mistake. Without it, Symfony's error repeats the first one,
 * which could be a URL, on screen and in the log. Commands with arguments of their own do not.
 */
#[Signature('feed:list {extra?* : Not used}')]
#[Description('List the feeds with their sync status')]
class FeedList extends Command
{
    public function handle(): int
    {
        if ($this->argument('extra') !== []) {
            $this->error('feed:list takes no arguments.');

            return self::FAILURE;
        }

        $feeds = Feed::query()
            ->with('property:id,name,timezone')
            ->orderBy('id')
            ->get(['id', 'property_id', 'last_synced_at', 'last_error']);

        if ($feeds->isEmpty()) {
            $this->line('There are no feeds yet.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Property', 'Last synced (UTC)', 'Active bookings', 'Last error'],
            $feeds->map(fn (Feed $feed): array => [
                $feed->id,
                OutputFormatter::escape($feed->property->name),
                $feed->last_synced_at?->toDateTimeString() ?? 'never',
                $this->activeBookings($feed),
                $feed->last_error,
            ]),
        );

        return self::SUCCESS;
    }

    /**
     * Not cancelled and ending after today, as conflict detection counts them. `ends_on` is the
     * checkout day, and "today" depends on the property timezone.
     */
    private function activeBookings(Feed $feed): int
    {
        $today = CarbonImmutable::now($feed->property->timezone)->toDateString();

        return $feed->bookings()
            ->whereNull('cancelled_at')
            ->where('ends_on', '>', $today)
            ->count();
    }
}

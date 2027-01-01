<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsFeedInput;
use App\Ical\FeedFetcher;
use App\Ical\FeedLinkReplacer;
use App\Models\Feed;
use App\Rules\FeedLinkRules;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gives a feed a new link and keeps its ID and bookings. The next sync of the new link decides what
 * happens to them. As in `feed:add`, the URL is only read from the hidden prompt or stdin.
 */
#[Signature('feed:update {feed : The feed ID}')]
#[Description('Replace the link of a feed; the URL is asked for')]
class FeedUpdate extends Command
{
    use ReadsFeedInput;

    public function handle(FeedFetcher $fetcher, FeedLinkReplacer $replacer): int
    {
        $id = $this->readId($this->argument('feed'));

        // Checked before the prompt, so that nobody pastes a link for a feed that does not exist.
        if ($id === null || Feed::query()->find($id) === null) {
            return $this->unknownFeed();
        }

        try {
            return $this->updateFeed($id, $fetcher, $replacer);
        } catch (UniqueConstraintViolationException) {
            // The unique index decides, because checking first and saving after could race.
            $this->error(FeedLinkRules::DUPLICATE);
        } catch (Throwable $exception) {
            // Never the message or the object: either can hold the URL.
            Log::error('Updating a feed failed.', [
                'feed_id' => $id,
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
            $this->error('The feed could not be updated because of an unexpected error.');
        }

        return self::FAILURE;
    }

    private function updateFeed(int $id, FeedFetcher $fetcher, FeedLinkReplacer $replacer): int
    {
        $url = $this->askForFeedUrl($fetcher);

        if ($url === null) {
            return self::FAILURE;
        }

        if (! $replacer->replace($id, $url)) {
            return $this->unknownFeed();
        }

        $this->info("Feed {$id} updated.");
        $this->line("To import from the new link now, run: feed:sync {$id}");

        return self::SUCCESS;
    }

    private function unknownFeed(): int
    {
        $this->error('No feed has that ID.');

        return self::FAILURE;
    }
}

<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsFeedInput;
use App\Ical\FeedFetcher;
use App\Models\Property;
use App\Rules\FeedLinkRules;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * The feed URL is a secret, so it is only read from the hidden prompt or stdin, never from an
 * argument, and no message or log entry repeats any input.
 */
#[Signature('feed:add {property : The property ID}')]
#[Description('Add a calendar feed to a property; the URL is asked for')]
class FeedAdd extends Command
{
    use ReadsFeedInput;

    public function handle(FeedFetcher $fetcher): int
    {
        $id = $this->readId($this->argument('property'));
        $property = $id === null ? null : Property::find($id);

        if ($property === null) {
            $this->error('No property has that ID.');
            $this->listProperties();

            return self::FAILURE;
        }

        try {
            return $this->addFeed($property, $fetcher);
        } catch (UniqueConstraintViolationException) {
            $this->error(FeedLinkRules::DUPLICATE);
        } catch (Throwable $exception) {
            // Never the message or the object: either can hold the URL.
            Log::error('Adding a feed failed.', [
                'property_id' => $property->id,
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
            $this->error('The feed could not be added because of an unexpected error.');
        }

        return self::FAILURE;
    }

    private function addFeed(Property $property, FeedFetcher $fetcher): int
    {
        $url = $this->askForFeedUrl($fetcher);

        if ($url === null) {
            return self::FAILURE;
        }

        // Through the model, so the URL is encrypted. The unique index rejects a duplicate.
        $feed = $property->feeds()->create(['url' => $url]);

        $this->info("Feed {$feed->id} added.");

        return self::SUCCESS;
    }

    private function listProperties(): void
    {
        $properties = Property::query()->orderBy('id')->get(['id', 'name']);

        if ($properties->isEmpty()) {
            $this->line('There are no properties yet. Add one with property:add.');

            return;
        }

        $this->line('Properties:');

        foreach ($properties as $property) {
            $this->line("  {$property->id}  ".OutputFormatter::escape($property->name));
        }
    }
}

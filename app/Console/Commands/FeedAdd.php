<?php

namespace App\Console\Commands;

use App\Ical\FeedFetcher;
use App\Models\Property;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Exception\MissingInputException;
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
    public function handle(FeedFetcher $fetcher): int
    {
        $id = $this->argument('property');
        $property = ctype_digit((string) $id) ? Property::find($id) : null;

        if ($property === null) {
            $this->error('No property has that ID.');
            $this->listProperties();

            return self::FAILURE;
        }

        try {
            return $this->addFeed($property, $fetcher);
        } catch (UniqueConstraintViolationException) {
            $this->error('This property already has that feed.');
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
        try {
            $url = trim((string) $this->secret('Feed URL', false));
        } catch (MissingInputException) {
            $url = '';
        }

        $validator = Validator::make(
            ['url' => $url],
            ['url' => ['required', 'string', 'url:http,https', 'max:2048']],
            [
                'url.required' => 'No feed URL given.',
                'url.url' => 'The feed URL must be an http:// or https:// URL.',
                'url.max' => 'The feed URL must be at most 2048 characters.',
            ],
        );

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        // A link that could never sync is not stored.
        if (! $fetcher->allows($url)) {
            $this->error(FeedFetcher::NOT_ALLOWED);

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

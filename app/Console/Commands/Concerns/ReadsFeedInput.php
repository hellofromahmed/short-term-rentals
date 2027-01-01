<?php

namespace App\Console\Commands\Concerns;

use App\Ical\FeedFetcher;
use App\Rules\FeedLinkRules;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Exception\MissingInputException;

/**
 * The input rules the commands share. No message repeats any input, because it can be a feed URL,
 * which is a secret.
 */
trait ReadsFeedInput
{
    /**
     * An ID argument as a number, or null when it is not one. `Artisan::call()` passes integers,
     * which `ctype_digit()` would read as character codes, hence the cast.
     */
    private function readId(mixed $argument): ?int
    {
        return ctype_digit((string) $argument) ? (int) $argument : null;
    }

    /**
     * Asks for a feed URL at a hidden prompt, or reads it from stdin. Returns null after printing
     * why the URL cannot be used.
     */
    private function askForFeedUrl(FeedFetcher $fetcher): ?string
    {
        try {
            $url = trim((string) $this->secret('Feed URL', false));
        } catch (MissingInputException) {
            $url = '';
        }

        $validator = Validator::make(['url' => $url], ['url' => FeedLinkRules::rules()], FeedLinkRules::messages());

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return null;
        }

        // A link that could never sync is not stored.
        if (! $fetcher->allows($url)) {
            $this->error(FeedFetcher::NOT_ALLOWED);

            return null;
        }

        return $url;
    }
}

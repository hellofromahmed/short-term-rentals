<?php

namespace App\Http\Requests;

use App\Ical\FeedFetcher;
use App\Models\Feed;
use App\Models\Property;
use App\Rules\FeedLinkRules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The link of a new feed, or the new link of an existing one. It is a secret, so no message repeats
 * it, and it is only read from the body: a query string ends up in access logs.
 */
class FeedLinkRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(FeedFetcher $fetcher): array
    {
        return [
            'url' => [
                ...FeedLinkRules::rules(),
                function (string $attribute, #[\SensitiveParameter] mixed $value, Closure $fail): void {
                    if ($this->isDuplicate($value)) {
                        $fail(FeedLinkRules::DUPLICATE);
                    }
                },
                // A link that could never sync is not stored.
                function (string $attribute, #[\SensitiveParameter] mixed $value, Closure $fail) use ($fetcher): void {
                    if (! $fetcher->allows($value)) {
                        $fail(FeedFetcher::NOT_ALLOWED);
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return FeedLinkRules::messages();
    }

    /**
     * Whether another feed of the same property has this link.
     */
    private function isDuplicate(#[\SensitiveParameter] string $url): bool
    {
        $property = $this->route('property');
        $feed = $this->route('feed');

        return Feed::query()
            ->where('property_id', $property instanceof Property ? $property->id : $feed->property_id)
            ->where('url_hash', Feed::hashUrl($url))
            ->when($feed instanceof Feed, fn ($query) => $query->whereKeyNot($feed->id))
            ->exists();
    }
}

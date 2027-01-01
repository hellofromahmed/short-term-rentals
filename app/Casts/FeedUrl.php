<?php

namespace App\Casts;

use App\Models\Feed;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;

/**
 * Encrypts a feed URL and keeps `url_hash` in step with it.
 *
 * Exception messages are fixed strings, because the URL is a secret.
 *
 * @implements CastsAttributes<string, string>
 */
class FeedUrl implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Crypt::decryptString($value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{url: string, url_hash: string}
     */
    public function set(Model $model, string $key, #[\SensitiveParameter] mixed $value, array $attributes): array
    {
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('A feed URL must be a non-blank string.');
        }

        $url = trim($value);

        return [
            'url' => Crypt::encryptString($url),
            'url_hash' => Feed::hashUrl($url),
        ];
    }
}

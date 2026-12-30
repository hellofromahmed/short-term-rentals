<?php

namespace App\Rules;

/**
 * The rules for the text of a feed link. No message repeats the link, because it is a secret.
 * Whether the app may fetch it is `FeedFetcher::allows()`, to be asked after these pass.
 */
class FeedLinkRules
{
    public const DUPLICATE = 'This property already has that feed.';

    /**
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['bail', 'required', 'string', 'max:2048', 'url:http,https'];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'url.required' => 'No feed URL given.',
            'url.url' => 'The feed URL must be an http:// or https:// URL.',
            'url.max' => 'The feed URL must be at most 2048 characters.',
        ];
    }
}

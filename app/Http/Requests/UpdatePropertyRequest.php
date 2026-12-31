<?php

namespace App\Http\Requests;

use Illuminate\Support\Arr;

/**
 * The rules of a new property, each applied only to a field that was sent.
 */
class UpdatePropertyRequest extends StorePropertyRequest
{
    private const UNREADABLE = 'Send name, timezone or email in a JSON or urlencoded body.';

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return array_map(fn (array $rules): array => ['sometimes', ...$rules], parent::rules());
    }

    /**
     * A change that could not be read must not look like a saved one.
     */
    protected function bodyError(): ?string
    {
        if ($this->isMultipart() || ! Arr::hasAny($this->validationData(), array_keys($this->rules()))) {
            return self::UNREADABLE;
        }

        return null;
    }
}

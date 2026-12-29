<?php

namespace App\Http\Requests;

/**
 * The rules of a new property, each applied only to a field that was sent.
 */
class UpdatePropertyRequest extends StorePropertyRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return array_map(fn (array $rules): array => ['sometimes', ...$rules], parent::rules());
    }
}

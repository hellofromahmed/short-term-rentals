<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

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
     * A change that could not be read must not look like a saved one. PHP applies a multipart body
     * that was cut off as if it were complete, so none is accepted here.
     *
     * @return list<Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $isMultipart = str_starts_with(strtolower((string) $this->header('Content-Type')), 'multipart/');

                if ($isMultipart || ! Arr::hasAny($this->validationData(), array_keys($this->rules()))) {
                    $validator->errors()->add('body', self::UNREADABLE);
                }
            },
        ];
    }
}

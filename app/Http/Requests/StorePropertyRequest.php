<?php

namespace App\Http\Requests;

use App\Rules\HostEmailRules;
use App\Rules\PropertyNameRules;
use Illuminate\Foundation\Http\FormRequest;

class StorePropertyRequest extends FormRequest
{
    use ReadsBodyOnly;

    /**
     * The address may be left out, but not sent as null or empty.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => PropertyNameRules::rules(),
            'timezone' => ['required', 'string', 'timezone:all'],
            'email' => ['sometimes', ...HostEmailRules::rules()],
        ];
    }
}

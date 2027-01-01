<?php

namespace App\Rules;

/**
 * The rules for a host's address. Laravel's messages name the field, never the value.
 */
class HostEmailRules
{
    /**
     * `required` matters: without it an empty string skips the other rules.
     *
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['required', 'string', 'email:rfc,filter', 'max:254'];
    }
}

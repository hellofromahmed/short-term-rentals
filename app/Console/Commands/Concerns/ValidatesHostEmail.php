<?php

namespace App\Console\Commands\Concerns;

/**
 * The rules for a host's address. Laravel's messages name the field, never the value.
 */
trait ValidatesHostEmail
{
    /**
     * `required` matters: without it an empty string skips the other rules.
     *
     * @return list<string>
     */
    private function emailRules(): array
    {
        return ['required', 'string', 'email:rfc,filter', 'max:254'];
    }
}

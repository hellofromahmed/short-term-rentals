<?php

namespace App\Rules;

/**
 * The rules for a property name, which ends up on terminals and in emails.
 */
class PropertyNameRules
{
    /**
     * No control characters. `regex` rather than `not_regex`, so that text that is not valid UTF-8,
     * which no pattern can read, is refused too.
     *
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['required', 'string', 'max:255', 'regex:/\A\P{Cc}*\z/u'];
    }
}

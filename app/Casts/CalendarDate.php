<?php

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A day without a time or timezone, stored and serialised as `Y-m-d`.
 *
 * A date object keeps its own calendar date: it is never converted to another timezone.
 *
 * @implements CastsAttributes<CarbonImmutable, DateTimeInterface|string>
 */
class CalendarDate implements CastsAttributes, SerializesCastableAttributes
{
    public bool $withoutObjectCaching = true;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (
            is_string($value)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
            return $value;
        }

        throw new InvalidArgumentException("The {$key} attribute must be a date object or a real Y-m-d date.");
    }

    /**
     * Returns the stored value: Eloquent has already turned `$value` into a date-time string.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $attributes[$key] ?? null;
    }
}

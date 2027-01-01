<?php

namespace App\Models;

use App\Casts\CalendarDate;
use Database\Factories\BookingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * `ends_on` is exclusive: it is the checkout day, so another booking may start on it.
 * Query builder calls bypass the casts: pass `uid` as a string and dates via `toDateString()`.
 */
#[Fillable(['uid', 'starts_on', 'ends_on', 'cancelled_at'])]
#[Hidden(['uid'])]
class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Feed, $this>
     */
    public function feed(): BelongsTo
    {
        return $this->belongsTo(Feed::class);
    }

    /**
     * Not cancelled and ending after `$today`, the date in the property's timezone as `Y-m-d`.
     *
     * @param  Builder<Booking>  $query
     */
    #[Scope]
    protected function upcoming(Builder $query, string $today): void
    {
        $query->whereNull($query->qualifyColumn('cancelled_at'))
            ->where($query->qualifyColumn('ends_on'), '>', $today);
    }

    /**
     * Store the UID as a string. A `string` cast would only convert it when read.
     *
     * @return Attribute<string, string|int>
     */
    protected function uid(): Attribute
    {
        return Attribute::set(fn (string|int|null $value): ?string => $value === null ? null : (string) $value);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => CalendarDate::class,
            'ends_on' => CalendarDate::class,
            'cancelled_at' => 'datetime',
        ];
    }
}

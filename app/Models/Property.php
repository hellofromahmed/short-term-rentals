<?php

namespace App\Models;

use Database\Factories\PropertyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

#[Fillable(['name', 'timezone', 'email'])]
#[Hidden(['email'])]
class Property extends Model
{
    /** @use HasFactory<PropertyFactory> */
    use HasFactory;

    /**
     * @return HasMany<Feed, $this>
     */
    public function feeds(): HasMany
    {
        return $this->hasMany(Feed::class);
    }

    /**
     * @return HasManyThrough<Booking, Feed, $this>
     */
    public function bookings(): HasManyThrough
    {
        return $this->hasManyThrough(Booking::class, Feed::class);
    }

    /**
     * The app sets these, so they are not fillable.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'conflicts_emailed_at' => 'datetime',
            'checks_paused_at' => 'datetime',
            'checks_paused_notified_at' => 'datetime',
        ];
    }
}

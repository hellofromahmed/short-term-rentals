<?php

namespace App\Models;

use App\Casts\FeedUrl;
use Database\Factories\FeedFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * Write feeds only through this model, so `url` stays encrypted and `url_hash` matches it.
 * `last_error` holds messages defined by the app, never text that could contain the URL.
 */
#[Fillable(['url', 'last_synced_at', 'last_error', 'etag'])]
#[Hidden(['url', 'url_hash'])]
class Feed extends Model
{
    /** @use HasFactory<FeedFactory> */
    use HasFactory;

    /**
     * The value of `url_hash` for a URL. Use it to look a feed up by URL.
     */
    public static function hashUrl(#[\SensitiveParameter] string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            throw new InvalidArgumentException('A feed URL must be a non-blank string.');
        }

        return hash('sha256', $url);
    }

    /**
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'url' => FeedUrl::class,
            'last_synced_at' => 'datetime',
        ];
    }
}

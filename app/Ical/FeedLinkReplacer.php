<?php

namespace App\Ical;

use App\Models\Feed;
use Illuminate\Support\Facades\DB;

/**
 * Gives a feed a new link and keeps its ID and bookings.
 */
class FeedLinkReplacer
{
    /**
     * The feed is loaded again under a row lock, because the caller's copy may be minutes old.
     * Eloquent only writes attributes that differ from what it loaded, so an old copy would not
     * clear an error that a sync wrote in the meantime. The lock is the one an import takes.
     *
     * @return bool false when the feed was removed in the meantime
     */
    public function replace(int $feedId, #[\SensitiveParameter] string $url): bool
    {
        return DB::transaction(function () use ($feedId, $url): bool {
            $feed = Feed::query()->lockForUpdate()->find($feedId);

            if ($feed === null) {
                return false;
            }

            // The status belonged to the old link.
            $feed->update(['url' => $url, 'last_synced_at' => null, 'last_error' => null, 'etag' => null]);

            return true;
        }, attempts: 3);
    }
}

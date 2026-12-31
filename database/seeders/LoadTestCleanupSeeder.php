<?php

namespace Database\Seeders;

use App\Models\Feed;
use App\Models\Property;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Database\Seeder;
use RuntimeException;
use Throwable;

/**
 * Removes what LoadTestSeeder added, with the bookings. A property is deleted only when its name has
 * the load test prefix and every feed of it is on a fake host, so nothing else can go.
 */
class LoadTestCleanupSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The load test data is for the local environment only.');
        }

        Property::query()
            ->where('name', 'like', LoadTestSeeder::NAME_PREFIX.'%')
            ->with('feeds')
            ->chunkById(100, function ($properties): void {
                foreach ($properties as $property) {
                    $feeds = $property->feeds;

                    if ($feeds->isNotEmpty() && $feeds->every($this->isFake(...))) {
                        $property->delete();
                    }
                }
            });
    }

    /**
     * A link that cannot be read is not known to be fake.
     */
    private function isFake(Feed $feed): bool
    {
        try {
            return str_ends_with((new Uri($feed->url))->getHost(), LoadTestSeeder::HOST_SUFFIX);
        } catch (Throwable) {
            return false;
        }
    }
}

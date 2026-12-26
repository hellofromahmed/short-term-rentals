<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Tests\TestCase;

class FeedListTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://calendar.example.test/url-marker.ics?s=1';

    private const HEADERS = ['ID', 'Property', 'Last synced (UTC)', 'Active bookings', 'Last error'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 12:00:00');
    }

    public function test_lists_each_feed_with_its_sync_status_and_active_bookings(): void
    {
        $never = $this->feed('Beach <info>flat</info>');
        $failing = $this->feed('City loft');
        $failing->update([
            'last_synced_at' => '2027-01-09 08:30:00',
            'last_error' => 'The feed server answered with HTTP status 500.',
        ]);
        $this->booking($never, '2027-02-01', '2027-02-03', cancelled: true);
        $this->booking($never, '2027-01-01', '2027-01-05');
        // Checks out today, so it is over.
        $this->booking($never, '2027-01-08', '2027-01-10');
        $this->booking($never, '2027-01-09', '2027-01-11');
        $this->booking($never, '2027-03-01', '2027-03-04');

        $this->artisan('feed:list')
            ->expectsTable(self::HEADERS, [
                [$never->id, OutputFormatter::escape('Beach <info>flat</info>'), 'never', 2, ''],
                [$failing->id, 'City loft', '2027-01-09 08:30:00', 0, 'The feed server answered with HTTP status 500.'],
            ])
            ->assertSuccessful();
    }

    public function test_counts_active_bookings_by_the_date_in_each_property_timezone(): void
    {
        // Already the 11th in Auckland, still the 10th in Honolulu.
        $ahead = $this->feed('Ahead', 'Pacific/Auckland');
        $behind = $this->feed('Behind', 'Pacific/Honolulu');
        $this->booking($ahead, '2027-01-09', '2027-01-11');
        $this->booking($behind, '2027-01-09', '2027-01-11');

        $this->artisan('feed:list')
            ->expectsTable(self::HEADERS, [
                [$ahead->id, 'Ahead', 'never', 0, ''],
                [$behind->id, 'Behind', 'never', 1, ''],
            ])
            ->assertSuccessful();
    }

    public function test_shows_neither_the_url_nor_its_host_or_hash(): void
    {
        $this->feed('Beach flat');

        $this->assertSame(0, Artisan::call('feed:list'));

        $output = Artisan::output();
        $this->assertStringContainsString('Beach flat', $output);
        $this->assertStringNotContainsString('url-marker', $output);
        $this->assertStringNotContainsString('calendar.example.test', $output);
        $this->assertStringNotContainsString(Feed::hashUrl(self::URL), $output);
    }

    public function test_loads_neither_the_url_nor_its_hash(): void
    {
        $this->feed('Beach flat');
        $loaded = [];
        Feed::retrieved(function (Feed $feed) use (&$loaded): void {
            $loaded[] = array_keys($feed->getAttributes());
        });

        $this->artisan('feed:list')->assertSuccessful();

        $this->assertCount(1, $loaded);
        $this->assertSame([], array_intersect(['url', 'url_hash'], $loaded[0]));
    }

    public function test_says_when_there_are_no_feeds(): void
    {
        $this->artisan('feed:list')
            ->expectsOutput('There are no feeds yet.')
            ->assertSuccessful();
    }

    private function feed(string $name, string $timezone = 'Europe/Athens'): Feed
    {
        return Feed::factory()
            ->for(Property::factory()->state(['name' => $name, 'timezone' => $timezone]))
            ->create(['url' => self::URL]);
    }

    private function booking(Feed $feed, string $startsOn, string $endsOn, bool $cancelled = false): void
    {
        Booking::factory()->for($feed)->create([
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'cancelled_at' => $cancelled ? now() : null,
        ]);
    }
}

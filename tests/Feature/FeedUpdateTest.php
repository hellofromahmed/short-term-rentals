<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeedUpdateTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_URL = 'https://calendar.example.test/old-marker.ics?s=1';

    private const NEW_URL = 'https://calendar.example.test/new-marker.ics?s=2';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_replaces_the_url_and_clears_the_sync_status_but_keeps_the_feed_and_bookings(): void
    {
        $feed = $this->feed();
        $feed->update([
            'last_synced_at' => '2027-01-01 08:00:00',
            'last_error' => 'The feed server answered with HTTP status 404.',
            'etag' => '"abc"',
        ]);
        Booking::factory()->for($feed)->create();
        $bookings = DB::table('bookings')->get()->all();

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', '  '.self::NEW_URL.' ')
            ->expectsOutput("Feed {$feed->id} updated.")
            ->expectsOutput("To import from the new link now, run: feed:sync {$feed->id}")
            ->doesntExpectOutputToContain('marker')
            ->assertSuccessful();

        $row = DB::table('feeds')->sole();
        $this->assertSame($feed->id, $row->id);
        $this->assertStringNotContainsString('marker', $row->url);
        $this->assertSame(Feed::hashUrl(self::NEW_URL), $row->url_hash);
        $this->assertSame(self::NEW_URL, Feed::sole()->url);
        $this->assertNull($row->last_synced_at);
        $this->assertNull($row->last_error);
        $this->assertNull($row->etag);
        $this->assertEquals($bookings, DB::table('bookings')->get()->all());
    }

    public function test_accepts_an_integer_id(): void
    {
        // Tests hide PHP deprecations by default; this one must see them.
        $this->withoutDeprecationHandling();
        $feed = $this->feed();
        $this->assertSame(1, $feed->id);

        $this->artisan('feed:update', ['feed' => 1])
            ->expectsQuestion('Feed URL', self::NEW_URL)
            ->assertSuccessful();

        $this->assertSame(self::NEW_URL, $feed->fresh()->url);
    }

    public function test_clears_an_error_written_while_the_prompt_was_open(): void
    {
        $feed = $this->feed();
        $this->whenTheFeedIsFirstLoaded(
            fn () => DB::table('feeds')->update(['last_error' => 'Written meanwhile.']),
        );

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', self::NEW_URL)
            ->assertSuccessful();

        $this->assertNull(DB::table('feeds')->value('last_error'));
    }

    public function test_fails_when_the_feed_was_removed_while_the_prompt_was_open(): void
    {
        $feed = $this->feed();
        $this->whenTheFeedIsFirstLoaded(fn () => DB::table('feeds')->delete());

        $this->artisan('feed:update', ['feed' => (string) $feed->id])
            ->expectsQuestion('Feed URL', self::NEW_URL)
            ->expectsOutput('No feed has that ID.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('feeds', 0);
    }

    /**
     * A test cannot type slowly, but it can change the row just after the command first loads it,
     * which is before the prompt.
     */
    private function whenTheFeedIsFirstLoaded(callable $change): void
    {
        $done = false;

        Feed::retrieved(function () use ($change, &$done): void {
            if (! $done) {
                $done = true;
                $change();
            }
        });
    }

    private function feed(string $url = self::OLD_URL): Feed
    {
        return Feed::factory()
            ->for(Property::factory()->state(['name' => 'Beach flat', 'timezone' => 'Europe/Athens']))
            ->create(['url' => $url]);
    }
}

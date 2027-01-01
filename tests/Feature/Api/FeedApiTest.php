<?php

namespace Tests\Feature\Api;

use App\Ical\FeedImportException;
use App\Ical\FeedSynchronizer;
use App\Ical\HostResolver;
use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class FeedApiTest extends ApiTestCase
{
    private const FIELDS = ['id', 'property_id', 'last_synced_at', 'last_error', 'created_at', 'updated_at'];

    public function test_creates_a_feed_with_an_encrypted_link(): void
    {
        $property = Property::factory()->create();
        $other = Property::factory()->create();

        $response = $this->postJson("api/properties/{$property->id}/feeds", [
            'url' => self::URL,
            'id' => 500,
            'property_id' => $other->id,
            'url_hash' => 'forged',
            'last_synced_at' => '2026-01-01 00:00:00',
            'last_error' => 'forged',
            'etag' => 'forged',
        ])->assertCreated()->assertJsonPath('data.property_id', $property->id);

        $this->assertSame(self::FIELDS, array_keys($response->json('data')));
        $this->assertHoldsNoLink($response);
        $row = DB::table('feeds')->sole();
        $this->assertStringNotContainsString('url-marker', $row->url);
        $this->assertSame(Feed::hashUrl(self::URL), $row->url_hash);
        $this->assertSame($property->id, $row->property_id);
        $this->assertNotSame(500, $row->id);
        $this->assertNull($row->last_synced_at);
        $this->assertNull($row->last_error);
        $this->assertNull($row->etag);
        $this->assertSame(self::URL, Feed::sole()->url);
        $this->assertSame([], app(HostResolver::class)->asked);
    }

    public function test_replaces_a_link_and_clears_the_old_status(): void
    {
        $feed = $this->syncedFeed();
        $booking = Booking::factory()->for($feed)->create();
        $new = 'https://calendar.example.test/url-marker-new.ics';

        $response = $this->patchJson("api/feeds/{$feed->id}", ['url' => $new, 'property_id' => 999])
            ->assertOk()
            ->assertJsonPath('data.id', $feed->id)
            ->assertJsonPath('data.last_synced_at', null)
            ->assertJsonPath('data.last_error', null);

        $this->assertHoldsNoLink($response);
        $row = DB::table('feeds')->sole();
        $this->assertStringNotContainsString('url-marker', $row->url);
        $this->assertSame(Feed::hashUrl($new), $row->url_hash);
        $this->assertSame($feed->property_id, $row->property_id);
        $this->assertNull($row->etag);
        $this->assertModelExists($booking);
    }

    public function test_the_feeds_own_link_is_not_a_duplicate(): void
    {
        $feed = Feed::factory()->create(['url' => self::URL]);

        $this->patchJson("api/feeds/{$feed->id}", ['url' => self::URL])->assertOk();
    }

    public function test_another_property_may_have_the_same_link(): void
    {
        Feed::factory()->create(['url' => self::URL]);
        $other = Property::factory()->create();

        $this->postJson("api/properties/{$other->id}/feeds", ['url' => self::URL])->assertCreated();
    }

    public function test_a_duplicate_is_refused_and_logs_nothing(): void
    {
        $feed = Feed::factory()->create(['url' => self::URL]);
        $second = Feed::factory()->create(['property_id' => $feed->property_id]);
        $before = DB::table('feeds')->orderBy('id')->get()->toArray();

        $responses = [
            $this->postJson("api/properties/{$feed->property_id}/feeds", ['url' => '  '.self::URL.' ']),
            $this->patchJson("api/feeds/{$second->id}", ['url' => self::URL]),
        ];

        foreach ($responses as $response) {
            $response->assertUnprocessable()
                ->assertJsonPath('errors.url', ['This property already has that feed.']);
            $this->assertHoldsNoLink($response);
        }

        $this->assertEquals($before, DB::table('feeds')->orderBy('id')->get()->toArray());
        $this->assertSame([], $this->logged);
    }

    public function test_a_duplicate_added_after_the_check_is_refused_the_same_way(): void
    {
        $property = Property::factory()->create();
        Feed::creating(function () use ($property): void {
            DB::table('feeds')->insert([
                'property_id' => $property->id,
                'url' => 'x',
                'url_hash' => Feed::hashUrl(self::URL),
            ]);
        });

        $response = $this->postJson("api/properties/{$property->id}/feeds", ['url' => self::URL])
            ->assertUnprocessable()
            ->assertJsonPath('errors.url', ['This property already has that feed.']);

        $this->assertHoldsNoLink($response);
        $this->assertSame([], $this->logged);
    }

    #[DataProvider('unusableLinks')]
    public function test_an_unusable_link_is_refused_and_changes_nothing(mixed $url, string $message): void
    {
        $feed = $this->syncedFeed();
        $before = (array) DB::table('feeds')->sole();

        $responses = [
            $this->postJson("api/properties/{$feed->property_id}/feeds", ['url' => $url]),
            $this->patchJson("api/feeds/{$feed->id}", ['url' => $url]),
        ];

        foreach ($responses as $response) {
            $response->assertUnprocessable()->assertJsonPath('errors.url', [$message]);
            $this->assertHoldsNoLink($response);
        }

        $this->assertSame($before, (array) DB::table('feeds')->sole());
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function unusableLinks(): array
    {
        $missing = 'No feed URL given.';
        $scheme = 'The feed URL must be an http:// or https:// URL.';
        $refused = 'The feed address is not allowed.';

        return [
            'empty' => ['', $missing],
            'blank' => ['   ', $missing],
            'null' => [null, $missing],
            'array' => [[self::URL], 'The url field must be a string.'],
            'not a URL' => ['url-marker', $scheme],
            'ftp' => ['ftp://calendar.example.test/url-marker.ics', $scheme],
            'webcal' => ['webcal://calendar.example.test/url-marker.ics', $scheme],
            'too long' => [
                'https://calendar.example.test/url-marker/'.str_repeat('a', 2048),
                'The feed URL must be at most 2048 characters.',
            ],
            'login' => ['https://user:password@calendar.example.test/url-marker.ics', $refused],
            'port' => ['https://calendar.example.test:8443/url-marker.ics', $refused],
            'private address' => ['http://10.0.0.1/url-marker.ics', $refused],
            'loopback IPv6 address' => ['http://[::1]/url-marker.ics', $refused],
        ];
    }

    public function test_the_link_is_only_read_from_the_body(): void
    {
        $feed = Feed::factory()->create();
        $before = (array) DB::table('feeds')->sole();
        $query = '?url='.urlencode(self::URL);

        $responses = [
            $this->postJson("api/properties/{$feed->property_id}/feeds{$query}"),
            $this->patchJson("api/feeds/{$feed->id}{$query}"),
            $this->patch("api/feeds/{$feed->id}{$query}"),
        ];

        foreach ($responses as $response) {
            $response->assertUnprocessable()->assertJsonPath('errors.url', ['No feed URL given.']);
            $this->assertHoldsNoLink($response);
        }

        $this->assertSame($before, (array) DB::table('feeds')->sole());

        $this->postJson("api/properties/{$feed->property_id}/feeds?url=ignored", ['url' => self::URL])
            ->assertCreated();
        $this->assertSame(self::URL, Feed::query()->latest('id')->first()->url);
    }

    public function test_accepts_a_form_body(): void
    {
        $property = Property::factory()->create();

        $this->post("api/properties/{$property->id}/feeds", ['url' => self::URL])->assertCreated();

        $this->assertSame(self::URL, Feed::sole()->url);
    }

    #[DataProvider('multipartTypes')]
    public function test_multipart_is_refused_and_changes_nothing(string $contentType): void
    {
        $feed = $this->syncedFeed();
        Booking::factory()->for($feed)->create();
        $before = $this->storedRows();
        $link = ['url' => self::URL];

        $responses = [
            $this->send('POST', "api/properties/{$feed->property_id}/feeds", $contentType, parameters: $link),
            $this->send('PATCH', "api/feeds/{$feed->id}", $contentType, parameters: $link),
        ];

        foreach ($responses as $response) {
            $response->assertUnprocessable()
                ->assertJsonPath('errors.body', ['Send a JSON or urlencoded body, not multipart.']);
            $this->assertHoldsNoLink($response);
        }

        $this->assertEquals($before, $this->storedRows());
        $this->assertSame([], $this->logged);
    }

    public function test_multipart_that_php_could_not_parse_is_refused(): void
    {
        $feed = $this->syncedFeed();
        $before = $this->storedRows();

        $responses = [
            $this->send('POST', "api/properties/{$feed->property_id}/feeds", 'multipart/form-data', self::URL),
            $this->send('PATCH', "api/feeds/{$feed->id}", 'multipart/form-data', self::URL),
        ];

        foreach ($responses as $response) {
            $response->assertUnprocessable()->assertJsonValidationErrors(['body', 'url']);
            $this->assertHoldsNoLink($response);
        }

        // The `_method` field of such a body is not seen, so it stays a POST.
        $this->send('POST', "api/feeds/{$feed->id}", 'multipart/form-data', '_method=PATCH')
            ->assertMethodNotAllowed();
        $this->assertEquals($before, $this->storedRows());
    }

    #[DataProvider('overrides')]
    public function test_an_overridden_method_does_not_let_multipart_through(
        array $headers,
        array $parameters,
    ): void {
        $feed = $this->syncedFeed();
        $before = $this->storedRows();

        $response = $this->send(
            'POST',
            "api/feeds/{$feed->id}",
            'multipart/form-data; boundary=x',
            parameters: ['url' => self::URL, ...$parameters],
            headers: $headers,
        )->assertUnprocessable()->assertJsonValidationErrors('body');

        $this->assertHoldsNoLink($response);
        $this->assertEquals($before, $this->storedRows());
    }

    public function test_401_and_404_come_before_the_body_check(): void
    {
        $type = 'multipart/form-data; boundary=x';

        $this->send('POST', 'api/properties/999/feeds', $type)->assertNotFound();
        $this->send('PATCH', 'api/feeds/999', $type)->assertNotFound();

        $this->withToken('wrong');
        $this->send('POST', 'api/properties/999/feeds', $type)->assertUnauthorized();
        $this->send('PATCH', 'api/feeds/999', $type)->assertUnauthorized();
    }

    public function test_an_urlencoded_body_creates_and_changes(): void
    {
        $property = Property::factory()->create();
        $type = 'application/x-www-form-urlencoded';

        $this->send('POST', "api/properties/{$property->id}/feeds", $type, parameters: ['url' => self::URL])
            ->assertCreated();
        $this->send('PATCH', 'api/feeds/'.Feed::sole()->id, $type, parameters: ['url' => self::URL.'&t=2'])
            ->assertOk();

        $this->assertSame(self::URL.'&t=2', Feed::sole()->url);
    }

    public function test_lists_the_feeds_of_one_property_fifty_a_page(): void
    {
        $property = Property::factory()->create();
        $ids = Feed::factory()->count(51)->for($property)->create()->modelKeys();
        Feed::factory()->create();

        $first = $this->getJson("api/properties/{$property->id}/feeds?url=url-marker")
            ->assertOk()
            ->assertJsonCount(50, 'data');
        $this->getJson("api/properties/{$property->id}/feeds?page=2")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("api/properties/{$property->id}/feeds?page=0")->assertUnprocessable();

        $this->assertSame(array_slice($ids, 0, 50), array_column($first->json('data'), 'id'));
        $this->assertSame(self::FIELDS, array_keys($first->json('data.0')));
        $this->assertHoldsNoLink($first);
        $this->assertNoKeys($first->json(), ['current_page_url']);
    }

    public function test_list_and_show_return_the_sync_status(): void
    {
        $this->freezeSecond();
        $feed = $this->syncedFeed();
        $syncedAt = $feed->last_synced_at->toJSON();
        $this->travel(1)->hours();
        Http::fake(['*' => Http::response('BEGIN:feed-content-marker', 500)]);

        try {
            app(FeedSynchronizer::class)->sync($feed);
            $this->fail('The sync did not fail.');
        } catch (FeedImportException) {
            // Expected.
        }

        $message = 'The feed server answered with HTTP status 500.';

        $responses = [
            [$this->getJson("api/feeds/{$feed->id}"), 'data'],
            [$this->getJson("api/properties/{$feed->property_id}/feeds"), 'data.0'],
        ];

        foreach ($responses as [$response, $path]) {
            $response->assertOk()
                ->assertJsonPath("{$path}.last_error", $message)
                ->assertJsonPath("{$path}.last_synced_at", $syncedAt);
            $this->assertHoldsNoLink($response);
            $this->assertStringNotContainsString('feed-content-marker', $response->getContent());
        }
    }

    public function test_a_refused_address_is_reported_as_such(): void
    {
        app(HostResolver::class)->hosts['private-marker.example.test'] = ['10.0.0.1'];
        $feed = Feed::factory()->create(['url' => 'https://private-marker.example.test/url-marker.ics']);

        try {
            app(FeedSynchronizer::class)->sync($feed);
            $this->fail('The sync did not fail.');
        } catch (FeedImportException) {
            // Expected.
        }

        $response = $this->getJson("api/feeds/{$feed->id}")
            ->assertOk()
            ->assertJsonPath('data.last_error', 'The feed address is not allowed.');

        $this->assertHoldsNoLink($response);
        $this->assertStringNotContainsString('private-marker', $response->getContent());
        $this->assertStringNotContainsString('10.0.0.1', $response->getContent());
    }

    public function test_deletes_only_the_feed_with_its_bookings_and_conflicts(): void
    {
        $conflict = Conflict::factory()->create();
        $other = Conflict::factory()->create();
        $kept = $conflict->bookingB;

        $this->deleteJson("api/feeds/{$conflict->bookingA->feed_id}")->assertNoContent();
        $this->deleteJson("api/feeds/{$conflict->bookingA->feed_id}")->assertNotFound();

        $this->assertSame([$other->id], Conflict::pluck('id')->all());
        $this->assertModelExists($kept);
        $this->assertSame(3, DB::table('feeds')->count());
        $this->assertSame(3, DB::table('bookings')->count());
        $this->assertSame(2, DB::table('properties')->count());
    }

    public function test_a_booking_never_shows_its_uid(): void
    {
        $this->assertArrayNotHasKey('uid', Booking::factory()->create()->toArray());
    }

    /**
     * @return array<string, list<object>>
     */
    private function storedRows(): array
    {
        return [
            'feeds' => DB::table('feeds')->orderBy('id')->get()->all(),
            'bookings' => DB::table('bookings')->orderBy('id')->get()->all(),
        ];
    }

    private function syncedFeed(): Feed
    {
        return Feed::factory()->create([
            'url' => 'https://calendar.example.test/url-marker-old.ics',
            'last_synced_at' => now()->startOfSecond(),
            'last_error' => '1 event skipped.',
            'etag' => 'abc',
        ]);
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Booking;
use App\Models\Feed;
use App\Models\Property;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

class BookingApiTest extends ApiTestCase
{
    private const FIELDS = ['id', 'feed_id', 'starts_on', 'ends_on', 'cancelled_at', 'created_at', 'updated_at'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-06-10 12:00:00', 'UTC'));
    }

    public function test_shows_only_the_listed_fields(): void
    {
        $feed = Feed::factory()->create(['url' => self::URL]);
        $booking = $this->booking($feed, '2026-07-01', '2026-07-05', ['uid' => 'uid-marker@example.test']);

        $response = $this->getJson("api/properties/{$feed->property_id}/bookings")->assertOk();

        $this->assertSame(self::FIELDS, array_keys($response->json('data.0')));
        $response->assertJsonPath('data.0.id', $booking->id)
            ->assertJsonPath('data.0.feed_id', $feed->id)
            ->assertJsonPath('data.0.starts_on', '2026-07-01')
            ->assertJsonPath('data.0.ends_on', '2026-07-05')
            ->assertJsonPath('data.0.cancelled_at', null);
        $this->assertHoldsNoLink($response);
        $this->assertNoKeys($response->json(), ['uid', 'email', 'laravel_through_key']);
        $this->assertStringNotContainsString('uid-marker', (string) $response->getContent());
    }

    #[DataProvider('timezones')]
    public function test_upcoming_is_judged_by_the_propertys_date(
        string $timezone,
        string $now,
        string $today,
        string $tomorrow,
    ): void {
        $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
        $feed = Feed::factory()->for(Property::factory()->state(['timezone' => $timezone]))->create();
        $ended = $this->booking($feed, '2026-06-01', $today);
        $current = $this->booking($feed, '2026-06-02', $tomorrow);
        $cancelled = $this->booking($feed, '2026-07-01', '2026-07-05', ['cancelled_at' => now()]);
        $url = "api/properties/{$feed->property_id}/bookings";

        foreach ([$url, "{$url}?status=upcoming"] as $uri) {
            $this->assertSame([$current->id], $this->ids($uri));
        }

        $this->assertSame([$ended->id, $current->id, $cancelled->id], $this->ids("{$url}?status=all"));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function timezones(): array
    {
        return [
            'ahead of UTC' => ['Pacific/Auckland', '2026-06-10 22:00:00', '2026-06-11', '2026-06-12'],
            'behind UTC' => ['America/Los_Angeles', '2026-06-10 02:00:00', '2026-06-09', '2026-06-10'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_never_lists_another_propertys_bookings(string $query): void
    {
        $feed = Feed::factory()->create();
        $mine = $this->booking($feed, '2026-07-01', '2026-07-05');
        $other = Feed::factory()->create();
        $this->booking($other, '2026-07-01', '2026-07-05');
        $this->booking($other, '2026-05-01', '2026-05-05');
        $this->booking($other, '2026-07-01', '2026-07-05', ['cancelled_at' => now()]);

        $this->assertSame([$mine->id], $this->ids("api/properties/{$feed->property_id}/bookings{$query}"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function statuses(): array
    {
        return ['default' => [''], 'upcoming' => ['?status=upcoming'], 'all' => ['?status=all']];
    }

    public function test_pages_by_start_date_then_id_without_repeats_or_gaps(): void
    {
        $feed = Feed::factory()->create();
        $second = Feed::factory()->create(['property_id' => $feed->property_id]);
        $late = [];
        $early = [];

        for ($i = 0; $i < 30; $i++) {
            $late[] = $this->booking($feed, '2026-08-01', '2026-08-03')->id;
            $early[] = $this->booking($second, '2026-07-01', '2026-07-03')->id;
        }

        $url = "api/properties/{$feed->property_id}/bookings";
        $first = $this->getJson("{$url}?per_page=100")->assertOk()->assertJsonCount(50, 'data');
        $next = $this->getJson("{$url}?page=2")->assertOk()->assertJsonCount(10, 'data');

        $this->assertSame(
            [...$early, ...$late],
            array_column([...$first->json('data'), ...$next->json('data')], 'id'),
        );
    }

    public function test_page_links_keep_the_status_and_nothing_else(): void
    {
        $feed = Feed::factory()->create();
        Booking::factory()->count(51)->for($feed)->create();
        $url = "api/properties/{$feed->property_id}/bookings";

        $next = $this->getJson("{$url}?status=all&per_page=1&url=url-marker")->assertOk()->json('links.next');
        $this->assertSame(['status' => 'all', 'page' => '2'], $this->linkQuery($next));

        $prev = $this->getJson("{$url}?status=all&page=2&foo=bar")->assertOk()->json('links.prev');
        $this->assertSame(['status' => 'all', 'page' => '1'], $this->linkQuery($prev));

        $this->assertSame(['page' => '2'], $this->linkQuery($this->getJson("{$url}?foo=bar")->json('links.next')));
    }

    #[DataProvider('badQueries')]
    public function test_a_bad_status_or_page_is_refused(string $query, string $field): void
    {
        $property = Property::factory()->create();

        $this->getJson("api/properties/{$property->id}/bookings?{$query}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badQueries(): array
    {
        return [
            'unknown status' => ['status=past', 'status'],
            'empty status' => ['status=', 'status'],
            'array status' => ['status[]=all', 'status'],
            'status of the conflict list' => ['status=open', 'status'],
            'page zero' => ['page=0', 'page'],
            'page text' => ['page=two', 'page'],
            'page too large' => ['page=100001', 'page'],
            'array page' => ['page[]=1', 'page'],
        ];
    }

    public function test_an_unknown_property_is_not_found(): void
    {
        $this->getJson('api/properties/999/bookings')->assertNotFound();
        $this->getJson('api/properties/abc/bookings')->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function booking(Feed $feed, string $from, string $to, array $attributes = []): Booking
    {
        return Booking::factory()->for($feed)->create(['starts_on' => $from, 'ends_on' => $to, ...$attributes]);
    }

    /**
     * @return list<int>
     */
    private function ids(string $uri): array
    {
        return array_column($this->getJson($uri)->assertOk()->json('data'), 'id');
    }

    /**
     * @return array<string, string>
     */
    private function linkQuery(string $link): array
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        return $query;
    }
}

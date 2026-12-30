<?php

namespace Tests\Feature\Api;

use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class ConflictApiTest extends ApiTestCase
{
    private const FIELDS = ['id', 'booking_a', 'booking_b', 'notified_at', 'resolved_at', 'created_at'];

    private const BOOKING_FIELDS = [
        'id',
        'feed_id',
        'starts_on',
        'ends_on',
        'cancelled_at',
        'created_at',
        'updated_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-06-10 12:00:00', 'UTC'));
    }

    public function test_shows_only_the_listed_fields(): void
    {
        $property = Property::factory()->create(['email' => 'host@example.com']);
        $conflict = $this->conflict($property);

        $response = $this->getJson("api/properties/{$property->id}/conflicts")->assertOk();

        $this->assertSame(self::FIELDS, array_keys($response->json('data.0')));
        $this->assertSame(self::BOOKING_FIELDS, array_keys($response->json('data.0.booking_a')));
        $this->assertSame(self::BOOKING_FIELDS, array_keys($response->json('data.0.booking_b')));
        $response->assertJsonPath('data.0.id', $conflict->id)
            ->assertJsonPath('data.0.booking_a.id', $conflict->booking_a_id)
            ->assertJsonPath('data.0.booking_b.id', $conflict->booking_b_id)
            ->assertJsonPath('data.0.booking_a.starts_on', '2026-07-01')
            ->assertJsonPath('data.0.booking_a.ends_on', '2026-07-05')
            ->assertJsonPath('data.0.booking_b.starts_on', '2026-07-01')
            ->assertJsonPath('data.0.booking_b.ends_on', '2026-07-06');
        $this->assertHoldsNoLink($response);
        $this->assertNoKeys($response->json(), ['uid', 'email', 'laravel_through_key']);
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString('host@example.com', $content);
        $this->assertStringNotContainsString($conflict->bookingA->uid, $content);
        $this->assertStringNotContainsString($conflict->bookingB->uid, $content);
    }

    public function test_each_status_lists_its_pairs_of_one_property(): void
    {
        $property = Property::factory()->create(['timezone' => 'Pacific/Auckland']);
        $other = Property::factory()->create(['timezone' => 'Pacific/Auckland']);
        // Already 11 June in Auckland.
        $this->travelTo(CarbonImmutable::parse('2026-06-10 22:00:00', 'UTC'));
        $ids = [];

        foreach ([$property, $other] as $owner) {
            $ids[$owner->id] = [
                'open' => $this->conflict($owner)->id,
                'ongoing' => $this->conflict($owner, ['ends_on' => '2026-06-12', 'starts_on' => '2026-06-01'])->id,
                'a ended' => $this->conflict($owner, ['starts_on' => '2026-06-01', 'ends_on' => '2026-06-11'])->id,
                'b ended' => $this->conflict($owner, [], ['starts_on' => '2026-06-01', 'ends_on' => '2026-06-11'])->id,
                'a cancelled' => $this->conflict($owner, ['cancelled_at' => now()])->id,
                'b cancelled' => $this->conflict($owner, [], ['cancelled_at' => now()])->id,
                'resolved' => $this->conflict($owner, conflict: ['resolved_at' => now()])->id,
                'resolved and past' => $this->conflict(
                    $owner,
                    ['starts_on' => '2026-05-01', 'ends_on' => '2026-05-05'],
                    ['starts_on' => '2026-05-01', 'ends_on' => '2026-05-06', 'cancelled_at' => now()],
                    ['resolved_at' => now()],
                )->id,
            ];
        }

        $mine = $ids[$property->id];
        $url = "api/properties/{$property->id}/conflicts";
        $open = [$mine['open'], $mine['ongoing']];

        $this->assertSame($open, $this->ids($url));
        $this->assertSame($open, $this->ids("{$url}?status=open"));
        $this->assertSame([$mine['resolved'], $mine['resolved and past']], $this->ids("{$url}?status=resolved"));
        $this->assertSame(array_values($mine), $this->ids("{$url}?status=all"));
    }

    public function test_open_is_judged_by_the_date_of_a_property_behind_utc(): void
    {
        $property = Property::factory()->create(['timezone' => 'America/Los_Angeles']);
        // Still 10 June in Los Angeles.
        $this->travelTo(CarbonImmutable::parse('2026-06-11 03:00:00', 'UTC'));
        $ended = ['starts_on' => '2026-06-01', 'ends_on' => '2026-06-10'];
        $tomorrow = ['starts_on' => '2026-06-01', 'ends_on' => '2026-06-11'];
        $open = $this->conflict($property, $tomorrow, $tomorrow);
        $this->conflict($property, $ended);
        $this->conflict($property, [], $ended);

        $this->assertSame([$open->id], $this->ids("api/properties/{$property->id}/conflicts"));
    }

    public function test_pages_by_id_and_links_keep_only_the_status(): void
    {
        $property = Property::factory()->create();
        $first = Feed::factory()->for($property)->create();
        $second = Feed::factory()->for($property)->create();
        $other = Booking::factory()->for($second)->create();
        $ids = Booking::factory()->count(51)->for($first)->create()
            ->map(fn (Booking $booking): int => Conflict::factory()->create([
                'booking_a_id' => $booking->id,
                'booking_b_id' => $other->id,
                'resolved_at' => now(),
            ])->id)
            ->all();
        $url = "api/properties/{$property->id}/conflicts";

        $page = $this->getJson("{$url}?status=resolved&per_page=100&foo=bar")->assertOk()->assertJsonCount(50, 'data');
        $next = $page->json('links.next');
        $this->assertStringEndsWith('?status=resolved&page=2', $next);
        $last = $this->getJson($next)->assertOk()->assertJsonCount(1, 'data');
        $this->assertStringEndsWith('?status=resolved&page=1', $last->json('links.prev'));

        $this->assertSame($ids, array_column([...$page->json('data'), ...$last->json('data')], 'id'));
    }

    public function test_runs_a_fixed_number_of_queries(): void
    {
        $property = Property::factory()->create();
        $this->conflict($property);
        $url = "api/properties/{$property->id}/conflicts";

        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $one = count(DB::getQueryLog());

        DB::disableQueryLog();
        $this->conflict($property);
        $this->conflict($property);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk()->assertJsonCount(3, 'data');

        // The property, the conflicts and each side's bookings.
        $this->assertSame(4, $one);
        $this->assertCount($one, DB::getQueryLog());
    }

    #[DataProvider('sides')]
    public function test_a_booking_deleted_while_listing_leaves_its_pair_out(string $side): void
    {
        $property = Property::factory()->create();
        $gone = $this->conflict($property);
        $kept = $this->conflict($property);
        // Runs after the conflicts are read and before their bookings are.
        Conflict::retrieved(function () use ($gone, $side): void {
            DB::table('bookings')->where('id', $gone->{$side})->delete();
        });

        $this->assertSame([$kept->id], $this->ids("api/properties/{$property->id}/conflicts?status=all"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sides(): array
    {
        return ['first' => ['booking_a_id'], 'second' => ['booking_b_id']];
    }

    #[DataProvider('badQueries')]
    public function test_a_bad_status_or_page_is_refused(string $query, string $field): void
    {
        $property = Property::factory()->create();

        $this->getJson("api/properties/{$property->id}/conflicts?{$query}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badQueries(): array
    {
        return [
            'unknown status' => ['status=closed', 'status'],
            'empty status' => ['status=', 'status'],
            'array status' => ['status[]=open', 'status'],
            'status of the booking list' => ['status=upcoming', 'status'],
            'page zero' => ['page=0', 'page'],
            'page text' => ['page=two', 'page'],
        ];
    }

    public function test_an_unknown_property_is_not_found(): void
    {
        $this->getJson('api/properties/999/conflicts')->assertNotFound();
        $this->getJson('api/properties/abc/conflicts')->assertNotFound();
    }

    /**
     * A pair of bookings in two new feeds of the property.
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     * @param  array<string, mixed>  $conflict
     */
    private function conflict(
        Property $property,
        array $first = [],
        array $second = [],
        array $conflict = [],
    ): Conflict {
        $a = Booking::factory()->for(Feed::factory()->for($property))
            ->create(['starts_on' => '2026-07-01', 'ends_on' => '2026-07-05', ...$first]);
        $b = Booking::factory()->for(Feed::factory()->for($property))
            ->create(['starts_on' => '2026-07-01', 'ends_on' => '2026-07-06', ...$second]);

        return Conflict::factory()->create(['booking_a_id' => $a->id, 'booking_b_id' => $b->id, ...$conflict]);
    }

    /**
     * @return list<int>
     */
    private function ids(string $uri): array
    {
        return array_column($this->getJson($uri)->assertOk()->json('data'), 'id');
    }
}

<?php

namespace Tests\Feature;

use App\Conflicts\ConflictDetector;
use App\Ical\FeedImporter;
use App\Ical\FeedSynchronizer;
use App\Jobs\DetectConflicts;
use App\Jobs\SyncFeed;
use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Tests\BuildsCalendars;
use Tests\TestCase;

class ConflictDetectionTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

    private const URL = 'https://calendar.example.test/url-marker.ics';

    /** @var list<MessageLogged> */
    private array $logged = [];

    private Property $property;

    private Feed $first;

    private Feed $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 12:00:00');
        Http::preventStrayRequests();
        Event::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
        $this->property = Property::factory()->create(['timezone' => 'Europe/Athens']);
        $this->first = Feed::factory()->for($this->property)->create(['url' => self::URL]);
        $this->second = Feed::factory()->for($this->property)->create();
    }

    public function test_records_one_conflict_for_an_overlap_with_the_lower_id_first(): void
    {
        // The later stay is stored first, so the date order and the ID order differ.
        $later = $this->booking($this->first, '2027-02-03', '2027-02-08');
        $earlier = $this->booking($this->second, '2027-02-01', '2027-02-05');

        $this->detect();

        $conflict = Conflict::query()->sole();
        $this->assertTrue($conflict->bookingA->is($later));
        $this->assertTrue($conflict->bookingB->is($earlier));
        $this->assertNull($conflict->notified_at);
        $this->assertNull($conflict->resolved_at);
        $this->assertNotNull($conflict->created_at);
    }

    #[DataProvider('secondStays')]
    public function test_compares_nights_with_an_exclusive_end(string $start, string $end, int $conflicts): void
    {
        $this->booking($this->first, '2027-02-05', '2027-02-10');
        $this->booking($this->second, $start, $end);

        $this->detect();

        $this->assertDatabaseCount('conflicts', $conflicts);
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function secondStays(): array
    {
        return [
            'checks out on the check-in day' => ['2027-02-01', '2027-02-05', 0],
            'checks in on the checkout day' => ['2027-02-10', '2027-02-12', 0],
            'one night at the start' => ['2027-02-01', '2027-02-06', 1],
            'one night at the end' => ['2027-02-09', '2027-02-12', 1],
            'inside' => ['2027-02-06', '2027-02-07', 1],
            'same start, shorter' => ['2027-02-05', '2027-02-09', 1],
            'same end, shorter' => ['2027-02-06', '2027-02-10', 1],
            'identical dates' => ['2027-02-05', '2027-02-10', 0],
        ];
    }

    public function test_ignores_overlaps_within_a_feed_and_between_properties(): void
    {
        $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->first, '2027-02-02', '2027-02-06');
        $this->booking(Feed::factory()->create(), '2027-02-03', '2027-02-07');

        $this->detect();

        $this->assertDatabaseCount('conflicts', 0);
    }

    public function test_ignores_cancelled_bookings(): void
    {
        $this->booking($this->first, '2027-02-01', '2027-02-05')->update(['cancelled_at' => now()]);
        $this->booking($this->second, '2027-02-02', '2027-02-06');

        $this->detect();

        $this->assertDatabaseCount('conflicts', 0);
    }

    #[DataProvider('todayInTheProperty')]
    public function test_counts_only_stays_ending_after_today_in_the_property_timezone(
        string $timezone,
        string $now,
        string $endsOn,
        int $conflicts,
    ): void {
        $this->travelTo($now);
        $this->property->update(['timezone' => $timezone]);
        $this->booking($this->first, '2027-01-05', $endsOn);
        $this->booking($this->second, '2027-01-06', '2027-01-20');

        $this->detect();

        $this->assertDatabaseCount('conflicts', $conflicts);
    }

    /**
     * @return array<string, array{string, string, string, int}>
     */
    public static function todayInTheProperty(): array
    {
        return [
            'ended yesterday' => ['UTC', '2027-01-10 12:00:00', '2027-01-09', 0],
            'checks out today' => ['UTC', '2027-01-10 12:00:00', '2027-01-10', 0],
            'checks out tomorrow' => ['UTC', '2027-01-10 12:00:00', '2027-01-11', 1],
            'already tomorrow there' => ['Europe/Athens', '2027-01-10 22:30:00', '2027-01-11', 0],
            'still yesterday there' => ['America/Los_Angeles', '2027-01-11 05:00:00', '2027-01-11', 1],
        ];
    }

    public function test_running_again_changes_nothing(): void
    {
        $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->booking($this->second, '2027-02-04', '2027-02-06');
        $this->detect();
        Conflict::query()->orderBy('id')->firstOrFail()->update(['notified_at' => now()]);
        $before = DB::table('conflicts')->orderBy('id')->get()->all();

        $this->travel(1)->hours();
        $this->detect();

        $this->assertCount(2, $before);
        $this->assertEquals($before, DB::table('conflicts')->orderBy('id')->get()->all());
    }

    public function test_the_database_rejects_a_second_row_for_a_pair(): void
    {
        $conflict = Conflict::factory()->create();
        $this->assertLessThan($conflict->booking_b_id, $conflict->booking_a_id);

        $this->expectException(QueryException::class);

        Conflict::factory()->create($conflict->only(['booking_a_id', 'booking_b_id']));
    }

    #[DataProvider('endsOfAConflict')]
    public function test_resolves_a_conflict_that_no_longer_holds(string $change): void
    {
        $booking = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        $this->travel(1)->hours();

        match ($change) {
            'cancelled' => $booking->update(['cancelled_at' => now()]),
            'moved apart' => $booking->update(['ends_on' => '2027-02-03']),
            'made identical' => $booking->update(['starts_on' => '2027-02-03', 'ends_on' => '2027-02-08']),
            'passed' => $this->travelTo('2027-02-05 12:00:00'),
        };
        $this->detect();

        $this->assertSame(now()->toDateTimeString(), Conflict::query()->sole()->resolved_at?->toDateTimeString());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function endsOfAConflict(): array
    {
        return [
            'cancelled' => ['cancelled'],
            'moved apart' => ['moved apart'],
            'made identical' => ['made identical'],
            'passed' => ['passed'],
        ];
    }

    public function test_reopens_a_returning_conflict_in_the_same_row_to_be_notified_again(): void
    {
        $booking = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        $original = Conflict::query()->sole();
        $original->update(['notified_at' => now()]);
        $booking->update(['cancelled_at' => now()]);
        $this->detect();
        $this->travel(1)->hours();

        $booking->update(['cancelled_at' => null]);
        $this->detect();

        $reopened = Conflict::query()->sole();
        $this->assertSame($original->id, $reopened->id);
        $this->assertNull($reopened->resolved_at);
        $this->assertNull($reopened->notified_at);
        $this->assertEquals($original->created_at, $reopened->created_at);
        $this->assertSame(now()->toDateTimeString(), $reopened->updated_at?->toDateTimeString());
    }

    public function test_a_recreated_conflict_keeps_the_age_of_the_one_it_replaces(): void
    {
        $booking = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        $old = Conflict::query()->sole();
        $this->travel(1)->hours();

        $this->replace($booking);
        $this->detect();

        $new = $this->openConflict();
        $this->assertNotSame($old->id, $new->id);
        $this->assertNull($new->notified_at);
        $this->assertEquals($old->updated_at, $new->updated_at);
        $this->assertSame(now()->toDateTimeString(), $old->fresh()->resolved_at?->toDateTimeString());
    }

    public function test_a_recreated_conflict_already_emailed_stays_emailed(): void
    {
        $a = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $b = $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        $old = Conflict::query()->sole();
        $this->travel(1)->hours();
        $old->update(['notified_at' => now()]);
        $this->travel(1)->hours();

        $this->replace($a);
        $this->replace($b);
        $this->detect();
        $this->detect();

        $new = $this->openConflict();
        $this->assertEquals($old->notified_at, $new->notified_at);
        $this->assertEquals($old->updated_at, $new->updated_at);
        $this->assertNotNull($old->fresh()->resolved_at);
    }

    public function test_matches_a_recreated_conflict_whose_calendars_swap_the_lower_id(): void
    {
        $a = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $b = $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        Conflict::query()->sole()->update(['notified_at' => now()]);
        $this->travel(1)->hours();

        $this->replace($a);
        $this->detect();

        $new = $this->openConflict();
        // The first calendar's booking had the lower ID, and now has the higher one.
        $this->assertSame($b->id, $new->booking_a_id);
        $this->assertSame('2027-01-10 12:00:00', $new->notified_at?->toDateTimeString());
    }

    public function test_carries_over_again_when_the_calendars_change_ids_one_at_a_time(): void
    {
        $a = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $b = $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        Conflict::query()->sole()->update(['notified_at' => now()]);

        foreach ([$a, $b] as $booking) {
            $this->travel(1)->hours();
            $this->replace($booking);
            $this->detect();
        }

        $this->assertDatabaseCount('conflicts', 3);
        $new = $this->openConflict();
        $this->assertSame('2027-01-10 12:00:00', $new->notified_at?->toDateTimeString());
        $this->assertSame('2027-01-10 12:00:00', $new->updated_at?->toDateTimeString());
    }

    public function test_carries_over_to_a_reopened_pair_when_ids_alternate(): void
    {
        $x = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        $original = Conflict::query()->sole();
        $original->update(['notified_at' => now()]);
        $this->travel(1)->hours();
        $y = $this->replace($x);
        $this->detect();
        $this->travel(1)->hours();

        $y->update(['cancelled_at' => now()]);
        $x->update(['cancelled_at' => null]);
        $this->detect();

        $new = $this->openConflict();
        $this->assertSame($original->id, $new->id);
        $this->assertSame('2027-01-10 12:00:00', $new->notified_at?->toDateTimeString());
        $this->assertSame('2027-01-10 12:00:00', $new->updated_at?->toDateTimeString());
    }

    #[DataProvider('differentStays')]
    public function test_a_replacement_with_another_start_end_or_calendar_is_a_new_conflict(
        string $startsOn,
        string $endsOn,
        bool $otherFeed,
    ): void {
        $booking = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        Conflict::query()->sole()->update(['notified_at' => now()]);
        $this->travel(1)->hours();

        $booking->update(['cancelled_at' => now()]);
        $feed = $otherFeed ? Feed::factory()->for($this->property)->create() : $this->first;
        $this->booking($feed, $startsOn, $endsOn);
        $this->detect();

        $new = $this->openConflict();
        $this->assertNull($new->notified_at);
        $this->assertSame(now()->toDateTimeString(), $new->updated_at?->toDateTimeString());
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function differentStays(): array
    {
        return [
            'another start' => ['2027-02-02', '2027-02-05', false],
            'another end' => ['2027-02-01', '2027-02-06', false],
            'another calendar' => ['2027-02-01', '2027-02-05', true],
        ];
    }

    public function test_identical_recreated_pairs_all_count_as_emailed_if_one_was(): void
    {
        $first = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $b = $this->booking($this->second, '2027-02-03', '2027-02-08');
        // The unsent pair is the older one.
        $this->detect();
        $this->travel(1)->hours();
        $second = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->detect();
        $sent = Conflict::query()->latest('id')->firstOrFail();
        $sent->update(['notified_at' => now()]);
        $this->travel(1)->hours();

        $this->replace($first);
        $this->replace($second);
        $this->replace($b);
        $this->detect();

        $new = Conflict::query()->whereNull('resolved_at')->get();
        $this->assertCount(2, $new);

        foreach ($new as $conflict) {
            $this->assertEquals($sent->notified_at, $conflict->notified_at);
            $this->assertEquals($sent->updated_at, $conflict->updated_at);
        }
    }

    public function test_identical_unsent_pairs_take_the_oldest_age(): void
    {
        $first = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $b = $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        $this->travel(1)->hours();
        $second = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->detect();
        $this->travel(1)->hours();

        $this->replace($first);
        $this->replace($second);
        $this->replace($b);
        $this->detect();

        $new = Conflict::query()->whereNull('resolved_at')->get();
        $this->assertCount(2, $new);

        foreach ($new as $conflict) {
            $this->assertNull($conflict->notified_at);
            $this->assertSame('2027-01-10 12:00:00', $conflict->updated_at?->toDateTimeString());
        }
    }

    public function test_a_duplicate_of_a_stay_still_listed_counts_as_emailed_too(): void
    {
        $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        Conflict::query()->sole()->update(['notified_at' => now()]);
        $this->travel(1)->hours();

        // Not cancelled, as after a sync of a calendar with an event without an ID.
        $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->detect();

        $this->assertSame(
            ['2027-01-10 12:00:00', '2027-01-10 12:00:00'],
            Conflict::query()->whereNull('resolved_at')->get()
                ->map(fn (Conflict $conflict): ?string => $conflict->notified_at?->toDateTimeString())
                ->all(),
        );
    }

    public function test_a_conflict_resolved_on_an_earlier_run_is_new_when_it_is_recreated(): void
    {
        $booking = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        Conflict::query()->sole()->update(['notified_at' => now()]);
        $booking->update(['cancelled_at' => now()]);
        $this->detect();
        $this->travel(1)->hours();

        $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->detect();

        $new = $this->openConflict();
        $this->assertNull($new->notified_at);
        $this->assertSame(now()->toDateTimeString(), $new->updated_at?->toDateTimeString());
    }

    public function test_keeps_notified_at_while_the_overlap_changes_but_remains(): void
    {
        $booking = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        Conflict::query()->sole()->update(['notified_at' => now()]);

        $booking->update(['starts_on' => '2027-02-02', 'ends_on' => '2027-02-07']);
        $this->travel(1)->hours();
        $this->detect();

        $conflict = Conflict::query()->sole();
        $this->assertSame('2027-01-10 12:00:00', $conflict->notified_at?->toDateTimeString());
        $this->assertNull($conflict->resolved_at);
    }

    public function test_leaves_other_properties_alone(): void
    {
        $other = Conflict::factory()->create();
        $other->bookingA->update(['cancelled_at' => now()]);

        $this->detect();

        $this->assertNull($other->fresh()->resolved_at);
    }

    public function test_locks_the_property_before_reading_anything(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->detect();

        $this->assertStringContainsString('properties', $queries[0]);

        if (DB::getDriverName() === 'mysql') {
            $this->assertStringEndsWith('for update', $queries[0]);
        }
    }

    public function test_the_job_does_nothing_for_a_property_that_is_gone(): void
    {
        DetectConflicts::dispatchSync(999);

        $this->assertDatabaseCount('conflicts', 0);
    }

    public function test_the_job_is_limited_below_the_worker(): void
    {
        config(['queue.default' => 'database']);

        DetectConflicts::dispatch($this->property->id);

        $payload = json_decode(DB::table('jobs')->value('payload'), true);
        $worker = config('horizon.defaults.conflicts.timeout');
        $this->assertSame(3, $payload['maxTries']);
        $this->assertSame('10,60', $payload['backoff']);
        $this->assertSame(50, $payload['timeout']);
        $this->assertTrue($payload['failOnTimeout']);
        $this->assertLessThan($worker, $payload['timeout']);
        $uniqueFor = (new ReflectionClass(DetectConflicts::class))->getAttributes(UniqueFor::class)[0];
        $this->assertSame([900], $uniqueFor->getArguments());
    }

    public function test_one_job_waits_per_property_and_another_can_queue_once_it_is_processing(): void
    {
        config(['queue.default' => 'database']);

        DetectConflicts::dispatch($this->property->id);
        DetectConflicts::dispatch($this->property->id);
        $this->assertDatabaseCount('jobs', 1);
        $queuedWhileProcessing = null;
        $table = DB::getQueryGrammar()->wrapTable('properties');
        DB::beforeExecuting(function (string $query) use (&$queuedWhileProcessing, $table): void {
            if ($queuedWhileProcessing === null && str_starts_with($query, "select * from {$table}")) {
                $queuedWhileProcessing = false;
                DetectConflicts::dispatch($this->property->id);
                // The job being processed and the new one.
                $queuedWhileProcessing = DB::table('jobs')->count() === 2;
            }
        });
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0, '--queue' => 'conflicts'])->assertSuccessful();

        $this->assertTrue($queuedWhileProcessing);
        $this->assertDatabaseCount('jobs', 1);
    }

    #[DataProvider('ways')]
    public function test_queues_detection_after_every_successful_import(string $way): void
    {
        Queue::fake();
        Http::fake([self::URL => Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122')))]);

        $this->sync($way);
        // Past the unique lock of the first job, which the fake never processes.
        $this->travel(901)->seconds();
        // This one changes nothing.
        $this->sync($way);

        Queue::assertPushed(DetectConflicts::class, 2);
        Queue::assertPushed(
            DetectConflicts::class,
            fn (DetectConflicts $job): bool => $job->propertyId === $this->property->id,
        );
    }

    #[DataProvider('ways')]
    public function test_queues_no_detection_after_a_failed_import(string $way): void
    {
        Queue::fake();
        Http::fake([self::URL => Http::response('', 404)]);

        $this->sync($way);

        Queue::assertNotPushed(DetectConflicts::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ways(): array
    {
        return ['job' => ['job'], 'command' => ['command']];
    }

    public function test_a_sync_succeeds_when_detection_cannot_be_queued(): void
    {
        config(['queue.default' => 'database']);
        Http::fake([self::URL => Http::response(self::calendar())]);
        $insert = 'insert into '.DB::getQueryGrammar()->wrapTable('jobs');
        DB::beforeExecuting(function (string $query) use ($insert): void {
            if (str_starts_with($query, $insert)) {
                throw new RuntimeException('url-marker');
            }
        });
        $this->first->update(['last_error' => 'Old.']);

        app(FeedSynchronizer::class)->sync($this->first);

        // The note of a successful import of an empty calendar, not a failure.
        $note = 'The calendar has no events, so no bookings were cancelled.';
        $this->assertSame($note, $this->first->fresh()->last_error);
        $this->assertNotNull($this->first->fresh()->last_synced_at);
        $this->assertCount(2, $this->logged);
        $this->assertSame('Queuing conflict detection failed.', $this->logged[0]->message);
        $this->assertSame(['feed_id', 'exception', 'file', 'line'], array_keys($this->logged[0]->context));
        $this->assertStringNotContainsString('url-marker', var_export($this->logged[0]->context, true));
        $this->assertSame('Feed sync finished.', $this->logged[1]->message);
        $this->assertSame('imported', $this->logged[1]->context['result']);
        $this->assertStringNotContainsString('url-marker', var_export($this->logged[1]->context, true));
    }

    public function test_the_next_sync_makes_good_a_failed_detection(): void
    {
        $this->booking($this->second, '2027-01-21', '2027-01-25');
        Http::fake([self::URL => Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270123')))]);
        $insert = 'insert into '.DB::getQueryGrammar()->wrapTable('conflicts');
        $failing = true;
        DB::beforeExecuting(function (string $query) use ($insert, &$failing): void {
            if ($failing && str_starts_with($query, $insert)) {
                throw new RuntimeException('Detection failed.');
            }
        });

        app(FeedSynchronizer::class)->sync($this->first);

        $this->assertDatabaseCount('conflicts', 0);
        $this->assertNull($this->first->fresh()->last_error);
        $failing = false;
        app(FeedSynchronizer::class)->sync($this->first);
        $this->assertDatabaseCount('conflicts', 1);
    }

    public function test_records_exactly_the_cap_without_a_warning(): void
    {
        $this->overlaps(1000);

        $this->detect();

        $this->assertDatabaseCount('conflicts', 1000);
        $this->assertSame([], $this->logged);
    }

    public function test_stops_at_the_cap_with_a_warning_and_records_the_rest_once_some_resolve(): void
    {
        $nights = $this->overlaps(1002);

        $this->detect();
        $this->detect();

        $this->assertDatabaseCount('conflicts', 1000);
        $this->assertCount(2, $this->logged);
        $this->assertSame('warning', $this->logged[0]->level);
        $this->assertSame(['property_id' => $this->property->id], $this->logged[0]->context);

        Booking::query()->whereKey([$nights[0], $nights[1]])->update(['cancelled_at' => now()]);
        $this->logged = [];
        $this->detect();

        $this->assertSame(1000, Conflict::query()->whereNull('resolved_at')->count());
        $this->assertDatabaseCount('conflicts', 1002);
        $this->assertSame([], $this->logged);
    }

    public function test_above_the_cap_judges_stored_conflicts_that_the_search_does_not_reach(): void
    {
        $nights = $this->overlaps(1005);
        $long = Booking::query()->where('feed_id', $this->first->id)->value('id');
        $last = Conflict::factory()->create(['booking_a_id' => $long, 'booking_b_id' => $nights[1004]]);
        $cancelled = Conflict::factory()->create(['booking_a_id' => $long, 'booking_b_id' => $nights[1003]]);
        Booking::query()->whereKey($nights[1003])->update(['cancelled_at' => now()]);

        $this->detect();

        $this->assertNull($last->fresh()->resolved_at);
        $this->assertNotNull($cancelled->fresh()->resolved_at);
        $this->assertSame(1000, Conflict::query()->whereNull('resolved_at')->count());
    }

    public function test_above_the_booking_limit_only_resolves_conflicts_that_no_longer_hold(): void
    {
        $this->fill(10001);
        // Dated after the filler, so these sort after the first 10,001 rows.
        $valid = $this->conflict(
            $this->booking($this->first, '2029-02-01', '2029-02-05'),
            $this->booking($this->second, '2029-02-03', '2029-02-08'),
        );
        $stale = $this->conflict(
            $this->booking($this->first, '2029-03-01', '2029-03-05'),
            $this->booking($this->second, '2029-03-05', '2029-03-08'),
        );
        // Both pairs overlap, but one stay is cancelled and another has ended.
        $cancelled = $this->conflict(
            $this->booking($this->first, '2029-06-01', '2029-06-05'),
            $this->booking($this->second, '2029-06-03', '2029-06-08'),
        );
        $cancelled->bookingA->update(['cancelled_at' => now()]);
        $ended = $this->conflict(
            $this->booking($this->first, '2027-01-01', '2027-01-05'),
            $this->booking($this->second, '2027-01-03', '2027-01-08'),
        );
        $resolved = $this->conflict(
            $this->booking($this->first, '2029-04-01', '2029-04-05'),
            $this->booking($this->second, '2029-04-03', '2029-04-08'),
        );
        $resolved->update(['resolved_at' => now()->subDay()]);
        // A new overlap.
        $this->booking($this->first, '2029-05-01', '2029-05-05');
        $this->booking($this->second, '2029-05-03', '2029-05-08');
        $loads = [];
        DB::listen(function ($query) use (&$loads): void {
            if (str_contains($query->sql, 'starts_on')) {
                $loads[] = $query->sql;
            }
        });

        $this->detect();

        $this->assertDatabaseCount('conflicts', 5);
        $this->assertNull($valid->fresh()->resolved_at);
        $this->assertNotNull($stale->fresh()->resolved_at);
        $this->assertNotNull($cancelled->fresh()->resolved_at);
        $this->assertNotNull($ended->fresh()->resolved_at);
        $this->assertSame('2027-01-09 12:00:00', $resolved->fresh()->resolved_at->toDateTimeString());
        // The bookings are loaded once, and only by ID.
        $this->assertCount(1, $loads);
        $this->assertMatchesRegularExpression('/.id. in \(/', $loads[0]);
        $this->assertCount(1, $this->logged);
        $this->assertSame('warning', $this->logged[0]->level);
        $this->assertSame(
            'A property has too many upcoming bookings to search for conflicts.',
            $this->logged[0]->message,
        );
        $this->assertSame(['property_id' => $this->property->id], $this->logged[0]->context);
    }

    public function test_searches_a_property_with_exactly_the_booking_limit(): void
    {
        $this->fill(9998);
        $this->booking($this->first, '2029-02-01', '2029-02-05');
        $this->booking($this->second, '2029-02-03', '2029-02-08');
        // Cancelled and past stays do not count.
        $this->booking($this->first, '2029-03-01', '2029-03-05')->update(['cancelled_at' => now()]);
        $this->booking($this->first, '2027-01-01', '2027-01-05');

        $this->detect();

        $this->assertDatabaseCount('conflicts', 1);
        $this->assertSame([], $this->logged);
    }

    public function test_does_not_search_a_property_one_over_the_booking_limit(): void
    {
        $this->fill(9999);
        $this->booking($this->first, '2029-02-01', '2029-02-05');
        $this->booking($this->second, '2029-02-03', '2029-02-08');

        $this->detect();

        $this->assertDatabaseCount('conflicts', 0);
        $this->assertSame('warning', $this->logged[0]->level);
    }

    #[DataProvider('sentStates')]
    public function test_removing_old_bookings_between_detections_keeps_a_conflict_as_it_was(bool $emailed): void
    {
        $booking = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        $old = Conflict::query()->sole();
        $old->update(['notified_at' => $emailed ? now() : null]);
        // Cancelled, with later checkouts, so that the conflict's booking is first in line to go.
        $rows = [];

        for ($index = 0; $index < 10000; $index++) {
            $rows[] = [
                'feed_id' => $this->first->id,
                'uid' => "filler-{$index}@example.test",
                'starts_on' => '2027-12-01',
                'ends_on' => '2027-12-02',
                'cancelled_at' => now(),
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Booking::query()->insert($chunk);
        }

        foreach (['a', 'b', 'c'] as $uid) {
            $this->travel(1)->hours();
            app(FeedImporter::class)->import($this->first, self::calendar(
                self::stay("{$uid}@example.test", '20270201', '20270205'),
            ));
        }

        $this->assertModelExists($booking);
        // The booking of the conflict stays, and the bookings of the later rotations are gone again.
        $this->assertSame(10000, $this->first->bookings()->whereNotNull('cancelled_at')->count());

        $this->detect();

        $new = $this->openConflict();
        $this->assertNotSame($old->id, $new->id);
        $this->assertEquals($old->notified_at, $new->notified_at);
        $this->assertEquals($old->updated_at, $new->updated_at);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function sentStates(): array
    {
        return ['emailed' => [true], 'not sent yet' => [false]];
    }

    public function test_finds_other_overlaps_next_to_stays_with_identical_dates(): void
    {
        $third = Feed::factory()->for($this->property)->create();
        $a = $this->booking($this->first, '2027-02-01', '2027-02-05');
        $b = $this->booking($this->second, '2027-02-01', '2027-02-05');
        $c = $this->booking($third, '2027-02-01', '2027-02-06');
        $d = $this->booking($this->first, '2027-02-03', '2027-02-08');

        $this->detect();

        $pairs = Conflict::query()->get()
            ->map(fn (Conflict $conflict): string => "{$conflict->booking_a_id}:{$conflict->booking_b_id}")
            ->sort()
            ->values()
            ->all();
        $this->assertSame(
            ["{$a->id}:{$c->id}", "{$b->id}:{$c->id}", "{$b->id}:{$d->id}", "{$c->id}:{$d->id}"],
            $pairs,
        );
    }

    public function test_at_the_cap_a_resolved_pair_that_overlaps_again_stays_resolved(): void
    {
        $this->overlaps(1000);
        $this->detect();
        $resolved = $this->conflict(
            $this->booking($this->first, '2029-02-01', '2029-02-05'),
            $this->booking($this->second, '2029-02-03', '2029-02-08'),
        );
        $resolved->update(['resolved_at' => now()]);

        $this->detect();

        $this->assertNotNull($resolved->fresh()->resolved_at);
        $this->assertSame(1000, Conflict::query()->whereNull('resolved_at')->count());
    }

    public function test_records_the_cap_and_warns_for_one_pair_over_it(): void
    {
        $this->overlaps(1001);

        $this->detect();

        $this->assertDatabaseCount('conflicts', 1000);
        $this->assertCount(1, $this->logged);
        $this->assertSame('A property has too many conflicts to record them all.', $this->logged[0]->message);
        $this->assertSame(['property_id' => $this->property->id], $this->logged[0]->context);
    }

    public function test_finds_the_known_overlaps_between_two_large_feeds(): void
    {
        $start = CarbonImmutable::parse('2027-02-01');
        $first = $second = [];

        for ($index = 0; $index < 2000; $index++) {
            $day = $start->addDays($index * 3);
            $first[] = [$day, $day->addDay()];
            // Back to back with the first feed, except for every hundredth stay.
            $second[] = $index % 100 === 0 ? [$day, $day->addDays(2)] : [$day->addDay(), $day->addDays(2)];
        }

        $this->insertBookings($this->first, $first);
        $this->insertBookings($this->second, $second);

        $this->detect();

        $this->assertDatabaseCount('conflicts', 20);
    }

    #[DataProvider('owners')]
    public function test_deleting_a_feed_or_property_removes_its_conflicts(string $owner): void
    {
        $this->booking($this->first, '2027-02-01', '2027-02-05');
        $this->booking($this->second, '2027-02-03', '2027-02-08');
        $this->detect();
        $other = Conflict::factory()->create();

        $owner === 'feed' ? $this->second->delete() : $this->property->delete();

        $this->assertSame([$other->id], Conflict::query()->pluck('id')->all());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function owners(): array
    {
        return ['feed' => ['feed'], 'property' => ['property']];
    }

    public function test_marks_a_property_over_the_booking_limit_until_it_is_back_under(): void
    {
        $this->fill(10000);
        $this->detect();
        $this->assertNull($this->property->fresh()->checks_paused_at);

        $extra = $this->booking($this->first, '2029-02-01', '2029-02-05');
        $this->detect();
        $pausedAt = now()->toDateTimeString();
        $this->assertSame($pausedAt, $this->property->fresh()->checks_paused_at?->toDateTimeString());

        $this->property->forceFill(['checks_paused_notified_at' => now()])->save();
        $this->travel(1)->hours();
        $this->detect();
        $this->assertSame($pausedAt, $this->property->fresh()->checks_paused_at?->toDateTimeString());
        $this->assertNotNull($this->property->fresh()->checks_paused_notified_at);

        $extra->update(['cancelled_at' => now()]);
        $this->detect();
        $this->assertNull($this->property->fresh()->checks_paused_at);
        $this->assertNull($this->property->fresh()->checks_paused_notified_at);

        $extra->update(['cancelled_at' => null]);
        $this->travel(1)->hours();
        $this->detect();
        $this->assertSame(now()->toDateTimeString(), $this->property->fresh()->checks_paused_at?->toDateTimeString());
        $this->assertNull($this->property->fresh()->checks_paused_notified_at);
    }

    private function detect(): void
    {
        app(ConflictDetector::class)->detect($this->property->id);
    }

    private function openConflict(): Conflict
    {
        return Conflict::query()->whereNull('resolved_at')->sole();
    }

    /**
     * What an import does when an event's ID changes: the stored booking is cancelled and one with
     * the same dates is created.
     */
    private function replace(Booking $booking): Booking
    {
        $booking->update(['cancelled_at' => now()]);

        return $this->booking($booking->feed, $booking->starts_on->toDateString(), $booking->ends_on->toDateString());
    }

    private function sync(string $way): void
    {
        if ($way === 'job') {
            app()->call((new SyncFeed($this->first->id))->withFakeQueueInteractions()->handle(...));

            return;
        }

        $this->artisan('feed:sync', ['feed' => (string) $this->first->id])->run();
    }

    private function booking(Feed $feed, string $startsOn, string $endsOn): Booking
    {
        return Booking::factory()->for($feed)->create(['starts_on' => $startsOn, 'ends_on' => $endsOn]);
    }

    private function conflict(Booking $a, Booking $b): Conflict
    {
        return Conflict::factory()->create(['booking_a_id' => $a->id, 'booking_b_id' => $b->id]);
    }

    /**
     * That many stays with the same dates in one feed, so none of them conflict.
     */
    private function fill(int $count): void
    {
        $day = CarbonImmutable::parse('2028-02-01');

        $this->insertBookings(
            Feed::factory()->for($this->property)->create(),
            array_fill(0, $count, [$day, $day->addDay()]),
        );
    }

    /**
     * One long stay in the first feed, and that many one-night stays inside it in the second.
     *
     * @return list<int> the IDs of the one-night stays, by date
     */
    private function overlaps(int $count): array
    {
        $start = CarbonImmutable::parse('2027-02-01');
        $nights = [];

        for ($index = 0; $index < $count; $index++) {
            $nights[] = [$start->addDays($index), $start->addDays($index + 1)];
        }

        $this->insertBookings($this->first, [[$start, $start->addDays($count)]]);
        $this->insertBookings($this->second, $nights);

        return Booking::query()->where('feed_id', $this->second->id)->orderBy('starts_on')->pluck('id')->all();
    }

    /**
     * @param  list<array{CarbonImmutable, CarbonImmutable}>  $stays
     */
    private function insertBookings(Feed $feed, array $stays): void
    {
        $rows = [];

        foreach ($stays as $index => [$startsOn, $endsOn]) {
            $rows[] = [
                'feed_id' => $feed->id,
                'uid' => "{$index}@example.test",
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Booking::query()->insert($chunk);
        }
    }
}

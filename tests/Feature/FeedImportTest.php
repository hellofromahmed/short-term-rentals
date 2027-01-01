<?php

namespace Tests\Feature;

use App\Ical\FeedImporter;
use App\Ical\FeedImportException;
use App\Ical\ImportResult;
use App\Jobs\DetectConflicts;
use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use ArrayObject;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\BuildsCalendars;
use Tests\TestCase;

class FeedImportTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

    private const OVER_LIMIT_MESSAGE = 'The feed would have more than 4,000 upcoming bookings, '
        .'so nothing was imported.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 12:00:00');
    }

    public function test_imports_both_fixtures(): void
    {
        $airbnb = $this->feed();
        $booking = $this->feed();

        $this->import($airbnb, file_get_contents(base_path('tests/Fixtures/ical/airbnb.ics')));
        $result = $this->import($booking, file_get_contents(base_path('tests/Fixtures/ical/booking.ics')));

        $this->assertSame([
            ['1418fb94e984-0001@example.test', '2027-01-20', '2027-01-23'],
            ['1418fb94e984-0002@example.test', '2027-02-01', '2027-02-02'],
        ], $this->stays($airbnb));
        $this->assertSame([
            ['fake-booking-0001@example.test', '2027-03-05', '2027-03-09'],
            ['fake-booking-0002@example.test', '2027-03-09', '2027-03-12'],
        ], $this->stays($booking));
        $this->assertEquals(new ImportResult(2, 0, 0, 0, 0, false), $result);
        $this->assertNull($booking->last_error);
        $this->assertSame('2027-01-10 12:00:00', $booking->last_synced_at->toDateTimeString());
    }

    public function test_a_second_import_changes_no_booking(): void
    {
        $feed = $this->feed();
        $contents = self::calendar(
            self::stay('a@example.test', '20270120', '20270122'),
            self::stay('12345', '20270201', '20270203'),
            self::stay('0', '20270205', '20270207'),
            self::stay('skipped@example.test', '20270210', '20270210'),
            self::stay('cancelled@example.test', '20270220', '20270222', 'STATUS:CANCELLED'),
        );
        Booking::factory()->for($feed)->create(['uid' => 'cancelled@example.test']);
        Booking::factory()->for($feed)->create(['uid' => 'skipped@example.test']);
        $this->import($feed, $contents);
        $before = $this->rows();
        $this->travel(1)->days();

        $result = $this->import($feed, $contents);

        $this->assertEquals(new ImportResult(0, 0, 0, 0, 1, false), $result);
        $this->assertSame($before, $this->rows());
        $this->assertSame('2027-01-11 12:00:00', $feed->last_synced_at->toDateTimeString());
    }

    public function test_changed_dates_update_the_same_booking(): void
    {
        $feed = $this->feed();
        $booking = $this->booking($feed, 'a@example.test', '2027-01-20', '2027-01-22');

        $result = $this->import($feed, self::calendar(self::stay('a@example.test', '20270121', '20270125')));

        $this->assertEquals(new ImportResult(0, 1, 0, 0, 0, false), $result);
        $this->assertSame([['a@example.test', '2027-01-21', '2027-01-25']], $this->stays($feed));
        $this->assertModelExists($booking);
    }

    public function test_cancels_once_including_past_bookings_and_never_creates_a_cancelled_one(): void
    {
        $feed = $this->feed();
        $past = $this->booking($feed, 'past@example.test', '2026-01-01', '2026-01-03');
        $future = $this->booking($feed, 'future@example.test', '2027-02-01', '2027-02-03');
        $contents = self::calendar(
            self::vevent('UID:past@example.test', 'STATUS:CANCELLED'),
            self::stay('future@example.test', '20270301', '20270302', 'STATUS:cancelled'),
            self::stay('unknown@example.test', '20270301', '20270302', 'STATUS:CANCELLED'),
        );

        $first = $this->import($feed, $contents);
        $this->travel(1)->days();
        $second = $this->import($feed, $contents);

        $this->assertSame([2, 0], [$first->cancelled, $second->cancelled]);
        $this->assertSame(2, Booking::count());
        $this->assertSame('2027-01-10 12:00:00', $past->fresh()->cancelled_at->toDateTimeString());
        $this->assertSame('2027-02-01', $future->fresh()->starts_on->toDateString());
    }

    public function test_an_active_event_reactivates_a_cancelled_booking(): void
    {
        $feed = $this->feed();
        $booking = $this->booking($feed, 'a@example.test', '2027-01-20', '2027-01-22', now()->subDay());

        $result = $this->import($feed, self::calendar(self::stay('a@example.test', '20270201', '20270203')));

        $this->assertEquals(new ImportResult(0, 0, 0, 1, 0, false), $result);
        $this->assertNull($booking->fresh()->cancelled_at);
        $this->assertSame([['a@example.test', '2027-02-01', '2027-02-03']], $this->stays($feed));
    }

    public function test_cancels_absent_bookings_that_end_after_today_in_the_property_timezone(): void
    {
        $feed = $this->feed('Pacific/Auckland');
        $yesterday = $this->booking($feed, 'a@example.test', '2027-01-08', '2027-01-10');
        $today = $this->booking($feed, 'b@example.test', '2027-01-08', '2027-01-11');
        $tomorrow = $this->booking($feed, 'c@example.test', '2027-01-08', '2027-01-12');
        $already = $this->booking($feed, 'd@example.test', '2027-02-01', '2027-02-03', now()->subDay());

        $result = $this->import($feed, self::calendar(self::stay('e@example.test', '20270301', '20270302')));

        $this->assertSame(1, $result->cancelled);
        $this->assertNull($yesterday->fresh()->cancelled_at);
        $this->assertNull($today->fresh()->cancelled_at);
        $this->assertNotNull($tomorrow->fresh()->cancelled_at);
        $this->assertSame('2027-01-09 12:00:00', $already->fresh()->cancelled_at->toDateTimeString());
    }

    #[DataProvider('calendarsWithoutEvents')]
    public function test_a_calendar_without_events_cancels_nothing(string $contents): void
    {
        $feed = $this->feed();
        $this->booking($feed, 'a@example.test', '2027-01-20', '2027-01-22');
        $before = $this->rows();

        $result = $this->import($feed, $contents);

        $this->assertSame($before, $this->rows());
        $this->assertTrue($result->absenceCheckSuppressed);
        $this->assertSame('The calendar has no events, so no bookings were cancelled.', $feed->last_error);
        $this->assertNotNull($feed->last_synced_at);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function calendarsWithoutEvents(): array
    {
        return [
            'nothing' => [self::calendar()],
            'only a timezone' => [self::calendar("BEGIN:VTIMEZONE\nTZID:Europe/Athens\nEND:VTIMEZONE")],
        ];
    }

    public function test_an_event_without_a_usable_uid_stops_cancelling_absent_bookings(): void
    {
        $feed = $this->feed();
        $absent = $this->booking($feed, 'absent@example.test', '2027-02-01', '2027-02-03');
        $explicit = $this->booking($feed, 'explicit@example.test', '2027-03-01', '2027-03-03');

        $result = $this->import($feed, self::calendar(
            self::vevent('DTSTART;VALUE=DATE:20270120'),
            self::stay('good@example.test', '20270120', '20270122'),
            self::vevent('UID:explicit@example.test', 'STATUS:CANCELLED'),
        ));

        $this->assertEquals(new ImportResult(1, 0, 1, 0, 1, true), $result);
        $this->assertNull($absent->fresh()->cancelled_at);
        $this->assertNotNull($explicit->fresh()->cancelled_at);
        $this->assertSame(
            'Skipped events: 1 without a usable ID. '
                .'Removed bookings were not cancelled because of events without a usable ID.',
            $feed->last_error,
        );
    }

    public function test_an_over_long_uid_does_not_stop_cancelling_absent_bookings(): void
    {
        $feed = $this->feed();
        $absent = $this->booking($feed, 'absent@example.test', '2027-02-01', '2027-02-03');

        $result = $this->import($feed, self::calendar(self::stay(str_repeat('a', 513), '20270120', '20270122')));

        $this->assertEquals(new ImportResult(0, 0, 1, 0, 1, false), $result);
        $this->assertNotNull($absent->fresh()->cancelled_at);
        $this->assertSame('Skipped events: 1 with an ID over 512 bytes.', $feed->last_error);
    }

    public function test_skipped_events_keep_their_stored_bookings(): void
    {
        $feed = $this->feed();

        foreach (['bad', 'far', 'mixed', 'recurring', 'conflicting'] as $uid) {
            $this->booking($feed, "{$uid}@example.test", '2027-01-20', '2027-01-22');
        }

        $before = $this->rows();

        $result = $this->import($feed, self::calendar(
            self::stay('bad@example.test', '20270230', '20270302'),
            self::stay('far@example.test', '21010101', '21010102'),
            self::vevent('UID:mixed@example.test', 'DTSTART;VALUE=DATE:20270201', 'DTEND:20270203T100000'),
            self::stay('recurring@example.test', '20270201', '20270202', 'RRULE:FREQ=DAILY'),
            self::stay('conflicting@example.test', '20270201', '20270202'),
            self::stay('conflicting@example.test', '20270203', '20270204'),
        ));

        $this->assertEquals(new ImportResult(0, 0, 0, 0, 6, false), $result);
        $this->assertSame($before, $this->rows());
        $this->assertSame(
            'Skipped events: 3 with unusable dates, 1 recurring, 2 sharing an ID but not dates.',
            $feed->last_error,
        );
    }

    public function test_warns_about_an_unknown_timezone(): void
    {
        $feed = $this->feed();

        $this->import($feed, self::calendar(
            self::vevent('UID:a@example.test', 'DTSTART;TZID=Mars/Base:20270120T120000'),
        ));

        $this->assertSame(
            'Events read in the property timezone because theirs is unknown: 1.',
            $feed->last_error,
        );
    }

    public function test_leaves_another_feed_with_the_same_uid_alone(): void
    {
        $feed = $this->feed();
        $other = $this->feed();
        $booking = $this->booking($other, 'a@example.test', '2027-02-01', '2027-02-03');

        $this->import($feed, self::calendar(self::stay('a@example.test', '20270301', '20270302')));
        $this->import($feed, self::calendar(self::stay('b@example.test', '20270301', '20270302')));

        $this->assertSame([['a@example.test', '2027-02-01', '2027-02-03']], $this->stays($other));
        $this->assertNull($booking->fresh()->cancelled_at);
    }

    #[DataProvider('feedsThatThrow')]
    public function test_a_broken_feed_or_property_writes_nothing(
        string $contents,
        string $timezone = 'Europe/Athens',
    ): void {
        $feed = $this->feed($timezone);
        $feed->update(['last_error' => 'Earlier message.']);
        $this->booking($feed, 'a@example.test', '2027-02-01', '2027-02-03');
        $before = $this->rows();

        try {
            $this->import($feed, $contents);
            $this->fail('The feed was accepted.');
        } catch (FeedImportException $exception) {
            $this->assertFalse($exception->isDatabaseFailure());
        }

        $this->assertSame($before, $this->rows());
        $this->assertSame('Earlier message.', $feed->fresh()->last_error);
        $this->assertNull($feed->fresh()->last_synced_at);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function feedsThatThrow(): array
    {
        $event = self::stay('b@example.test', '20270301', '20270302');

        return [
            'empty' => [''],
            'truncated' => ["BEGIN:VCALENDAR\n{$event}\n"],
            'garbage line' => [self::calendar('garbage here', $event)],
            'wrapped event' => [self::calendar("BEGIN:X-WRAP\n{$event}\nEND:X-WRAP")],
            'invalid property timezone' => [self::calendar($event), 'Mars/Base'],
        ];
    }

    public function test_a_failure_partway_rolls_everything_back(): void
    {
        $feed = $this->feed();
        $saved = 0;
        Booking::creating(function () use (&$saved): void {
            if (++$saved === 2) {
                throw new RuntimeException('Second save failed.');
            }
        });

        try {
            $this->import($feed, self::calendar(
                self::stay('a@example.test', '20270120', '20270122'),
                self::stay('b@example.test', '20270201', '20270202'),
            ));
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException) {
            $this->assertSame(0, Booking::count());
            $this->assertNull($feed->fresh()->last_synced_at);
        }
    }

    public function test_a_database_failure_is_reported_without_sql_or_uid(): void
    {
        $feed = $this->feed();
        $saved = 0;
        Booking::creating(function () use (&$saved): void {
            if (++$saved === 2) {
                DB::table('no_such_table')->insert(['uid' => 'secret-marker@example.test']);
            }
        });

        try {
            $this->import($feed, self::calendar(
                self::stay('a@example.test', '20270120', '20270122'),
                self::stay('secret-marker@example.test', '20270201', '20270202'),
            ));
            $this->fail('The failure was swallowed.');
        } catch (FeedImportException $exception) {
            $this->assertTrue($exception->isDatabaseFailure());
            $this->assertMatchesRegularExpression(
                '/^The database could not save the feed \(SQLSTATE [0-9A-Z]{5}\)\.\z/',
                $exception->getMessage(),
            );
            $this->assertNull($exception->getPrevious());
            $this->assertNotInstanceOf(QueryException::class, $exception);
            $this->assertStringNotContainsString('secret-marker', (string) $exception);
        }

        $this->assertSame(0, Booking::count());
        $this->assertNull($feed->fresh()->last_synced_at);
    }

    public function test_feed_text_stays_out_of_the_result_and_last_error(): void
    {
        $feed = $this->feed();

        $result = $this->import($feed, self::calendar(
            self::vevent(
                'UID:secret-marker@example.test',
                'SUMMARY:secret-marker',
                'DTSTART;TZID=secret-marker:20270120T120000',
            ),
            self::stay('secret-marker-2@example.test', '20270230', '20270302', 'DESCRIPTION:secret-marker'),
        ));

        $this->assertStringNotContainsString('secret-marker', json_encode($result).$feed->last_error);
    }

    public function test_an_import_leaving_over_4000_upcoming_bookings_changes_nothing(): void
    {
        $feed = $this->feed();
        $feed->update(['last_synced_at' => '2027-01-09 12:00:00']);
        $this->fill($feed, 3998);
        $this->booking($feed, 'moved@example.test', '2027-03-01', '2027-03-03');
        $this->booking($feed, 'cancelled@example.test', '2027-03-05', '2027-03-07');
        $before = $this->rows();

        try {
            // One cancelled and two new: 4,001.
            $this->import($feed, self::calendar(
                self::stay('moved@example.test', '20270302', '20270304'),
                self::stay('cancelled@example.test', '20270305', '20270307', 'STATUS:CANCELLED'),
                self::stay('new-1@example.test', '20270401', '20270402'),
                self::stay('new-2@example.test', '20270403', '20270404'),
                self::vevent('DTSTART;VALUE=DATE:20270501'),
            ));
            $this->fail('The feed was accepted.');
        } catch (FeedImportException $exception) {
            $this->assertSame(self::OVER_LIMIT_MESSAGE, $exception->getMessage());
            $this->assertFalse($exception->isRetryable());
        }

        $this->assertSame($before, $this->rows());
        $this->assertSame('2027-01-09 12:00:00', $feed->fresh()->last_synced_at->toDateTimeString());
    }

    public function test_an_import_leaving_exactly_4000_upcoming_bookings_succeeds(): void
    {
        $feed = $this->feed();
        $this->fill($feed, 3999);
        $this->booking($feed, 'cancelled@example.test', '2027-03-05', '2027-03-07');

        // At the limit already: one added, one cancelled.
        $result = $this->import($feed, self::calendar(
            self::stay('cancelled@example.test', '20270305', '20270307', 'STATUS:CANCELLED'),
            self::stay('new@example.test', '20270401', '20270402'),
            self::vevent('DTSTART;VALUE=DATE:20270501'),
        ));

        $this->assertSame([1, 1], [$result->created, $result->cancelled]);
        $this->assertSame(4000, $this->upcoming($feed));
        $this->assertNotNull($feed->last_synced_at);
    }

    public function test_a_reactivation_counts_towards_the_limit(): void
    {
        $feed = $this->feed();
        $this->fill($feed, 4000);
        $booking = $this->booking($feed, 'back@example.test', '2027-03-05', '2027-03-07', now()->subDay());

        try {
            $this->import($feed, self::calendar(
                self::stay('back@example.test', '20270305', '20270307'),
                self::vevent('DTSTART;VALUE=DATE:20270501'),
            ));
            $this->fail('The feed was accepted.');
        } catch (FeedImportException $exception) {
            $this->assertSame(self::OVER_LIMIT_MESSAGE, $exception->getMessage());
        }

        $this->assertNotNull($booking->fresh()->cancelled_at);
    }

    public function test_a_feed_stored_over_the_limit_recovers_with_a_smaller_calendar(): void
    {
        $feed = $this->feed();
        $this->fill($feed, 4500);

        $result = $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertSame(4500, $result->cancelled);
        $this->assertSame(1, $this->upcoming($feed));
    }

    public function test_past_and_cancelled_bookings_do_not_count_towards_the_limit(): void
    {
        // Already 11 January there, so a stay checking out on that day is past.
        $feed = $this->feed('Pacific/Auckland');
        $this->fill($feed, 3999);
        $this->fill($feed, 10, '2027-01-08', '2027-01-11', prefix: 'past');
        $this->fill($feed, 10, cancelledAt: '2027-01-09 12:00:00', prefix: 'cancelled');

        $result = $this->import($feed, self::calendar(
            self::stay('new@example.test', '20270401', '20270402'),
            self::vevent('DTSTART;VALUE=DATE:20270501'),
        ));

        $this->assertSame(1, $result->created);
        $this->assertSame(4020, $feed->bookings()->count());
    }

    public function test_repeated_new_ids_never_leave_more_than_4000_upcoming_bookings(): void
    {
        $feed = $this->feed();
        $counts = [];

        foreach (['a', 'b', 'c'] as $round) {
            $events = [self::vevent('DTSTART;VALUE=DATE:20270501')];

            for ($index = 0; $index < 1999; $index++) {
                $events[] = self::stay("{$round}-{$index}@example.test", '20270401', '20270402');
            }

            try {
                $this->import($feed, self::calendar(...$events));
            } catch (FeedImportException $exception) {
                $this->assertSame(self::OVER_LIMIT_MESSAGE, $exception->getMessage());
            }

            $counts[] = $this->upcoming($feed);
        }

        $this->assertSame([1999, 3998, 3998], $counts);
    }

    public function test_an_over_limit_feed_leaves_other_feeds_syncing_and_queues_no_detection(): void
    {
        Queue::fake();
        $full = $this->feed();
        $other = $this->feed();
        $this->fill($full, 4000);
        Http::preventStrayRequests();
        Http::fake([
            $full->url => Http::response(self::calendar(
                self::stay('new@example.test', '20270401', '20270402'),
                self::vevent('DTSTART;VALUE=DATE:20270501'),
            )),
            $other->url => Http::response(self::calendar(self::stay('new@example.test', '20270401', '20270402'))),
        ]);

        $this->artisan('feed:sync')->assertFailed();

        $this->assertSame(self::OVER_LIMIT_MESSAGE, $full->fresh()->last_error);
        $this->assertNull($full->fresh()->last_synced_at);
        $this->assertSame(1, $this->upcoming($other));
        Queue::assertPushed(DetectConflicts::class, 1);
        Queue::assertPushed(
            DetectConflicts::class,
            fn (DetectConflicts $job): bool => $job->propertyId === $other->property_id,
        );
    }

    public function test_past_events_with_new_ids_leave_at_most_10000_old_bookings(): void
    {
        $feed = $this->feed();
        $this->fillPast($feed, 9000);
        $counts = [];

        foreach (['a', 'b'] as $round) {
            $events = [];

            for ($index = 0; $index < 1999; $index++) {
                $events[] = self::stay("{$round}-{$index}@example.test", '20261201', '20261202');
            }

            $this->import($feed, self::calendar(...$events));
            $counts[] = $feed->bookings()->count();
        }

        $this->assertSame([10000, 10000], $counts);
        $this->assertSame(1999, $feed->bookings()->where('uid', 'like', 'b-%')->count());
    }

    public function test_upcoming_events_with_new_ids_cap_cancelled_bookings_and_keep_active_ones(): void
    {
        $feed = $this->feed();
        $this->fill($feed, 9999, cancelledAt: '2027-01-09 12:00:00');

        foreach (['a', 'b', 'c'] as $round) {
            $this->import($feed, self::calendar(
                self::stay("{$round}-1@example.test", '20270401', '20270402'),
                self::stay("{$round}-2@example.test", '20270403', '20270404'),
            ));
        }

        $this->assertSame(10000, $feed->bookings()->whereNotNull('cancelled_at')->count());
        $this->assertSame(2, $this->upcoming($feed));
        $this->assertSame(10002, $feed->bookings()->count());
    }

    #[DataProvider('oldBookingCounts')]
    public function test_removes_only_what_is_over_10000_old_bookings(int $old, int $left): void
    {
        // With microseconds, which the stored `last_synced_at` does not keep.
        $this->travelTo('2027-01-10 12:00:00.654321');
        $feed = $this->feed();
        $this->fillPast($feed, $old);

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertSame($left + 1, $feed->bookings()->count());
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function oldBookingCounts(): array
    {
        return [
            'at the limit' => [10000, 10000],
            'one over' => [10001, 10000],
        ];
    }

    public function test_removes_cancelled_before_past_and_the_earliest_checkout_first(): void
    {
        $feed = $this->feed();
        $pastOldest = $this->booking($feed, 'past-oldest@example.test', '2025-01-01', '2025-01-03');
        $pastNext = $this->booking($feed, 'past-next@example.test', '2025-02-01', '2025-02-03');
        $cancelledLate = $this->booking($feed, 'late@example.test', '2027-05-01', '2027-05-03', now()->subDay());
        $cancelledEarly = $this->booking($feed, 'early@example.test', '2027-04-01', '2027-04-03', now()->subDay());
        $this->fillPast($feed, 9997);
        $calendar = self::calendar(self::stay('new@example.test', '20270401', '20270402'));
        $all = [$pastOldest, $pastNext, $cancelledLate, $cancelledEarly];
        $remaining = fn (): array => array_values(array_filter(
            array_map(fn (Booking $booking): ?string => $booking->fresh()?->uid, $all),
        ));

        $this->import($feed, $calendar);
        $this->assertSame(
            ['past-oldest@example.test', 'past-next@example.test', 'late@example.test'],
            $remaining(),
        );

        $this->fillPast($feed, 1, 'more');
        $this->import($feed, $calendar);
        $this->assertSame(['past-oldest@example.test', 'past-next@example.test'], $remaining());

        $this->fillPast($feed, 1, 'most');
        $this->import($feed, $calendar);
        $this->assertSame(['past-next@example.test'], $remaining());
    }

    public function test_a_checkout_today_in_the_property_timezone_is_old(): void
    {
        // Already 11 January there.
        $feed = $this->feed('Pacific/Auckland');
        $this->fillPast($feed, 10000);
        $this->booking($feed, 'today@example.test', '2027-01-08', '2027-01-11');

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertSame(10001, $feed->bookings()->count());
    }

    public function test_keeps_old_bookings_that_the_calendar_still_lists(): void
    {
        $feed = $this->feed();
        $cancelled = $this->booking($feed, 'cancelled@example.test', '2025-01-01', '2025-01-03');
        $skipped = $this->booking($feed, 'skipped@example.test', '2025-01-01', '2025-01-03', now()->subDay());
        $this->fillPast($feed, 10000);

        $this->import($feed, self::calendar(
            self::vevent('UID:cancelled@example.test', 'STATUS:CANCELLED'),
            self::stay('skipped@example.test', '20270230', '20270302'),
        ));

        $this->assertModelExists($cancelled);
        $this->assertModelExists($skipped);
        $this->assertSame(10000, $feed->bookings()->count());
    }

    public function test_keeps_both_sides_of_open_conflicts_and_removes_resolved_ones_with_their_booking(): void
    {
        $feed = $this->feed();
        $other = Feed::factory()->create(['property_id' => $feed->property_id]);
        // The other feed's booking is stored first here, so the feed's is `booking_b_id`.
        $otherFirst = $this->booking($other, 'x@example.test', '2025-01-01', '2025-01-03');
        $sideB = $this->booking($feed, 'side-b@example.test', '2025-01-01', '2025-01-04', now()->subDay());
        $sideA = $this->booking($feed, 'side-a@example.test', '2025-01-01', '2025-01-05', now()->subDay());
        $resolvedOnly = $this->booking($feed, 'resolved@example.test', '2025-01-01', '2025-01-06', now()->subDay());
        $otherLast = $this->booking($other, 'y@example.test', '2025-01-01', '2025-01-03');
        Conflict::factory()->create(['booking_a_id' => $otherFirst->id, 'booking_b_id' => $sideB->id]);
        Conflict::factory()->create(['booking_a_id' => $sideA->id, 'booking_b_id' => $otherLast->id]);
        $resolved = Conflict::factory()->create([
            'booking_a_id' => $resolvedOnly->id,
            'booking_b_id' => $otherLast->id,
            'resolved_at' => now(),
        ]);
        $this->fillPast($feed, 10000);
        $before = DB::table('conflicts')->where('id', '!=', $resolved->id)->orderBy('id')->get()->all();
        $deletes = $this->recordConflictDeletes();

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertCount(2, $before);
        $this->assertEquals($before, DB::table('conflicts')->orderBy('id')->get()->all());
        $this->assertModelExists($sideA);
        $this->assertModelExists($sideB);
        $this->assertModelMissing($resolvedOnly);
        $this->assertModelExists($otherLast);
        $this->assertSame(10000 + 1, $feed->bookings()->count());
        // The resolved conflict went by the cascade.
        $this->assertSame([], $deletes->getArrayCopy());
    }

    public function test_removing_bookings_without_conflicts_sends_no_delete_to_conflicts(): void
    {
        $feed = $this->feed();
        $oldest = $this->booking($feed, 'oldest@example.test', '2025-01-01', '2025-01-03');
        $this->fillPast($feed, 10000);
        $deletes = $this->recordConflictDeletes();

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertModelMissing($oldest);
        $this->assertSame([], $deletes->getArrayCopy());
    }

    #[DataProvider('sidesOfARemovedBooking')]
    public function test_the_cascade_removes_the_resolved_conflicts_of_a_removed_booking(bool $storedFirst): void
    {
        $feed = $this->feed();
        $other = Feed::factory()->create(['property_id' => $feed->property_id]);
        $partner = $storedFirst ? null : $this->booking($other, 'x@example.test', '2027-02-01', '2027-02-03');
        $removed = $this->booking($feed, 'removed@example.test', '2025-01-01', '2025-01-03');
        $partner ??= $this->booking($other, 'x@example.test', '2027-02-01', '2027-02-03');
        $this->resolvedConflicts($removed, [$partner->id]);
        $this->fillPast($feed, 10000);
        $deletes = $this->recordConflictDeletes();

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertModelMissing($removed);
        $this->assertModelExists($partner);
        $this->assertSame(0, Conflict::count());
        $this->assertSame([], $deletes->getArrayCopy());
    }

    /**
     * @return array<string, array{bool}> whether the removed booking is `booking_a_id`
     */
    public static function sidesOfARemovedBooking(): array
    {
        return [
            'booking a' => [true],
            'booking b' => [false],
        ];
    }

    public function test_a_backlog_is_removed_over_several_imports_and_then_nothing_changes(): void
    {
        $feed = $this->feed();
        $this->fillPast($feed, 16000);
        $contents = self::calendar(self::stay('new@example.test', '20270401', '20270402'));

        $this->import($feed, $contents);
        $this->assertSame(11000 + 1, $feed->bookings()->count());

        $this->import($feed, $contents);
        $this->assertSame(10000 + 1, $feed->bookings()->count());
        $before = $this->rows();

        $this->import($feed, $contents);
        $this->assertSame($before, $this->rows());
    }

    #[DataProvider('conflictsBeforeTheLargeBooking')]
    public function test_one_run_removes_at_most_20000_conflicts_and_does_not_skip_ahead(int $before): void
    {
        $feed = $this->feed();
        $other = Feed::factory()->create(['property_id' => $feed->property_id]);
        $first = $this->booking($feed, 'first@example.test', '2025-01-01', '2025-01-02', now()->subDay());
        $large = $this->booking($feed, 'large@example.test', '2025-01-01', '2025-01-03', now()->subDay());
        $after = $this->booking($feed, 'after@example.test', '2025-01-01', '2025-01-04', now()->subDay());
        $this->fill($other, 20001);
        $partners = $other->bookings()->orderBy('id')->pluck('id')->all();
        $this->resolvedConflicts($first, array_slice($partners, 0, $before));
        // More than the run has left.
        $this->resolvedConflicts($large, array_slice($partners, 0, 20001));
        $this->fillPast($feed, 10000);
        $contents = self::calendar(self::stay('new@example.test', '20270401', '20270402'));
        $deletes = $this->recordConflictDeletes();

        $this->import($feed, $contents);

        $this->assertModelMissing($first);
        $this->assertModelExists($large);
        $this->assertModelExists($after);
        // 20,000 were deleted: those of the first booking, and then some of the large one's.
        $this->assertSame($before + 1, Conflict::count());

        $this->import($feed, $contents);

        $this->assertModelMissing($large);
        $this->assertModelMissing($after);
        $this->assertSame(0, Conflict::count());
        $this->assertSame(10000 + 1, $feed->bookings()->count());
        $this->assertSame(20001, $other->bookings()->count());
        // Only the large booking's partial clear deletes conflicts itself, and by primary key.
        $this->assertNotEmpty($deletes->getArrayCopy());

        foreach ($deletes as $sql) {
            $this->assertMatchesRegularExpression(
                '/\Adelete from [`"]conflicts[`"] where [`"]conflicts[`"]\.[`"]id[`"] in \(/',
                $sql,
            );
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function conflictsBeforeTheLargeBooking(): array
    {
        return [
            'some' => [5],
            // The first booking then has no conflicts, so the large one is the first to have any.
            'none' => [0],
        ];
    }

    #[DataProvider('sidesOfTheLargeBooking')]
    public function test_the_20000_limit_counts_both_sides_of_a_conflict(int $higher, int $lower): void
    {
        $feed = $this->feed();
        $other = Feed::factory()->create(['property_id' => $feed->property_id]);
        // Stored before the booking, so it is `booking_b_id` of these conflicts.
        $this->fill($other, $lower, prefix: 'lower');
        $large = $this->booking($feed, 'large@example.test', '2025-01-01', '2025-01-03', now()->subDay());
        $this->fill($other, $higher, prefix: 'higher');
        $partners = fn (string $prefix): array => $other->bookings()->where('uid', 'like', "{$prefix}-%")
            ->pluck('id')->all();
        $this->resolvedConflicts($large, $partners('higher'));
        $this->resolvedConflicts($large, $partners('lower'));
        $this->fillPast($feed, 10000);

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertModelExists($large);
        $this->assertSame(1, Conflict::count());
    }

    /**
     * @return array<string, array{int, int}> partners with a higher ID, and with a lower one
     */
    public static function sidesOfTheLargeBooking(): array
    {
        return [
            'only as booking b' => [0, 20001],
            // Neither side is over the limit by itself.
            'as both' => [10000, 10001],
        ];
    }

    public function test_removes_the_lower_id_first_when_checkouts_are_equal(): void
    {
        $feed = $this->feed();
        // The UIDs sort the other way round, as the index on them would return the rows.
        $first = $this->booking($feed, 'z@example.test', '2025-01-01', '2025-01-03');
        $second = $this->booking($feed, 'a@example.test', '2025-01-01', '2025-01-03');
        $this->fillPast($feed, 9999);

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertModelMissing($first);
        $this->assertModelExists($second);
    }

    public function test_a_feed_removed_after_the_import_is_not_an_error(): void
    {
        Log::spy();
        $feed = $this->feed();
        $this->fillPast($feed, 10001);

        app(FeedImporter::class)->import(
            $feed,
            self::calendar(self::stay('new@example.test', '20270401', '20270402')),
            fn () => DB::table('feeds')->where('id', $feed->id)->delete(),
        );

        Log::shouldNotHaveReceived('warning');
    }

    public function test_a_locked_property_is_logged_as_information(): void
    {
        Log::spy();
        $feed = $this->feed();
        $this->fillPast($feed, 10001);
        $this->failTheLock('properties', 1205);

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertSame(10002, $feed->bookings()->count());
        Log::shouldHaveReceived('info')->once()->with(
            'Old bookings were not removed: the property is locked.',
            ['feed_id' => $feed->id],
        );
        Log::shouldNotHaveReceived('warning');
    }

    #[DataProvider('otherLockFailures')]
    public function test_another_database_failure_is_a_warning_with_its_codes_only(string $table, int $code): void
    {
        Log::spy();
        $feed = $this->feed();
        $this->fillPast($feed, 10001);
        $this->failTheLock($table, $code);

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'Old bookings were not removed.'
                && $context['sqlstate'] === 'HY000'
                && $context['driver_code'] === $code
                && ! str_contains($message.json_encode($context), 'secret-marker'),
        );
        Log::shouldNotHaveReceived('info');
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function otherLockFailures(): array
    {
        return [
            'the feed stays locked' => ['feeds', 1205],
            'a deadlock on the property' => ['properties', 1213],
        ];
    }

    #[DataProvider('countsThatKeepEverything')]
    public function test_a_feed_at_or_under_the_limit_never_locks_its_property(int $old): void
    {
        $feed = $this->feed();
        $other = $this->feed();
        $this->fillPast($feed, $old);
        $this->fillPast($other, 10001);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        // Not through `import()`, which reloads the feed with its property.
        app(FeedImporter::class)->import(
            $feed,
            self::calendar(self::stay('new@example.test', '20270401', '20270402')),
        );

        // The import reads only the timezone. The clean-up's lock reads the whole row.
        $this->assertSame([], preg_grep('/^select \* from .properties./', $queries));
        $this->assertSame($old + 1, $feed->bookings()->count());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function countsThatKeepEverything(): array
    {
        return ['under' => [9999], 'at the limit' => [10000]];
    }

    public function test_counts_a_checkout_that_is_already_today_in_utc_plus_14(): void
    {
        // Already 11 January there, while it is 10 January in UTC.
        $feed = $this->feed('Pacific/Kiritimati');
        $this->fill($feed, 10001, '2027-01-10', '2027-01-11');

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertSame(10000 + 1, $feed->bookings()->count());
    }

    public function test_a_failing_prune_keeps_the_import_and_logs_nothing_secret(): void
    {
        Queue::fake();
        Log::spy();
        $feed = $this->feed();
        $this->fillPast($feed, 10001);
        Http::preventStrayRequests();
        Http::fake([
            $feed->url => Http::response(self::calendar(
                self::stay('secret-marker@example.test', '20270401', '20270402'),
            )),
        ]);
        DB::beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'delete') && str_contains($query, 'bookings')) {
                throw new RuntimeException('secret-marker');
            }
        });

        $this->artisan('feed:sync')->assertSuccessful();

        $this->assertSame(10002, $feed->bookings()->count());
        $this->assertNotNull($feed->fresh()->last_synced_at);
        $this->assertNull($feed->fresh()->last_error);
        Queue::assertPushed(DetectConflicts::class, 1);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $message === 'Old bookings were not removed.'
                && array_keys($context) === ['feed_id', 'exception', 'sqlstate', 'driver_code', 'file', 'line']
                && $context['sqlstate'] === null
                && $context['feed_id'] === $feed->id
                && ! str_contains(json_encode($context), 'secret-marker'),
        );
    }

    #[DataProvider('calendarsThatProveNothing')]
    public function test_a_calendar_without_a_usable_id_removes_nothing(string $contents): void
    {
        $feed = $this->feed();
        $this->fillPast($feed, 10001);

        $this->import($feed, $contents);

        $this->assertSame(10001, $feed->bookings()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function calendarsThatProveNothing(): array
    {
        return [
            'empty' => [self::calendar()],
            'only events without an ID' => [self::calendar(self::vevent('DTSTART;VALUE=DATE:20270120'))],
            'only IDs over 512 bytes' => [
                self::calendar(self::stay(str_repeat('a', 513), '20270120', '20270122')),
            ],
            'long IDs and no ID' => [self::calendar(
                self::stay(str_repeat('a', 513), '20270120', '20270122'),
                self::vevent('DTSTART;VALUE=DATE:20270120'),
            )],
        ];
    }

    public function test_an_event_without_an_id_beside_others_does_not_stop_removal(): void
    {
        $feed = $this->feed();
        $other = $this->feed();
        $this->fillPast($feed, 10001);
        $this->fillPast($other, 10001);

        $this->import($feed, self::calendar(
            self::vevent('DTSTART;VALUE=DATE:20270120'),
            self::stay('new@example.test', '20270401', '20270402'),
        ));

        $this->assertSame(10000 + 1, $feed->bookings()->count());
        $this->assertSame(10001, $other->bookings()->count());
    }

    public function test_a_rejected_import_removes_nothing(): void
    {
        $feed = $this->feed();
        $this->fillPast($feed, 10001);

        try {
            $this->import($feed, "BEGIN:VCALENDAR\n");
            $this->fail('The feed was accepted.');
        } catch (FeedImportException) {
            $this->assertSame(10001, $feed->bookings()->count());
        }
    }

    #[DataProvider('changesAfterTheImport')]
    public function test_a_run_that_is_no_longer_current_removes_nothing(string $column, ?string $value): void
    {
        $feed = $this->feed();
        $this->fillPast($feed, 10001);

        app(FeedImporter::class)->import(
            $feed,
            self::calendar(self::stay('new@example.test', '20270401', '20270402')),
            fn () => DB::table('feeds')->where('id', $feed->id)->update([$column => $value]),
        );

        $this->assertSame(10002, $feed->bookings()->count());
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function changesAfterTheImport(): array
    {
        return [
            'the link was replaced' => ['url_hash', str_repeat('0', 64)],
            'a newer import ran' => ['last_synced_at', '2027-01-10 12:00:01'],
            'the link was replaced and not synced yet' => ['last_synced_at', null],
        ];
    }

    public function test_only_the_clean_up_locks_the_property_and_does_so_first(): void
    {
        $feed = $this->feed();
        $this->fillPast($feed, 10001);
        $transactions = [];
        Event::listen(function (TransactionBeginning $event) use (&$transactions): void {
            $transactions[] = [];
        });
        DB::listen(function (QueryExecuted $query) use (&$transactions): void {
            if ($transactions !== []) {
                $transactions[array_key_last($transactions)][] = $query->sql;
            }
        });

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertCount(2, $transactions);
        [$import, $cleanUp] = $transactions;
        $isMysql = DB::getDriverName() === 'mysql';
        $this->assertSame([], preg_grep('/from .properties./', $import));
        $this->assertMatchesRegularExpression('/from .properties./', $cleanUp[0]);
        $this->assertSame($isMysql, str_ends_with($cleanUp[0], 'for update'));
        $this->assertMatchesRegularExpression('/from .feeds./', $cleanUp[1]);
        $this->assertSame($isMysql, str_ends_with($cleanUp[1], 'for update'));
    }

    #[DataProvider('cleanUpOutcomes')]
    public function test_the_clean_up_shortens_the_lock_wait_only_while_it_runs(bool $cleanUpFails): void
    {
        $this->requireMysql();
        $feed = $this->feed();
        $this->fillPast($feed, 10001);
        // Neither MySQL's default nor the clean-up's own wait.
        DB::statement('SET SESSION innodb_lock_wait_timeout = 47');
        $during = null;
        DB::beforeExecuting(function (string $query) use (&$during, $cleanUpFails): void {
            if (str_starts_with($query, 'delete') && str_contains($query, 'bookings')) {
                $during = $this->lockWait();

                if ($cleanUpFails) {
                    throw new RuntimeException('secret-marker');
                }
            }
        });

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertSame(3, $during);
        $this->assertSame(47, $this->lockWait());
        $this->assertSame($cleanUpFails ? 10002 : 10001, $feed->bookings()->count());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function cleanUpOutcomes(): array
    {
        return ['it succeeds' => [false], 'it throws' => [true]];
    }

    public function test_a_lock_wait_that_cannot_be_restored_is_not_reported_as_a_failed_clean_up(): void
    {
        $this->requireMysql();
        Log::spy();
        $feed = $this->feed();
        $this->fillPast($feed, 10001);
        $changes = 0;
        DB::beforeExecuting(function (string $query) use (&$changes): void {
            // The first change lowers the wait, the second restores it.
            if (str_starts_with($query, 'SET SESSION innodb_lock_wait_timeout') && ++$changes === 2) {
                throw new RuntimeException('secret-marker');
            }
        });

        $this->import($feed, self::calendar(self::stay('new@example.test', '20270401', '20270402')));

        $this->assertSame(10001, $feed->bookings()->count());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $message
                    === 'The lock wait was not restored after removing old bookings.'
                && $context['feed_id'] === $feed->id
                && ! str_contains(json_encode($context), 'secret-marker'),
        );
    }

    private function requireMysql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite has no lock wait.');
        }
    }

    private function lockWait(): int
    {
        return (int) DB::scalar('SELECT @@SESSION.innodb_lock_wait_timeout');
    }

    private function feed(string $timezone = 'Europe/Athens'): Feed
    {
        return Feed::factory()->for(Property::factory()->state(['timezone' => $timezone]))->create();
    }

    private function booking(
        Feed $feed,
        string $uid,
        string $startsOn,
        string $endsOn,
        ?\DateTimeInterface $cancelledAt = null,
    ): Booking {
        return Booking::factory()->for($feed)->create([
            'uid' => $uid,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'cancelled_at' => $cancelledAt,
        ]);
    }

    /**
     * Inserts that many bookings with the same dates, too many to create one by one.
     */
    private function fill(
        Feed $feed,
        int $count,
        string $startsOn = '2027-02-01',
        string $endsOn = '2027-02-02',
        ?string $cancelledAt = null,
        string $prefix = 'filler',
    ): void {
        $rows = [];

        for ($index = 0; $index < $count; $index++) {
            $rows[] = [
                'feed_id' => $feed->id,
                'uid' => "{$prefix}-{$index}@example.test",
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'cancelled_at' => $cancelledAt,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Booking::query()->insert($chunk);
        }
    }

    private function fillPast(Feed $feed, int $count, string $prefix = 'past'): void
    {
        $this->fill($feed, $count, '2026-01-01', '2026-01-02', prefix: $prefix);
    }

    /**
     * The lower ID of each pair is `booking_a_id`, as detection stores it.
     *
     * @param  list<int>  $partnerIds
     */
    private function resolvedConflicts(Booking $booking, array $partnerIds): void
    {
        $rows = array_map(fn (int $partnerId): array => [
            'booking_a_id' => min($booking->id, $partnerId),
            'booking_b_id' => max($booking->id, $partnerId),
            'resolved_at' => '2027-01-01 00:00:00',
        ], $partnerIds);

        foreach (array_chunk($rows, 500) as $chunk) {
            Conflict::query()->insert($chunk);
        }
    }

    /**
     * @return ArrayObject<int, string> every delete sent to `conflicts` from now on
     */
    private function recordConflictDeletes(): ArrayObject
    {
        $deletes = new ArrayObject([]);
        DB::listen(function (QueryExecuted $query) use ($deletes): void {
            if (preg_match('/\Adelete from [`"]conflicts[`"]/', $query->sql)) {
                $deletes[] = $query->sql;
            }
        });

        return $deletes;
    }

    /**
     * Fails the clean-up's read of a table as MySQL would. SQLite has no row locks of its own.
     */
    private function failTheLock(string $table, int $driverCode): void
    {
        $transactions = 0;
        $failed = false;
        Event::listen(function (TransactionBeginning $event) use (&$transactions): void {
            $transactions++;
        });
        DB::beforeExecuting(function (string $query) use (&$transactions, &$failed, $table, $driverCode): void {
            // The second transaction is the clean-up's.
            if (! $failed && $transactions === 2 && preg_match("/^select \\* from .{$table}./", $query)) {
                $failed = true;
                $exception = new PDOException('secret-marker');
                $exception->errorInfo = ['HY000', $driverCode, 'secret-marker'];

                throw $exception;
            }
        });
    }

    private function upcoming(Feed $feed): int
    {
        return $feed->bookings()->whereNull('cancelled_at')->where('ends_on', '>', '2027-01-10')->count();
    }

    /**
     * Imports and then reloads the feed, whose status the importer writes on its own instance.
     */
    private function import(Feed $feed, string $contents): ImportResult
    {
        $result = app(FeedImporter::class)->import($feed, $contents);
        $feed->refresh();

        return $result;
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function stays(Feed $feed): array
    {
        return $feed->bookings()->orderBy('starts_on')->get()
            ->map(fn (Booking $booking): array => [
                $booking->uid,
                $booking->starts_on->toDateString(),
                $booking->ends_on->toDateString(),
            ])
            ->all();
    }

    /**
     * Every column of every booking.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return DB::table('bookings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }
}

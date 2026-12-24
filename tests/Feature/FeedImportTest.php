<?php

namespace Tests\Feature;

use App\Ical\FeedImporter;
use App\Ical\FeedImportException;
use App\Ical\ImportResult;
use App\Models\Booking;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\BuildsCalendars;
use Tests\TestCase;

class FeedImportTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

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

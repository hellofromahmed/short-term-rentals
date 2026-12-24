<?php

namespace Tests\Feature;

use App\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookingDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_checkout_and_check_in_on_the_same_day_store_the_same_value(): void
    {
        $leaving = Booking::factory()->create([
            'starts_on' => '2026-03-01',
            'ends_on' => CarbonImmutable::parse('2026-03-05 11:00', 'Europe/London'),
        ]);
        $arriving = Booking::factory()->create(['starts_on' => '2026-03-05', 'ends_on' => '2026-03-08']);

        $this->assertSame('2026-03-05', DB::table('bookings')->find($leaving->id)->ends_on);
        $this->assertSame('2026-03-05', DB::table('bookings')->find($arriving->id)->starts_on);
        $this->assertTrue(Booking::where('starts_on', $leaving->ends_on->toDateString())->sole()->is($arriving));
    }

    #[DataProvider('zonedTimes')]
    public function test_a_date_object_stores_its_own_date(string $time, string $timezone): void
    {
        $date = CarbonImmutable::parse($time, $timezone);

        $booking = Booking::factory()->create(['starts_on' => $date]);

        $this->assertSame($date->format('Y-m-d'), DB::table('bookings')->find($booking->id)->starts_on);
        $this->assertSame($date->format('Y-m-d'), $booking->starts_on->toDateString());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function zonedTimes(): array
    {
        return [
            'previous day in UTC' => ['2026-03-10 00:30', 'Pacific/Auckland'],
            'next day in UTC' => ['2026-03-10 23:30', 'America/Los_Angeles'],
        ];
    }

    #[DataProvider('invalidDates')]
    public function test_anything_but_a_real_date_is_rejected(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Booking(['starts_on' => $value]);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidDates(): array
    {
        return [
            'impossible day' => ['2026-02-30'],
            'not a leap year' => ['2027-02-29'],
            'impossible month' => ['2026-13-01'],
            'with a time' => ['2026-03-01 10:00:00'],
            'trailing newline' => ["2026-03-01\n"],
            'no leading zeros' => ['2026-3-1'],
            'other order' => ['01/03/2026'],
            'relative' => ['tomorrow'],
            'empty' => [''],
            'null' => [null],
            'timestamp' => [1_800_000_000],
        ];
    }

    public function test_dates_are_read_as_immutable_and_serialised_without_a_time(): void
    {
        $booking = Booking::factory()->create(['starts_on' => '2028-02-29', 'ends_on' => '2028-03-05'])->fresh();

        $this->assertInstanceOf(CarbonImmutable::class, $booking->starts_on);
        $this->assertSame('2028-02-29', $booking->toArray()['starts_on']);
        $this->assertSame('2028-03-05', json_decode($booking->toJson(), true)['ends_on']);
    }
}

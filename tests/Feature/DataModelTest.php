<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DataModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_relations_connect_properties_feeds_and_bookings(): void
    {
        $property = Property::factory()->create();
        $feed = Feed::factory()->for($property)->create();
        $booking = Booking::factory()->for($feed)->create();
        Booking::factory()->create();

        $this->assertTrue($property->feeds->sole()->is($feed));
        $this->assertTrue($property->bookings->sole()->is($booking));
        $this->assertTrue($feed->property->is($property));
        $this->assertTrue($feed->bookings->sole()->is($booking));
        $this->assertTrue($booking->feed->is($feed));
    }

    public function test_there_is_no_conflicts_table_yet(): void
    {
        $this->assertFalse(Schema::hasTable('conflicts'));
    }

    public function test_deleting_a_property_removes_its_feeds_and_bookings(): void
    {
        $booking = Booking::factory()->create();
        $other = Booking::factory()->create();

        $booking->feed->property->delete();

        $this->assertModelMissing($booking->feed);
        $this->assertModelMissing($booking);
        $this->assertModelExists($other->feed);
        $this->assertModelExists($other);
    }

    public function test_deleting_a_feed_removes_only_its_own_bookings(): void
    {
        $property = Property::factory()->create();
        $booking = Booking::factory()->for(Feed::factory()->for($property))->create();
        $other = Booking::factory()->for(Feed::factory()->for($property))->create();

        $booking->feed->delete();

        $this->assertModelMissing($booking);
        $this->assertModelExists($other);
        $this->assertModelExists($property);
    }

    public function test_a_uid_is_unique_within_a_feed(): void
    {
        $booking = Booking::factory()->create(['uid' => 'abc@example.test']);

        try {
            Booking::factory()->for($booking->feed)->create(['uid' => 'abc@example.test']);
            $this->fail('The duplicate UID was accepted.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, $booking->feed->bookings()->count());
        }
    }

    public function test_the_same_uid_is_allowed_on_another_feed(): void
    {
        Booking::factory()->create(['uid' => 'abc@example.test']);
        Booking::factory()->create(['uid' => 'abc@example.test']);

        $this->assertSame(2, Booking::where('uid', 'abc@example.test')->count());
    }

    public function test_uids_differing_in_case_or_trailing_spaces_are_stored_separately(): void
    {
        $feed = Feed::factory()->create();
        $uids = ['abc@example.test', 'ABC@example.test', 'abc@example.test '];

        foreach ($uids as $uid) {
            Booking::factory()->for($feed)->create(['uid' => $uid]);
        }

        foreach ($uids as $uid) {
            $this->assertSame($uid, $feed->bookings()->where('uid', $uid)->sole()->uid);
        }
    }

    public function test_an_integer_uid_is_stored_as_a_string(): void
    {
        $this->assertSame('12345', (new Booking(['uid' => 12345]))->uid);

        $booking = Booking::factory()->create(['uid' => 12345]);

        $this->assertSame('12345', $booking->fresh()->uid);
        $this->assertTrue(Booking::where('uid', '12345')->sole()->is($booking));
    }

    #[DataProvider('longestUids')]
    public function test_a_512_byte_uid_round_trips(string $uid): void
    {
        $this->assertSame(512, strlen($uid));

        $booking = Booking::factory()->create(['uid' => $uid]);

        $this->assertSame($uid, $booking->fresh()->uid);
        $this->assertTrue(Booking::where('uid', $uid)->sole()->is($booking));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function longestUids(): array
    {
        return [
            'single byte characters' => [str_repeat('a', 512)],
            'multibyte characters' => [str_repeat('é', 256)],
        ];
    }

    /**
     * MySQL rejects the value. SQLite does not enforce the length, but must not cut it either.
     */
    public function test_a_513_byte_uid_is_never_truncated(): void
    {
        $uid = str_repeat('a', 513);
        $feed = Feed::factory()->create();

        if (DB::connection()->getDriverName() === 'mysql') {
            $this->expectException(QueryException::class);
        }

        Booking::factory()->for($feed)->create(['uid' => $uid]);

        $this->assertSame($uid, $feed->bookings()->sole()->uid);
    }
}

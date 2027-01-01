<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Conflict;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class FeedRemoveTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://calendar.example.test/url-marker.ics?s=1';

    private const QUESTION = 'Remove the feed and its bookings?';

    public function test_removes_the_feed_its_bookings_and_their_conflicts_after_confirmation(): void
    {
        $conflict = Conflict::factory()->create();
        $feed = $conflict->bookingA->feed;
        $feed->property->update(['name' => 'Beach <info>flat</info>']);
        Booking::factory()->for($feed)->create(['cancelled_at' => now()]);
        $other = $conflict->bookingB->feed;

        $this->artisan('feed:remove', ['feed' => (string) $feed->id])
            ->expectsOutput("Feed {$feed->id} (Beach <info>flat</info>): 2 bookings.")
            ->expectsConfirmation(self::QUESTION, 'yes')
            ->expectsOutput("Feed {$feed->id} removed.")
            ->assertSuccessful();

        $this->assertSame([$other->id], Feed::query()->pluck('id')->all());
        $this->assertSame([$conflict->booking_b_id], Booking::query()->pluck('id')->all());
        $this->assertDatabaseCount('conflicts', 0);
    }

    public function test_removes_nothing_when_declined(): void
    {
        $conflict = Conflict::factory()->create();
        $feed = $conflict->bookingA->feed;

        $this->artisan('feed:remove', ['feed' => (string) $feed->id])
            ->expectsConfirmation(self::QUESTION, 'no')
            ->expectsOutput('Nothing was removed.')
            ->assertExitCode(1);

        $this->assertDatabaseCount('feeds', 2);
        $this->assertDatabaseCount('bookings', 2);
        $this->assertDatabaseCount('conflicts', 1);
    }

    public function test_force_removes_without_asking(): void
    {
        $feed = $this->feed();

        $this->artisan('feed:remove', ['feed' => (string) $feed->id, '--force' => true])->assertSuccessful();

        $this->assertDatabaseCount('feeds', 0);
    }

    public function test_removes_nothing_without_interaction_and_without_force(): void
    {
        $feed = $this->feed();

        // Not `artisan()`, which would answer the question with a mock.
        $exitCode = Artisan::call('feed:remove', ['feed' => $feed->id, '--no-interaction' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Nothing was removed.', Artisan::output());
        $this->assertDatabaseCount('feeds', 1);
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_shows_neither_the_url_nor_its_hash(): void
    {
        $feed = $this->feed();

        $this->assertSame(0, Artisan::call('feed:remove', ['feed' => $feed->id, '--force' => true]));

        $output = Artisan::output();
        $this->assertStringContainsString("Feed {$feed->id} removed.", $output);
        $this->assertStringNotContainsString('url-marker', $output);
        $this->assertStringNotContainsString('calendar.example.test', $output);
        $this->assertStringNotContainsString(Feed::hashUrl(self::URL), $output);
    }

    public function test_accepts_an_integer_id(): void
    {
        // Tests hide PHP deprecations by default; this one must see them.
        $this->withoutDeprecationHandling();
        // MySQL does not reuse IDs between tests, so ID 1 is set here.
        $feed = $this->feed();
        // The bookings are removed first, because they point at the old ID.
        $feed->bookings()->delete();
        DB::table('feeds')->where('id', $feed->id)->update(['id' => 1]);

        $this->artisan('feed:remove', ['feed' => 1, '--force' => true])->assertSuccessful();

        $this->assertDatabaseCount('feeds', 0);
    }

    public function test_a_database_error_is_neither_shown_nor_logged(): void
    {
        $feed = $this->feed();
        // Thrown after the row is deleted and inside the transaction, so it also has to roll back.
        Feed::deleted(function (): void {
            $statement = 'delete from "feeds" where "url" = ?';

            throw new QueryException('sqlite', $statement, [self::URL], new RuntimeException('url-marker'));
        });
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event;
        });

        $this->assertSame(1, Artisan::call('feed:remove', ['feed' => $feed->id, '--force' => true]));

        $output = Artisan::output();
        $message = 'The feed could not be removed because of an unexpected error. Check it with feed:list.';
        $this->assertStringContainsString($message, $output);
        $this->assertStringNotContainsString('url-marker', $output);
        $this->assertDatabaseCount('feeds', 1);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertCount(1, $logged);
        $this->assertSame('Removing a feed failed.', $logged[0]->message);
        $this->assertSame(['feed_id', 'exception', 'file', 'line'], array_keys($logged[0]->context));
        $this->assertSame($feed->id, $logged[0]->context['feed_id']);
        $this->assertSame(QueryException::class, $logged[0]->context['exception']);
        $this->assertStringNotContainsString('url-marker', var_export($logged[0]->context, true));
    }

    #[DataProvider('unknownFeedIds')]
    public function test_rejects_an_unknown_id_without_echoing_it(string $id): void
    {
        $this->feed();

        $this->artisan('feed:remove', ['feed' => $id, '--force' => true])
            ->expectsOutput('No feed has that ID.')
            ->doesntExpectOutputToContain('url-marker')
            ->assertExitCode(1);

        $this->assertDatabaseCount('feeds', 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownFeedIds(): array
    {
        return [
            'unknown number' => ['999'],
            'number with a suffix' => ['1url-marker'],
            'a URL typed as the argument' => [self::URL],
        ];
    }

    private function feed(): Feed
    {
        $feed = Feed::factory()
            ->for(Property::factory()->state(['name' => 'Beach flat']))
            ->create(['url' => self::URL]);
        Booking::factory()->for($feed)->create();

        return $feed;
    }
}

<?php

namespace Tests\Feature;

use App\Ical\FeedImporter;
use App\Ical\FeedImportException;
use App\Ical\FeedSynchronizer;
use App\Ical\ImportResult;
use App\Jobs\SyncFeed;
use App\Models\Booking;
use App\Models\Feed;
use App\Models\Property;
use Closure;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\BuildsCalendars;
use Tests\TestCase;

class FeedSyncTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

    private const URL = 'https://calendar.example.test/url-marker.ics?s=1';

    private const OTHER_URL = 'https://calendar.example.test/other.ics';

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 12:00:00');
        Http::preventStrayRequests();
        Event::listen(function (MessageLogged $event): void {
            $this->logged[] = $event->message.' '.var_export($event->context, true);
        });
    }

    public function test_syncs_one_feed_by_id_and_a_second_sync_changes_nothing(): void
    {
        Queue::fake();
        $feed = $this->feed();
        $this->feed(self::OTHER_URL);
        Http::fake([self::URL => Http::response(file_get_contents(base_path('tests/Fixtures/ical/airbnb.ics')))]);

        $this->artisan('feed:sync', ['feed' => (string) $feed->id])
            ->expectsOutput(
                "Feed {$feed->id} (Beach flat): "
                    .'2 created, 0 updated, 0 cancelled, 0 reactivated, 0 events skipped.',
            )
            ->assertSuccessful();
        $this->artisan('feed:sync', ['feed' => (string) $feed->id])
            ->expectsOutput(
                "Feed {$feed->id} (Beach flat): "
                    .'0 created, 0 updated, 0 cancelled, 0 reactivated, 0 events skipped.',
            )
            ->assertSuccessful();

        $this->assertSame(2, Booking::count());
        $this->assertSame('2027-01-10 12:00:00', $feed->fresh()->last_synced_at->toDateTimeString());
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::URL
            && $request->hasHeader('Accept-Encoding', 'identity'));
        Queue::assertNotPushed(SyncFeed::class);
    }

    public function test_accepts_an_integer_id(): void
    {
        // Tests hide PHP deprecations by default; this one must see them.
        $this->withoutDeprecationHandling();

        // Arrange: one feed, and a fake calendar for its link.
        $feed = $this->feed();
        Http::fake([self::URL => Http::response(file_get_contents(base_path('tests/Fixtures/ical/airbnb.ics')))]);

        // Act and assert: the ID is an integer, as Artisan::call() may pass it.
        $this->artisan('feed:sync', ['feed' => $feed->id])->assertSuccessful();
    }

    public function test_syncs_all_feeds_and_prints_the_import_notes(): void
    {
        $this->feed();
        $other = $this->feed(self::OTHER_URL);
        Http::fake([
            self::URL => Http::response(self::calendar()),
            self::OTHER_URL => Http::response(self::calendar(
                self::vevent('UID:a@example.test', 'DTSTART;TZID=Mars/Base:20270120T120000'),
                self::stay('b@example.test', '20270210', '20270210'),
            )),
        ]);

        $this->artisan('feed:sync')
            ->expectsOutput('The calendar has no events, so no bookings were cancelled.')
            ->expectsOutput(
                "Feed {$other->id} (Beach flat): "
                    .'1 created, 0 updated, 0 cancelled, 0 reactivated, 1 events skipped.',
            )
            ->expectsOutput(
                'Skipped events: 1 with unusable dates. '
                    .'Events read in the property timezone because theirs is unknown: 1.',
            )
            ->assertSuccessful();
    }

    #[DataProvider('markupNameOutcomes')]
    public function test_prints_console_markup_in_a_property_name_literally(int $status, string $outcome): void
    {
        $feed = $this->feed();
        $feed->property->update(['name' => 'Beach <info>flat</info>']);
        Http::fake([self::URL => Http::response(self::calendar(), $status)]);

        $this->artisan('feed:sync')
            ->expectsOutput("Feed {$feed->id} (Beach <info>flat</info>): {$outcome}");
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function markupNameOutcomes(): array
    {
        return [
            'success' => [200, '0 created, 0 updated, 0 cancelled, 0 reactivated, 0 events skipped.'],
            'failure' => [500, 'The feed server answered with HTTP status 500.'],
        ];
    }

    public function test_succeeds_when_there_are_no_feeds(): void
    {
        $this->artisan('feed:sync')
            ->expectsOutput('There are no feeds yet.')
            ->assertSuccessful();
    }

    #[DataProvider('unknownFeedIds')]
    public function test_rejects_an_unknown_id_without_echoing_it(string $id): void
    {
        $this->feed();

        $this->artisan('feed:sync', ['feed' => $id])
            ->expectsOutput('No feed has that ID.')
            ->doesntExpectOutputToContain('url-marker')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownFeedIds(): array
    {
        return [
            'unknown number' => ['999'],
            'number with a suffix' => ['1url-marker'],
            'a URL' => [self::URL],
        ];
    }

    /**
     * @param  Closure(): mixed  $response
     */
    #[DataProvider('failingDownloads')]
    public function test_a_failure_keeps_bookings_and_the_last_successful_sync(
        Closure $response,
        string $message,
    ): void {
        $feed = $this->feed();
        $feed->update(['last_synced_at' => '2027-01-01 08:00:00']);
        Booking::factory()->for($feed)->create(['starts_on' => '2027-02-01', 'ends_on' => '2027-02-03']);
        $before = DB::table('bookings')->get()->all();
        $other = $this->feed(self::OTHER_URL);
        Http::fake([
            self::URL => $response(),
            self::OTHER_URL => Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122'))),
        ]);

        $this->artisan('feed:sync')
            ->expectsOutput("Feed {$feed->id} (Beach flat): {$message}")
            ->expectsOutput(
                "Feed {$other->id} (Beach flat): "
                    .'1 created, 0 updated, 0 cancelled, 0 reactivated, 0 events skipped.',
            )
            ->doesntExpectOutputToContain('url-marker')
            ->assertExitCode(1);

        $feed->refresh();
        $this->assertSame($message, $feed->last_error);
        $this->assertSame('2027-01-01 08:00:00', $feed->last_synced_at->toDateTimeString());
        $this->assertEquals($before, DB::table('bookings')->where('feed_id', $feed->id)->get()->all());
        Http::assertSentCount(2);
    }

    /**
     * @return array<string, array{Closure, string}>
     */
    public static function failingDownloads(): array
    {
        $failed = 'The feed could not be downloaded.';
        $status = fn (int $code): string => "The feed server answered with HTTP status {$code}.";

        return [
            'connection error' => [fn () => Http::failedConnection(), $failed],
            'redirect without a location' => [fn () => Http::response('', 301), $failed],
            'redirect to a private address' => [
                fn () => Http::response('', 301, ['Location' => 'https://10.0.0.1/moved.ics']),
                'The feed address is not allowed.',
            ],
            'not found' => [fn () => Http::response('', 404), $status(404)],
            'server error' => [fn () => Http::response('', 500), $status(500)],
            'no content' => [fn () => Http::response('', 204), $status(204)],
            'body over 1 MiB' => [
                fn () => Http::response(str_repeat('a', 1_048_577)),
                'The feed is larger than 1 MiB.',
            ],
            'empty body' => [fn () => Http::response(''), 'The feed is empty.'],
        ];
    }

    public function test_accepts_a_body_of_exactly_1_mib(): void
    {
        $this->feed();
        $stay = self::stay('a@example.test', '20270120', '20270122');
        $padding = 1_048_576 - strlen(self::calendar($stay));
        $lines = array_fill(0, 20, 'X-PAD:'.str_repeat('a', intdiv($padding, 20) - 7));
        $lines[0] .= str_repeat('a', $padding % 20);
        $body = self::calendar($stay, ...$lines);
        $this->assertSame(1_048_576, strlen($body));
        Http::fake([self::URL => Http::response($body)]);

        $this->artisan('feed:sync')->assertSuccessful();

        $this->assertSame(1, Booking::count());
    }

    public function test_configures_timeouts_and_refuses_automatic_redirects_and_decoding(): void
    {
        $this->feed();
        $sent = [];
        Http::fake([self::URL => function (Request $request, array $options) use (&$sent) {
            $sent = $options;

            return Http::response(self::calendar());
        }]);

        $this->artisan('feed:sync')->assertSuccessful();

        $this->assertSame(5, $sent['connect_timeout']);
        $this->assertSame(20.0, $sent['timeout']);
        $this->assertFalse($sent['allow_redirects']);
        $this->assertFalse($sent['decode_content']);
        $this->assertArrayNotHasKey('stream', $sent);
        $this->assertTrue($sent['verify'] ?? true);
    }

    #[DataProvider('downloadedSizes')]
    public function test_aborts_the_download_only_past_1_mib(int $downloaded, bool $aborted, string $message): void
    {
        $feed = $this->feed();
        $answer = null;
        Http::fake([self::URL => function (Request $request, array $options) use ($downloaded, &$answer) {
            $answer = $options['progress'](0, $downloaded, 0, 0);

            // cURL fails the request when the callback does not return 0.
            return Http::failedConnection()($request);
        }]);

        $this->artisan('feed:sync')->assertExitCode(1);

        $this->assertSame($aborted, $answer !== 0);
        $this->assertSame($message, $feed->fresh()->last_error);
    }

    /**
     * @return array<string, array{int, bool, string}>
     */
    public static function downloadedSizes(): array
    {
        return [
            'exactly 1 MiB' => [1_048_576, false, 'The feed could not be downloaded.'],
            'one byte more' => [1_048_577, true, 'The feed is larger than 1 MiB.'],
        ];
    }

    #[DataProvider('responseEncodings')]
    public function test_accepts_only_unencoded_responses(string $header, string $value, bool $accepted): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => function (Request $request, array $options) use ($header, $value) {
            $options['on_headers'](new Response(200, [$header => $value]));

            return Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122')));
        }]);

        $this->artisan('feed:sync')->assertExitCode($accepted ? 0 : 1);

        $this->assertSame($accepted ? 1 : 0, Booking::count());

        if (! $accepted) {
            $this->assertSame('The feed could not be downloaded.', $feed->fresh()->last_error);
        }
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function responseEncodings(): array
    {
        return [
            'chunked' => ['Transfer-Encoding', 'Chunked', true],
            'identity content' => ['Content-Encoding', 'IDENTITY', true],
            'gzip then chunked' => ['Transfer-Encoding', 'gzip, chunked', false],
            'identity transfer' => ['Transfer-Encoding', 'identity', false],
            'gzip content' => ['Content-Encoding', 'gzip', false],
        ];
    }

    public function test_imports_with_no_transaction_of_its_own_open(): void
    {
        $this->feed();
        Http::fake([self::URL => Http::response(self::calendar())]);
        $testLevel = DB::transactionLevel();
        $level = null;
        $this->mock(FeedImporter::class)->shouldReceive('import')->once()
            ->andReturnUsing(function () use (&$level): ImportResult {
                $level = DB::transactionLevel();

                return new ImportResult(0, 0, 0, 0, 0, false);
            });

        $this->artisan('feed:sync')->assertSuccessful();

        $this->assertSame($testLevel, $level);
    }

    #[DataProvider('failuresHoldingSecrets')]
    public function test_a_failure_leaks_neither_the_url_nor_the_feed_text(string $failure, string $message): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        Exceptions::fake();
        $feed = $this->feed();
        $contents = self::calendar(self::stay('feed-marker@example.test', '20270120', '20270122'));
        Http::fake([self::URL => match ($failure) {
            'connection' => Http::failedConnection('cURL error for '.self::URL),
            'parse' => Http::response("BEGIN:VCALENDAR\nfeed-marker\n"),
            'unexpected' => Http::response($contents),
        }]);
        Booking::creating(fn () => throw new RuntimeException(self::URL.' '.$contents));

        try {
            $this->artisan('feed:sync')
                ->expectsOutput("Feed {$feed->id} (Beach flat): {$message}")
                ->doesntExpectOutputToContain('url-marker')
                ->doesntExpectOutputToContain('feed-marker')
                ->assertExitCode(1);

            $this->travel(1)->minutes();

            try {
                app(FeedSynchronizer::class)->sync($feed);
                $this->fail('The sync succeeded.');
            } catch (FeedImportException $exception) {
                $this->assertNull($exception->getPrevious());
                $this->assertStringNotContainsString('url-marker', (string) $exception);
                $this->assertStringNotContainsString('feed-marker', (string) $exception);
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        $this->assertSame($message, $feed->fresh()->last_error);
        $this->assertStringNotContainsString('-marker', implode("\n", $this->logged));
        $this->assertCount($failure === 'unexpected' ? 4 : 2, $this->logged);
        $this->assertCount(2, preg_grep('/^Feed sync finished\. .*failed/s', $this->logged));
        app(ExceptionHandler::class)->assertNothingReported();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function failuresHoldingSecrets(): array
    {
        return [
            'connection' => ['connection', 'The feed could not be downloaded.'],
            'parse' => ['parse', 'The feed is not exactly one complete calendar.'],
            'unexpected' => ['unexpected', 'The sync failed because of an unexpected error.'],
        ];
    }

    public function test_a_url_that_cannot_be_decrypted_fails_with_the_fixed_message(): void
    {
        $feed = $this->feed();
        DB::table('feeds')->update(['url' => 'not-encrypted']);

        $this->artisan('feed:sync')
            ->expectsOutput("Feed {$feed->id} (Beach flat): The sync failed because of an unexpected error.")
            ->assertExitCode(1);

        $this->assertSame('The sync failed because of an unexpected error.', $feed->fresh()->last_error);
        $this->assertStringContainsString('DecryptException', implode("\n", $this->logged));
    }

    public function test_a_failing_error_write_does_not_stop_the_other_feeds(): void
    {
        $feed = $this->feed();
        $other = $this->feed(self::OTHER_URL);
        Http::fake([
            self::URL => Http::response('', 500),
            self::OTHER_URL => Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122'))),
        ]);
        $update = 'update '.DB::getQueryGrammar()->wrapTable('feeds');
        DB::beforeExecuting(function (string $query, array $bindings) use ($feed, $update): void {
            if (str_starts_with($query, $update) && end($bindings) === $feed->id) {
                throw new RuntimeException('url-marker');
            }
        });

        $this->artisan('feed:sync')
            ->expectsOutput("Feed {$feed->id} (Beach flat): The feed server answered with HTTP status 500.")
            ->expectsOutput(
                "Feed {$other->id} (Beach flat): "
                    .'1 created, 0 updated, 0 cancelled, 0 reactivated, 0 events skipped.',
            )
            ->assertExitCode(1);

        $this->assertSame(1, Booking::count());
        // The failed write, then how each of the two syncs ended.
        $this->assertCount(3, $this->logged);
        $this->assertStringStartsWith('Saving the feed error failed.', $this->logged[0]);
        $this->assertStringStartsWith('Feed sync finished.', $this->logged[1]);
        $this->assertStringStartsWith('Feed sync finished.', $this->logged[2]);
        $this->assertStringNotContainsString('url-marker', implode("\n", $this->logged));
    }

    public function test_stores_the_failure_even_when_last_error_changed_after_the_feed_was_loaded(): void
    {
        $message = 'The feed server answered with HTTP status 500.';
        $feed = $this->feed();
        $feed->update(['last_error' => $message]);
        Http::fake([self::URL => function () use ($feed) {
            DB::table('feeds')->where('id', $feed->id)->update(['last_error' => 'Written meanwhile.']);

            return Http::response('', 500);
        }]);

        $this->artisan('feed:sync')->assertExitCode(1);

        $this->assertSame($message, $feed->fresh()->last_error);
    }

    public function test_a_failure_of_a_link_replaced_while_downloading_is_not_stored(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => function () use ($feed) {
            // What `feed:update` does while this download is running.
            Feed::query()->findOrFail($feed->id)->update(['url' => self::OTHER_URL]);

            return Http::response('', 404);
        }]);

        $this->artisan('feed:sync')->assertExitCode(1);

        $this->assertNull($feed->fresh()->last_error);
    }

    public function test_imports_nothing_when_the_link_was_replaced_while_downloading(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => function () use ($feed) {
            Feed::query()->findOrFail($feed->id)->update(['url' => self::OTHER_URL]);

            return Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122')));
        }]);

        $this->artisan('feed:sync')
            ->expectsOutput(
                "Feed {$feed->id} (Beach flat): "
                    .'The feed changed or was removed while it was syncing, so nothing was imported.',
            )
            ->assertExitCode(1);

        $this->assertSame(0, Booking::count());
        $this->assertNull($feed->fresh()->last_synced_at);
        $this->assertNull($feed->fresh()->last_error);
    }

    public function test_a_feed_removed_while_downloading_ends_without_an_error_log(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => function () use ($feed) {
            Feed::query()->findOrFail($feed->id)->delete();

            return Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122')));
        }]);

        $this->artisan('feed:sync')
            ->expectsOutput(
                "Feed {$feed->id} (Beach flat): "
                    .'The feed changed or was removed while it was syncing, so nothing was imported.',
            )
            ->assertExitCode(1);

        $this->assertDatabaseCount('bookings', 0);
        $this->assertCount(1, $this->logged);
        $this->assertStringStartsWith('Feed sync finished.', $this->logged[0]);
        $this->assertStringContainsString("'result' => 'discarded'", $this->logged[0]);
        $this->assertStringNotContainsString('-marker', $this->logged[0]);
    }

    public function test_a_feed_removed_just_after_its_import_still_reports_it_and_syncs_the_rest(): void
    {
        Queue::fake();
        $feed = $this->feed();
        $other = $this->feed(self::OTHER_URL);
        Http::fake([
            self::URL => Http::response(self::calendar()),
            self::OTHER_URL => Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122'))),
        ]);
        Event::listen(function (TransactionCommitted $event) use ($feed): void {
            Feed::query()->whereKey($feed->id)->delete();
        });

        $this->artisan('feed:sync')
            ->expectsOutput(
                "Feed {$feed->id} (Beach flat): "
                    .'0 created, 0 updated, 0 cancelled, 0 reactivated, 0 events skipped.',
            )
            ->doesntExpectOutput('The calendar has no events, so no bookings were cancelled.')
            ->expectsOutput(
                "Feed {$other->id} (Beach flat): "
                    .'1 created, 0 updated, 0 cancelled, 0 reactivated, 0 events skipped.',
            )
            ->assertSuccessful();

        $this->assertModelMissing($feed);
        $this->assertNothingSecretLogged();
    }

    public function test_a_property_removed_while_downloading_is_not_reported_as_a_bad_timezone(): void
    {
        $feed = $this->feed();
        $other = $this->feed(self::OTHER_URL);
        Http::fake([
            self::URL => function () use ($feed) {
                Property::query()->findOrFail($feed->property_id)->delete();

                return Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122')));
            },
            self::OTHER_URL => Http::response(self::calendar(self::stay('b@example.test', '20270120', '20270122'))),
        ]);

        $this->artisan('feed:sync')
            ->expectsOutput(
                "Feed {$feed->id} (Beach flat): "
                    .'The feed changed or was removed while it was syncing, so nothing was imported.',
            )
            ->expectsOutput(
                "Feed {$other->id} (Beach flat): "
                    .'1 created, 0 updated, 0 cancelled, 0 reactivated, 0 events skipped.',
            )
            ->assertExitCode(1);

        $this->assertSame(1, Booking::count());
        $this->assertStringContainsString("'result' => 'discarded'", $this->logged[0]);
        $this->assertNothingSecretLogged();
    }

    public function test_a_property_removed_before_it_is_loaded_does_not_stop_the_other_feeds(): void
    {
        $feed = $this->feed();
        $other = $this->feed(self::OTHER_URL);
        Http::fake([
            self::URL => Http::response(self::calendar()),
            self::OTHER_URL => Http::response(self::calendar()),
        ]);
        // Fires after the feeds are read and before their properties are.
        Feed::retrieved(function (Feed $retrieved) use ($feed): void {
            if ($retrieved->id === $feed->id) {
                Property::query()->whereKey($feed->property_id)->delete();
            }
        });

        $this->artisan('feed:sync')
            ->expectsOutput(
                "Feed {$feed->id}: "
                    .'The feed changed or was removed while it was syncing, so nothing was imported.',
            )
            ->expectsOutput(
                "Feed {$other->id} (Beach flat): "
                    .'0 created, 0 updated, 0 cancelled, 0 reactivated, 0 events skipped.',
            )
            ->assertExitCode(1);

        $this->assertNothingSecretLogged();
    }

    public function test_a_property_with_an_invalid_timezone_gets_the_timezone_message(): void
    {
        $feed = $this->feed();
        DB::table('properties')->update(['timezone' => 'Mars/Base']);
        Http::fake([self::URL => Http::response(self::calendar())]);

        $this->artisan('feed:sync')
            ->expectsOutput("Feed {$feed->id} (Beach flat): The property timezone is not valid.")
            ->assertExitCode(1);
    }

    public function test_queue_option_requests_one_job_per_feed_and_downloads_nothing(): void
    {
        Queue::fake();
        $feed = $this->feed();
        $other = $this->feed(self::OTHER_URL);

        $this->artisan('feed:sync', ['--queue' => true])
            ->expectsOutput('Sync requested for 2 feeds.')
            ->assertSuccessful();
        // Both jobs are still waiting, so this adds none.
        $this->artisan('feed:sync', ['--queue' => true])
            ->expectsOutput('Sync requested for 2 feeds.')
            ->assertSuccessful();

        Queue::assertPushed(SyncFeed::class, 2);
        $this->assertSame(
            [$feed->id, $other->id],
            Queue::pushed(SyncFeed::class)->pluck('feedId')->all(),
        );
        Http::assertNothingSent();
    }

    public function test_queue_option_with_an_id_requests_only_that_feed(): void
    {
        Queue::fake();
        $this->feed();
        $other = $this->feed(self::OTHER_URL);

        $this->artisan('feed:sync', ['feed' => (string) $other->id, '--queue' => true])
            ->expectsOutput('Sync requested for 1 feed.')
            ->assertSuccessful();

        Queue::assertPushed(SyncFeed::class, 1);
        Queue::assertPushed(SyncFeed::class, fn (SyncFeed $job): bool => $job->feedId === $other->id);
        Http::assertNothingSent();
    }

    public function test_queue_option_rejects_an_unknown_id(): void
    {
        Queue::fake();

        $this->artisan('feed:sync', ['feed' => '999', '--queue' => true])
            ->expectsOutput('No feed has that ID.')
            ->assertExitCode(1);

        Queue::assertNothingPushed();
    }

    public function test_queue_option_succeeds_when_there_are_no_feeds(): void
    {
        Queue::fake();

        $this->artisan('feed:sync', ['--queue' => true])
            ->expectsOutput('There are no feeds yet.')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    }

    private function assertNothingSecretLogged(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/url-marker|example\.test/',
            implode("\n", $this->logged),
        );
    }

    private function feed(string $url = self::URL): Feed
    {
        return Feed::factory()
            ->for(Property::factory()->state(['name' => 'Beach flat', 'timezone' => 'Europe/Athens']))
            ->create(['url' => $url]);
    }
}

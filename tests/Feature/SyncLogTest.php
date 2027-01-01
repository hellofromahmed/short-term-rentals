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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\BuildsCalendars;
use Tests\TestCase;
use Throwable;

/**
 * The one line that says how a sync attempt ended.
 */
class SyncLogTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

    private const URL = 'https://calendar.example.test/url-marker.ics?s=1';

    private const OTHER_URL = 'https://calendar.example.test/other.ics';

    private const MESSAGE = 'Feed sync finished.';

    private const UNEXPECTED = 'The sync failed because of an unexpected error.';

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 12:00:00');
        Http::preventStrayRequests();
        Event::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ways(): array
    {
        return ['command' => ['command'], 'job' => ['job']];
    }

    #[DataProvider('ways')]
    public function test_logs_an_import(string $way): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response($this->markedCalendar())]);

        $this->sync($way, $feed);

        $this->assertResultLine($feed, 'imported', 'info');
    }

    #[DataProvider('ways')]
    public function test_logs_a_failure_with_its_reason(string $way): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response('feed-marker', 404)]);

        $this->sync($way, $feed);

        $this->assertResultLine($feed, 'failed', 'warning', 'The feed server answered with HTTP status 404.');
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function discardedSyncs(): array
    {
        $cases = [];

        foreach (['command', 'job'] as $way) {
            foreach (['removed', 'replaced'] as $change) {
                foreach ([200, 503] as $status) {
                    $cases["{$way}, {$change}, {$status}"] = [$way, $change, $status];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('discardedSyncs')]
    public function test_logs_a_discarded_sync(string $way, string $change, int $status): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => function () use ($feed, $change, $status) {
            $stored = Feed::query()->findOrFail($feed->id);
            $change === 'removed' ? $stored->delete() : $stored->update(['url' => self::OTHER_URL]);

            return Http::response($this->markedCalendar(), $status);
        }]);

        $this->sync($way, $feed);

        $reason = $status === 200
            ? 'The feed changed or was removed while it was syncing, so nothing was imported.'
            : 'The feed server answered with HTTP status 503.';
        $this->assertResultLine($feed, 'discarded', 'info', $reason);
    }

    #[DataProvider('ways')]
    public function test_an_unexpected_error_that_holds_secrets_leaves_none_in_the_log(string $way): void
    {
        $feed = $this->feed();
        $contents = $this->markedCalendar();
        Http::fake([self::URL => Http::response($contents)]);
        Booking::creating(fn () => throw new RuntimeException(self::URL.' '.$contents));

        $this->sync($way, $feed);

        $this->assertCount(2, $this->logged);
        $this->assertSame('Feed sync failed.', $this->logged[0]->message);
        array_shift($this->logged);
        $this->assertResultLine($feed, 'failed', 'warning', self::UNEXPECTED);
    }

    public function test_logs_no_duration_and_no_reason_for_a_stopped_job(): void
    {
        foreach ([new TimeoutExceededException(self::URL), new MaxAttemptsExceededException(self::URL)] as $exception) {
            $feed = $this->feed();
            $this->logged = [];

            (new SyncFeed($feed->id))->failed($exception);

            $this->assertCount(1, $this->logged);
            $this->assertSame(self::MESSAGE, $this->logged[0]->message);
            $this->assertSame('warning', $this->logged[0]->level);
            $this->assertSame(
                ['feed_id' => $feed->id, 'result' => 'stopped', 'duration_ms' => null],
                $this->logged[0]->context,
            );
            $feed->delete();
        }
    }

    public function test_a_stopped_job_is_logged_after_its_error_is_saved(): void
    {
        $feed = $this->feed();
        $errorsWhenLogged = [];
        // Recorded, not asserted here: whatever a log listener throws is swallowed.
        Event::listen(function (MessageLogged $event) use ($feed, &$errorsWhenLogged): void {
            $errorsWhenLogged[] = $feed->fresh()->last_error;
        });

        (new SyncFeed($feed->id))->failed(new MaxAttemptsExceededException(self::URL));

        $this->assertSame(['The sync took too long or the worker stopped.'], $errorsWhenLogged);
    }

    public function test_a_job_given_up_for_another_reason_adds_no_line(): void
    {
        $feed = $this->feed();

        (new SyncFeed($feed->id))->failed(new FeedImportException('The feed is empty.'));
        (new SyncFeed($feed->id))->failed(new RuntimeException(self::URL));
        (new SyncFeed($feed->id))->failed(null);

        $this->assertSame([], $this->logged);
    }

    public function test_the_worker_logs_a_job_that_only_had_killed_attempts_once(): void
    {
        config(['queue.default' => 'database']);
        $feed = $this->feed();
        SyncFeed::dispatch($feed->id);
        // What three workers that were killed leave behind: two counted crashes and the third marker.
        $uuid = json_decode(DB::table('jobs')->value('payload'), true)['uuid'];
        Cache::put("job-exceptions:{$uuid}", 2);
        Cache::put("job-processing:{$uuid}", true);

        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->assertSuccessful();

        $this->assertDatabaseCount('failed_jobs', 1);
        // The worker also reports that the job had too many attempts, which is not a result line.
        $results = array_values(array_filter(
            $this->logged,
            fn (MessageLogged $event): bool => $event->message === self::MESSAGE,
        ));
        $this->assertCount(1, $results);
        $this->assertSame('stopped', $results[0]->context['result']);
        $this->assertCount(2, $this->logged);
        $this->assertInstanceOf(MaxAttemptsExceededException::class, $this->logged[1]->context['exception']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function failuresBeforeTheSync(): array
    {
        return ['reading the feed' => ['find'], 'setting the lock wait' => ['lock wait']];
    }

    #[DataProvider('failuresBeforeTheSync')]
    public function test_logs_one_result_line_for_a_failure_before_the_sync(string $step): void
    {
        $feed = $this->feed();

        if ($step === 'find') {
            $select = 'select * from '.DB::getQueryGrammar()->wrapTable('feeds');
            DB::beforeExecuting(function (string $query) use ($select): void {
                if (str_starts_with($query, $select)) {
                    throw new RuntimeException(self::URL);
                }
            });
        } else {
            // SQLite has no lock wait, so the job is told that this is MySQL.
            DB::partialMock()->shouldReceive('getDriverName')->andReturn('mysql');
            DB::partialMock()->shouldReceive('statement')->andThrow(new RuntimeException(self::URL));
        }

        $this->sync('job', $feed);

        $results = array_values(array_filter(
            $this->logged,
            fn (MessageLogged $event): bool => $event->message === self::MESSAGE,
        ));
        $this->assertCount(1, $results);
        $this->assertCount(2, $this->logged);
        $this->logged = $results;
        $this->assertResultLine($feed, 'failed', 'warning', self::UNEXPECTED);
    }

    #[DataProvider('ways')]
    public function test_a_thrown_failure_is_not_reported(string $way): void
    {
        config(['queue.default' => 'database']);
        Exceptions::fake();
        $feed = $this->feed();
        Http::fake([self::URL => Http::response('', 503)]);

        if ($way === 'job') {
            SyncFeed::dispatch($feed->id);
            $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->assertSuccessful();
        } else {
            $this->artisan('feed:sync')->assertExitCode(1);
        }

        Exceptions::assertNothingReported();
        $this->assertCount(1, $this->logged);
    }

    #[DataProvider('ways')]
    public function test_a_failing_discarded_check_changes_no_outcome(string $way): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response('', 503)]);
        DB::beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'select exists')) {
                throw new RuntimeException(self::URL);
            }
        });

        $exception = $this->sync($way, $feed);

        if ($way === 'job') {
            $this->assertSame('The feed server answered with HTTP status 503.', $exception?->getMessage());
        }

        $this->assertSame('The feed server answered with HTTP status 503.', $feed->fresh()->last_error);
        $this->assertSame('Checking the feed link failed.', $this->logged[0]->message);
        $this->assertHoldsNoMarker($this->logged[0]->context);
        array_shift($this->logged);
        $this->assertResultLine($feed, 'failed', 'warning', 'The feed server answered with HTTP status 503.');
    }

    public function test_a_log_that_cannot_be_written_lets_only_the_sync_failure_out(): void
    {
        $this->breakTheLog();
        $feed = $this->feed();
        Http::fake([self::URL => Http::response($this->markedCalendar())]);
        Booking::creating(fn () => throw new RuntimeException(self::URL));

        foreach (['sync', 'handle'] as $way) {
            try {
                $way === 'sync'
                    ? app(FeedSynchronizer::class)->sync($feed)
                    : app()->call((new SyncFeed($feed->id))->handle(...));
                $this->fail('The sync succeeded.');
            } catch (FeedImportException $exception) {
                $this->assertSame(self::UNEXPECTED, $exception->getMessage());
            }
        }

        $this->assertSame(self::UNEXPECTED, $feed->fresh()->last_error);
    }

    public function test_a_log_that_cannot_be_written_does_not_stop_the_other_feeds(): void
    {
        $this->breakTheLog();
        $this->feed();
        $other = $this->feed(self::OTHER_URL);
        Http::fake([
            self::URL => Http::response('', 500),
            self::OTHER_URL => Http::response(self::calendar()),
        ]);

        $this->artisan('feed:sync')->assertExitCode(1);

        $this->assertNotNull($other->fresh()->last_synced_at);
    }

    public function test_a_log_that_cannot_be_written_does_not_get_an_import_retried(): void
    {
        $this->breakTheLog();
        $feed = $this->feed();
        Http::fake([self::URL => Http::response($this->markedCalendar())]);
        $job = (new SyncFeed($feed->id))->withFakeQueueInteractions();

        app()->call($job->handle(...));

        $job->assertNotFailed()->assertNotReleased();
        $this->assertSame(1, Booking::count());
    }

    public function test_a_log_that_cannot_be_written_does_not_fail_a_sync_whose_clean_up_was_skipped(): void
    {
        $this->breakTheLog();
        $feed = $this->feed();
        // Over the 10,000 old bookings a feed keeps, or the clean-up locks nothing.
        $rows = array_map(fn (int $index): array => [
            'feed_id' => $feed->id,
            'uid' => "past-{$index}@example.test",
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-01-02',
        ], range(1, 10001));

        foreach (array_chunk($rows, 500) as $chunk) {
            Booking::query()->insert($chunk);
        }

        Http::fake([self::URL => Http::response($this->markedCalendar())]);
        // The first statement of the removal of old bookings, which runs after the import.
        $select = 'select * from '.DB::getQueryGrammar()->wrapTable('properties');
        $skipped = false;
        DB::beforeExecuting(function (string $query) use ($select, &$skipped): void {
            if (str_starts_with($query, $select)) {
                $skipped = true;

                throw new RuntimeException(self::URL);
            }
        });

        app(FeedSynchronizer::class)->sync($feed);

        $this->assertTrue($skipped);
        $this->assertSame(10002, Booking::count());
    }

    public function test_a_log_that_cannot_be_written_does_not_skip_the_final_error(): void
    {
        $this->breakTheLog();
        $feed = $this->feed();

        (new SyncFeed($feed->id))->failed(new TimeoutExceededException(self::URL));

        $this->assertSame('The sync took too long or the worker stopped.', $feed->fresh()->last_error);
    }

    public function test_the_result_of_a_replaced_importer_is_logged_without_its_contents(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response($this->markedCalendar())]);
        $this->mock(FeedImporter::class)
            ->shouldReceive('import')
            ->andReturn(new ImportResult(1, 0, 0, 0, 0, false));

        app(FeedSynchronizer::class)->sync($feed);

        $this->assertResultLine($feed, 'imported', 'info');
    }

    private function assertResultLine(Feed $feed, string $result, string $level, ?string $reason = null): void
    {
        $this->assertCount(1, $this->logged);
        $line = $this->logged[0];
        $this->assertSame(self::MESSAGE, $line->message);
        $this->assertSame($level, $line->level);

        $keys = ['feed_id', 'result', 'duration_ms'];
        $this->assertSame($reason === null ? $keys : [...$keys, 'reason'], array_keys($line->context));
        $this->assertSame($feed->id, $line->context['feed_id']);
        $this->assertSame($result, $line->context['result']);
        $this->assertIsInt($line->context['duration_ms']);
        $this->assertGreaterThanOrEqual(0, $line->context['duration_ms']);
        $this->assertSame($reason, $line->context['reason'] ?? null);
        $this->assertHoldsNoMarker($line->context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function assertHoldsNoMarker(array $context): void
    {
        $exported = var_export($context, true);
        // The URL and UID markers, then the host.
        $this->assertStringNotContainsString('-marker', $exported);
        $this->assertStringNotContainsString('example.test', $exported);
    }

    /**
     * Runs one attempt and returns what it threw.
     */
    private function sync(string $way, Feed $feed): ?Throwable
    {
        if ($way === 'command') {
            $this->artisan('feed:sync', ['feed' => (string) $feed->id])->run();

            return null;
        }

        try {
            app()->call((new SyncFeed($feed->id))->withFakeQueueInteractions()->handle(...));
        } catch (FeedImportException $exception) {
            return $exception;
        }

        return null;
    }

    private function breakTheLog(): void
    {
        Event::listen(fn (MessageLogged $event) => throw new RuntimeException('The disk is full.'));
    }

    private function markedCalendar(): string
    {
        return self::calendar(self::stay('uid-marker@example.test', '20270120', '20270122'));
    }

    private function feed(string $url = self::URL): Feed
    {
        return Feed::factory()
            ->for(Property::factory()->state(['timezone' => 'Europe/Athens']))
            ->create(['url' => $url]);
    }
}

<?php

namespace Tests\Feature;

use App\Ical\FeedImportException;
use App\Ical\FeedSynchronizer;
use App\Jobs\SyncFeed;
use App\Models\Booking;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\BuildsCalendars;
use Tests\TestCase;
use Throwable;

class SyncFeedTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

    private const URL = 'https://calendar.example.test/url-marker.ics?s=1';

    private const OTHER_URL = 'https://calendar.example.test/other.ics';

    private const UNEXPECTED = 'The sync failed because of an unexpected error.';

    private const STOPPED = 'The sync took too long or the worker stopped.';

    /** @var list<string> */
    private array $logged = [];

    /** @var array<string, string> */
    private array $iniBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 12:00:00');
        Http::preventStrayRequests();
        Event::listen(function (MessageLogged $event): void {
            $context = array_map(
                fn (mixed $value): string => $value instanceof Throwable ? (string) $value : var_export($value, true),
                $event->context,
            );
            $this->logged[] = $event->message.' '.implode(' ', $context);
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->iniBefore as $option => $value) {
            ini_set($option, $value);
        }

        parent::tearDown();
    }

    public function test_the_queued_job_is_limited_below_the_worker_and_holds_only_the_feed_id(): void
    {
        config(['queue.default' => 'database']);
        $feed = $this->feed();

        SyncFeed::dispatch($feed->id);

        $stored = DB::table('jobs')->value('payload');
        $payload = json_decode($stored, true);
        $worker = config('horizon.defaults.sync.timeout');
        $this->assertSame(0, $payload['maxTries']);
        $this->assertSame(3, $payload['maxExceptions']);
        $this->assertTrue($payload['countCrashesAsExceptions']);
        $this->assertSame('60,300', $payload['backoff']);
        $this->assertSame(55, $payload['timeout']);
        $this->assertTrue($payload['failOnTimeout']);
        $this->assertLessThan($worker, $payload['timeout']);
        $this->assertLessThan(config('queue.connections.redis.retry_after'), $worker);
        $this->assertLessThan(config('queue.connections.database.retry_after'), $worker);
        $this->assertStringNotContainsString('url-marker', $stored);
        $this->assertStringNotContainsString('App\\\\Models', $stored);
    }

    public function test_imports_the_feed_with_no_transaction_of_its_own_open(): void
    {
        $feed = $this->feed();
        $testLevel = DB::transactionLevel();
        $level = null;
        Http::fake([self::URL => function () use (&$level) {
            $level = DB::transactionLevel();

            return Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122')));
        }]);

        $job = $this->runJob($feed->id);

        $job->assertNotFailed()->assertNotReleased();
        $this->assertSame($testLevel, $level);
        $this->assertSame(1, Booking::count());
    }

    public function test_fails_at_once_on_a_failure_that_will_not_pass(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response('', 404)]);

        $job = $this->runJob($feed->id);

        $job->assertFailedWith(new FeedImportException(
            'The feed server answered with HTTP status 404.',
            FeedImportException::REFUSED_DOWNLOAD,
        ));
    }

    public function test_throws_a_failure_that_may_pass_so_that_the_job_is_retried(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response('', 503)]);
        $job = (new SyncFeed($feed->id))->withFakeQueueInteractions();

        try {
            app()->call($job->handle(...));
            $this->fail('The job succeeded.');
        } catch (FeedImportException $exception) {
            $this->assertSame('The feed server answered with HTTP status 503.', $exception->getMessage());
        }

        $job->assertNotFailed();
    }

    public function test_does_nothing_for_a_feed_deleted_before_it_runs(): void
    {
        $job = $this->runJob(999);

        $job->assertNotFailed()->assertNotReleased();
        Http::assertNothingSent();
    }

    #[DataProvider('statusesAroundADeletion')]
    public function test_ends_quietly_for_a_feed_deleted_while_it_downloads(int $status): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => function () use ($feed, $status) {
            $feed->delete();

            return Http::response(self::calendar(), $status);
        }]);

        $job = $this->runJob($feed->id);

        $job->assertNotFailed()->assertNotReleased();
    }

    /**
     * @return array<string, array{int}>
     */
    public static function statusesAroundADeletion(): array
    {
        return ['then imports' => [200], 'then refused' => [404], 'then unavailable' => [503]];
    }

    #[DataProvider('statusesAroundADeletion')]
    public function test_ends_quietly_for_a_link_replaced_while_it_downloads(int $status): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => function () use ($feed, $status) {
            Feed::query()->findOrFail($feed->id)->update(['url' => self::OTHER_URL]);

            return Http::response(self::calendar(), $status);
        }]);

        $job = $this->runJob($feed->id);

        $job->assertNotFailed()->assertNotReleased();
        $this->assertNull($feed->fresh()->last_error);
    }

    public function test_replaces_an_error_from_outside_the_sync_with_a_fixed_one(): void
    {
        $feed = $this->feed();
        $select = 'select * from '.DB::getQueryGrammar()->wrapTable('feeds');
        DB::beforeExecuting(function (string $query) use ($select): void {
            if (str_starts_with($query, $select)) {
                throw new RuntimeException(self::URL);
            }
        });

        try {
            $this->runJob($feed->id);
            $this->fail('The job succeeded.');
        } catch (FeedImportException $exception) {
            $this->assertSame(self::UNEXPECTED, $exception->getMessage());
            $this->assertTrue($exception->isRetryable());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertStringContainsString('RuntimeException', implode("\n", $this->logged));
        $this->assertStringNotContainsString('url-marker', implode("\n", $this->logged));
    }

    #[DataProvider('finalFailures')]
    public function test_records_why_the_job_was_given_up(Throwable $exception, string $message): void
    {
        $feed = $this->feed();

        (new SyncFeed($feed->id))->failed($exception);

        $this->assertSame($message, $feed->fresh()->last_error);
    }

    /**
     * @return array<string, array{Throwable, string}>
     */
    public static function finalFailures(): array
    {
        return [
            'own failure' => [new FeedImportException('The feed is empty.'), 'The feed is empty.'],
            'timeout' => [new TimeoutExceededException(self::URL), self::STOPPED],
            'too many attempts' => [new MaxAttemptsExceededException(self::URL), self::STOPPED],
            'anything else' => [new RuntimeException(self::URL), self::UNEXPECTED],
        ];
    }

    public function test_a_failing_final_write_is_logged_without_the_url(): void
    {
        $feed = $this->feed();
        $update = 'update '.DB::getQueryGrammar()->wrapTable('feeds');
        DB::beforeExecuting(function (string $query) use ($update): void {
            if (str_starts_with($query, $update)) {
                throw new RuntimeException(self::URL);
            }
        });

        (new SyncFeed($feed->id))->failed(new RuntimeException(self::URL));

        $this->assertCount(1, $this->logged);
        $this->assertStringNotContainsString('url-marker', $this->logged[0]);
    }

    #[DataProvider('failuresThatAreRetried')]
    public function test_the_worker_tries_three_times_without_leaking_and_then_gives_up(
        string $failure,
        string $message,
    ): void {
        config(['queue.default' => 'database']);
        $this->keepTraceArguments();
        $feed = $this->feed();
        $other = $this->feed(self::OTHER_URL);
        $contents = self::calendar(self::stay('feed-marker@example.test', '20270120', '20270122'));
        Http::fake([
            self::URL => match ($failure) {
                'connection' => Http::failedConnection('cURL error for '.self::URL),
                'unexpected' => Http::response($contents),
            },
            self::OTHER_URL => Http::response(self::calendar()),
        ]);
        Booking::creating(fn () => throw new RuntimeException(self::URL.' '.$contents));

        SyncFeed::dispatch($feed->id);
        SyncFeed::dispatch($other->id);
        $this->work();
        // The other feed syncs while the first waits for its retry.
        $this->work();
        $this->assertNotNull($other->fresh()->last_synced_at);
        // The conflict detection that the successful sync queued.
        $this->work('conflicts');
        // Still waiting for its retry, so a second request adds nothing.
        SyncFeed::dispatch($feed->id);
        $this->assertDatabaseCount('jobs', 1);
        $this->travel(61)->seconds();
        $this->work();
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->travel(301)->seconds();
        $this->work();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame($message, $feed->fresh()->last_error);
        $this->assertNothingLeaked();
        // The unique lock was released, so the feed can be queued again.
        SyncFeed::dispatch($feed->id);
        $this->assertDatabaseCount('jobs', 1);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function failuresThatAreRetried(): array
    {
        return [
            'connection' => ['connection', 'The feed could not be downloaded.'],
            'unexpected' => ['unexpected', self::UNEXPECTED],
        ];
    }

    #[DataProvider('failuresThatWillNotPass')]
    public function test_the_worker_gives_up_at_once_without_leaking_on_a_failure_that_will_not_pass(
        string $failure,
        string $message,
    ): void {
        config(['queue.default' => 'database']);
        $this->keepTraceArguments();
        $feed = $this->feed();
        Http::fake([self::URL => match ($failure) {
            'not found' => Http::response('', 404),
            'refused redirect' => Http::response('', 302, ['Location' => 'http://calendar.example.test/url-marker']),
            'unreadable' => Http::response(self::calendar('feed-marker')),
        }]);

        SyncFeed::dispatch($feed->id);
        $this->work();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame($message, $feed->fresh()->last_error);
        $this->assertNothingLeaked();
        SyncFeed::dispatch($feed->id);
        $this->assertDatabaseCount('jobs', 1);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function failuresThatWillNotPass(): array
    {
        return [
            'not found' => ['not found', 'The feed server answered with HTTP status 404.'],
            'refused redirect' => ['refused redirect', 'The feed address is not allowed.'],
            'unreadable calendar' => ['unreadable', 'The feed could not be read as a calendar.'],
        ];
    }

    public function test_fails_at_once_on_a_calendar_that_cannot_be_read(): void
    {
        $feed = $this->feed();
        Http::fake([self::URL => Http::response(self::calendar('feed-marker'))]);

        $job = $this->runJob($feed->id);

        $job->assertFailedWith(new FeedImportException('The feed could not be read as a calendar.'));
    }

    public function test_a_starting_queue_worker_hides_trace_arguments(): void
    {
        config(['queue.default' => 'database']);
        $this->keepTraceArguments();

        // Not `--once`: only the daemon enforces timeouts.
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024])
            ->assertSuccessful();

        $this->assertSame('1', ini_get('zend.exception_ignore_args'));
    }

    private function runJob(int $feedId): SyncFeed
    {
        $job = (new SyncFeed($feedId))->withFakeQueueInteractions();
        $job->handle(app(FeedSynchronizer::class));

        return $job;
    }

    /**
     * Makes traces hold whole string arguments, so that a leaked one would show. PHP's defaults
     * drop or cut them.
     */
    private function keepTraceArguments(): void
    {
        $options = ['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '1000000'];

        foreach ($options as $option => $value) {
            $this->iniBefore[$option] = (string) ini_set($option, $value);
        }
    }

    private function assertNothingLeaked(): void
    {
        $this->assertStringNotContainsString('-marker', json_encode(DB::table('failed_jobs')->get()));
        $this->assertStringNotContainsString('-marker', implode("\n", $this->logged));
    }

    private function work(string $queue = 'default'): void
    {
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0, '--queue' => $queue])->assertSuccessful();
    }

    private function feed(string $url = self::URL): Feed
    {
        return Feed::factory()
            ->for(Property::factory()->state(['timezone' => 'Europe/Athens']))
            ->create(['url' => $url]);
    }
}

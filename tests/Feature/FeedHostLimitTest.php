<?php

namespace Tests\Feature;

use App\Ical\HostResolver;
use App\Jobs\Middleware\LimitFeedHost;
use App\Jobs\SyncFeed;
use App\Models\Booking;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\BuildsCalendars;
use Tests\TestCase;
use Throwable;

/**
 * The rate limit per feed host, and what it means for how often a sync is tried.
 */
class FeedHostLimitTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

    private const HOST = 'secret-marker.example.test';

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10 12:00:00');
        Http::preventStrayRequests();
        app(HostResolver::class)->hosts[self::HOST] = ['93.184.215.14'];
        Event::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
    }

    public function test_a_window_admits_only_the_limit_per_host_and_leaves_other_hosts_alone(): void
    {
        config(['feeds.host_rate_limit' => '3']);
        $busy = array_map(fn (int $i): Feed => $this->feed(self::url($i)), range(1, 8));
        // The same host written in capitals.
        $capitals = $this->feed('https://SECRET-marker.Example.TEST/9.ics');
        $other = $this->feed('https://other.example.test/1.ics');
        $admitted = [];
        $delays = [];

        foreach ([...$busy, $capitals, $other] as $feed) {
            $job = (new SyncFeed($feed->id))->withFakeQueueInteractions();
            app(LimitFeedHost::class)->handle($job, function (SyncFeed $job) use (&$admitted): void {
                $admitted[] = $job->feedId;
            });

            if ($job->job->isReleased()) {
                $delays[] = $job->job->releaseDelay;
            }
        }

        $this->assertSame([$busy[0]->id, $busy[1]->id, $busy[2]->id, $other->id], $admitted);
        // Three to a window, and each later three one window further off.
        $this->assertSame([10, 10, 10, 20, 20, 20], $delays);
        $this->assertSame(array_fill(0, 6, 'Feed sync released.'), $this->messages());
        $this->assertSame(['feed_id' => $busy[3]->id, 'delay_seconds' => 10], $this->logged[0]->context);
        $this->assertSame('info', $this->logged[0]->level);

        $this->logged = [];
        $this->travel(10)->seconds();
        $job = (new SyncFeed($busy[3]->id))->withFakeQueueInteractions();
        app(LimitFeedHost::class)->handle($job, function () use (&$admitted): void {
            $admitted[] = 'next window';
        });

        $this->assertSame('next window', end($admitted));
        $job->assertNotReleased();
    }

    public function test_a_host_with_a_trailing_dot_shares_the_bucket_of_the_host(): void
    {
        $plain = $this->feed('https://'.self::HOST.'/1.ics');
        $dotted = $this->feed('https://'.self::HOST.'./2.ics');

        foreach ([$plain, $dotted] as $feed) {
            $job = (new SyncFeed($feed->id))->withFakeQueueInteractions();
            app(LimitFeedHost::class)->handle($job, fn () => null);
        }

        $key = 'feed-host:'.hash_hmac('sha256', self::HOST, (string) config('app.key'));
        $this->assertSame(2, RateLimiter::attempts($key));
    }

    public function test_the_delay_is_never_over_300_seconds(): void
    {
        config(['feeds.host_rate_limit' => '1']);
        $feed = $this->feed();
        $job = null;

        for ($i = 0; $i < 40; $i++) {
            $job = (new SyncFeed($feed->id))->withFakeQueueInteractions();
            app(LimitFeedHost::class)->handle($job, fn () => null);
        }

        $job->assertReleased(300);
    }

    public function test_an_invalid_limit_counts_as_10(): void
    {
        config(['feeds.host_rate_limit' => '0']);
        $feed = $this->feed();
        $admitted = 0;

        for ($i = 0; $i < 12; $i++) {
            $job = (new SyncFeed($feed->id))->withFakeQueueInteractions();
            app(LimitFeedHost::class)->handle($job, function () use (&$admitted): void {
                $admitted++;
            });
        }

        $this->assertSame(10, $admitted);
    }

    public function test_a_job_released_more_than_3_times_still_imports_and_counts_no_failure(): void
    {
        $this->useTheDatabaseQueue();
        $feed = $this->feed();
        Http::fake(['*' => Http::response(self::calendar(self::stay('a@example.test', '20270120', '20270122')))]);
        SyncFeed::dispatch($feed->id);

        for ($release = 1; $release <= 5; $release++) {
            $this->fillTheWindow($feed);
            $this->work();
            $this->assertSame($release, (int) DB::table('jobs')->value('attempts'));
            $this->travel(20)->seconds();
        }

        $this->work();

        $this->assertDefaultQueueIsEmpty();
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(1, Booking::count());
        $this->assertNull($feed->fresh()->last_error);
        $this->assertSame(
            [...array_fill(0, 5, 'Feed sync released.'), 'Feed sync finished.'],
            $this->messages(),
        );
        $this->assertSame('imported', end($this->logged)->context['result']);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function payloads(): array
    {
        return ['with a dispatch time' => [true], 'queued before the limit existed' => [false]];
    }

    #[DataProvider('payloads')]
    public function test_a_job_first_picked_up_hours_later_runs_when_the_host_has_room(bool $dated): void
    {
        $this->useTheDatabaseQueue();
        $feed = $this->feed();
        Http::fake(['*' => Http::response(self::calendar())]);
        $this->queue($feed, $dated);

        $this->travel(5)->hours();
        $this->work();

        $this->assertNotNull($feed->fresh()->last_synced_at);
        $this->assertDefaultQueueIsEmpty();
        $this->assertSame(['Feed sync finished.'], $this->messages());
    }

    #[DataProvider('payloads')]
    public function test_a_late_job_over_the_limit_is_skipped_until_the_next_run(bool $dated): void
    {
        $this->useTheDatabaseQueue();
        $feed = $this->feed();
        $this->queue($feed, $dated);

        $this->travel(5)->hours();
        $this->fillTheWindow($feed);
        $this->work();

        $this->assertSkipped($feed);
    }

    public function test_a_job_queued_before_the_limit_existed_is_never_released(): void
    {
        $this->useTheDatabaseQueue();
        $feed = $this->feed();
        $this->queue($feed, false);
        $this->fillTheWindow($feed);

        $this->work();

        $this->assertSkipped($feed);
    }

    public function test_a_job_is_released_only_up_to_an_hour_after_its_dispatch(): void
    {
        $feed = $this->feed();
        $job = new SyncFeed($feed->id);
        $this->travel(3590)->seconds();

        $this->fillTheWindow($feed);
        $job->withFakeQueueInteractions();
        app(LimitFeedHost::class)->handle($job, fn () => null);
        $job->assertReleased(10);

        $this->travel(1)->seconds();
        $this->fillTheWindow($feed);
        $job->withFakeQueueInteractions();
        app(LimitFeedHost::class)->handle($job, fn () => null);
        $job->assertNotReleased();
        $this->assertSame('Feed sync deferred.', end($this->logged)->message);
    }

    public function test_a_skipped_batch_job_counts_as_done_and_frees_its_feed(): void
    {
        $this->useTheDatabaseQueue();
        $feed = $this->feed();
        $this->artisan('feed:sync', ['--queue' => true])->assertSuccessful();
        $this->travel(2)->hours();
        $this->fillTheWindow($feed);

        $this->work();

        $this->assertNotNull(DB::table('job_batches')->value('finished_at'));
        SyncFeed::dispatch($feed->id);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_a_sync_that_keeps_throwing_is_given_up_after_3_exceptions(): void
    {
        $this->useTheDatabaseQueue();
        $feed = $this->feed();
        Http::fake(['*' => Http::response('', 503)]);
        SyncFeed::dispatch($feed->id);

        // A release first, which must not count.
        $this->fillTheWindow($feed);
        $this->work();

        foreach ([1, 2] as $exception) {
            $this->travel(301)->seconds();
            $this->work();
            $this->assertDatabaseCount('failed_jobs', 0);
        }

        $this->travel(301)->seconds();
        $this->work();

        $this->assertDefaultQueueIsEmpty();
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_a_sync_whose_worker_keeps_being_killed_is_given_up_after_3_runs(): void
    {
        $this->useTheDatabaseQueue();
        $feed = $this->feed();
        Http::fake(['*' => Http::response(self::calendar())]);
        SyncFeed::dispatch($feed->id);
        $uuid = json_decode(DB::table('jobs')->value('payload'), true)['uuid'];

        // A killed run leaves its marker behind. The next one counts it before it runs.
        cache()->put("job-processing:{$uuid}", true);
        cache()->put("job-exceptions:{$uuid}", 1);
        $this->fillTheWindow($feed);
        $this->work();
        $this->assertDatabaseCount('failed_jobs', 0);
        // Released by the limit, so it left no marker.
        $this->assertNull(cache()->get("job-processing:{$uuid}"));

        cache()->put("job-processing:{$uuid}", true);
        $this->travel(20)->seconds();
        $this->work();

        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame('The sync took too long or the worker stopped.', $feed->fresh()->last_error);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function fates(): array
    {
        return ['failing' => ['failing'], 'skipped' => ['skipped'], 'unreadable link' => ['unreadable']];
    }

    #[DataProvider('fates')]
    public function test_no_queue_data_cache_key_or_log_line_holds_the_link_or_its_host(string $fate): void
    {
        $this->useTheDatabaseQueue();
        $feed = $this->feed();
        $keys = [];
        Event::listen(function (KeyWritten $event) use (&$keys): void {
            $keys[] = $event->key;
        });

        if ($fate === 'unreadable') {
            DB::table('feeds')->update(['url' => 'not-encrypted']);
        }

        Http::fake(['*' => Http::failedConnection('cURL error for '.self::url(1))]);
        $seen = [];

        $this->artisan('feed:sync', ['--queue' => true])->assertSuccessful();

        if ($fate === 'skipped') {
            $this->travel(2)->hours();
            $this->fillTheWindow($feed);
        }

        for ($run = 1; $run <= 4; $run++) {
            // What is waiting before each run, the released job included.
            $seen[] = DB::table('jobs')->get()->toJson();
            $this->fillTheWindowOnce($feed, $fate === 'failing' && $run === 1);
            $this->work();
            $this->travel(301)->seconds();
        }

        $this->assertDefaultQueueIsEmpty();
        $this->assertDatabaseCount('failed_jobs', $fate === 'skipped' ? 0 : 1);
        $seen[] = DB::table('failed_jobs')->get()->toJson();
        $seen[] = DB::table('job_batches')->get()->toJson();
        $seen[] = implode("\n", $keys);

        foreach ($this->logged as $event) {
            $context = array_map(
                fn (mixed $value): string => $value instanceof Throwable ? (string) $value : var_export($value, true),
                $event->context,
            );
            $seen[] = $event->message.' '.implode(' ', $context);
        }

        $this->assertStringNotContainsStringIgnoringCase('marker', implode("\n", $seen));
    }

    public function test_a_log_that_cannot_be_written_does_not_change_what_happens(): void
    {
        config(['feeds.host_rate_limit' => '1']);
        $feed = $this->feed();
        Event::listen(fn (MessageLogged $event) => throw new RuntimeException('The disk is full.'));
        $this->fillTheWindow($feed);
        $job = (new SyncFeed($feed->id))->withFakeQueueInteractions();

        app(LimitFeedHost::class)->handle($job, fn () => null);

        $this->assertTrue($job->job->isReleased());
    }

    private function assertSkipped(Feed $feed): void
    {
        $this->assertSame(['Feed sync deferred.'], $this->messages());
        $this->assertSame(['feed_id' => $feed->id], $this->logged[0]->context);
        $this->assertDefaultQueueIsEmpty();
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertNull($feed->fresh()->last_error);
        $this->assertNull($feed->fresh()->last_synced_at);
    }

    /**
     * Queues a sync, and for one queued before the limit existed, strips what it then did not have.
     */
    private function queue(Feed $feed, bool $dated): void
    {
        SyncFeed::dispatch($feed->id);

        if ($dated) {
            return;
        }

        $payload = json_decode(DB::table('jobs')->value('payload'), true);
        $command = preg_replace('/s:12:"dispatchedAt";i:\d+;/', '', $payload['data']['command'], -1, $removed);
        $this->assertSame(1, $removed);
        $command = preg_replace_callback(
            '/^(O:\d+:"[^"]+":)(\d+)/',
            fn (array $matches): string => $matches[1].($matches[2] - 1),
            $command,
        );
        $this->assertNull(unserialize($command)->dispatchedAt);
        $payload['data']['command'] = $command;
        $payload['maxTries'] = 3;
        $payload['maxExceptions'] = null;
        $payload['countCrashesAsExceptions'] = false;

        DB::table('jobs')->update(['payload' => json_encode($payload)]);
    }

    /**
     * Uses up the current window of the feed's host, with a limit of one.
     */
    private function fillTheWindow(Feed $feed): void
    {
        config(['feeds.host_rate_limit' => '1']);
        $job = (new SyncFeed($feed->id))->withFakeQueueInteractions();
        $logged = $this->logged;

        app(LimitFeedHost::class)->handle($job, fn () => null);

        $this->logged = $logged;
    }

    private function fillTheWindowOnce(Feed $feed, bool $fill): void
    {
        if ($fill && DB::table('feeds')->value('url') !== 'not-encrypted') {
            $this->fillTheWindow($feed);
        }
    }

    private function useTheDatabaseQueue(): void
    {
        config(['queue.default' => 'database']);
    }

    /**
     * An import queues conflict detection, on a queue of its own.
     */
    private function assertDefaultQueueIsEmpty(): void
    {
        $this->assertSame(0, DB::table('jobs')->where('queue', 'default')->count());
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0, '--queue' => 'default'])->assertSuccessful();
    }

    /**
     * @return list<string>
     */
    private function messages(): array
    {
        return array_map(fn (MessageLogged $event): string => $event->message, $this->logged);
    }

    private static function url(int $number): string
    {
        return 'https://'.self::HOST."/url-marker-{$number}.ics?s=token-marker";
    }

    private function feed(?string $url = null): Feed
    {
        return Feed::factory()
            ->for(Property::factory()->state(['timezone' => 'Europe/Athens']))
            ->create(['url' => $url ?? self::url(1)]);
    }
}

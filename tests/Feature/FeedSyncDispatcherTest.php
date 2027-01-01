<?php

namespace Tests\Feature;

use App\Ical\FeedSyncDispatcher;
use App\Jobs\SyncFeed;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\BuildsCalendars;
use Tests\TestCase;

class FeedSyncDispatcherTest extends TestCase
{
    use BuildsCalendars;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_250_feeds_are_queued_as_3_batches_that_allow_failures(): void
    {
        Bus::fake();
        $feeds = $this->feeds(250);

        $requested = app(FeedSyncDispatcher::class)->dispatch(Feed::query()->lazyById());

        $this->assertSame(250, $requested);
        Bus::assertBatchCount(3);
        $queued = [];
        $sizes = [];

        foreach (Bus::dispatchedBatches() as $batch) {
            $this->assertSame('Feed sync', $batch->name);
            $this->assertTrue($batch->allowsFailures());
            $sizes[] = $batch->jobs->count();

            foreach ($batch->jobs as $job) {
                $queued[] = $job->feedId;
            }
        }

        $this->assertSame([100, 100, 50], $sizes);
        $this->assertEqualsCanonicalizing($feeds->pluck('id')->all(), $queued);
    }

    public function test_the_batched_jobs_go_to_the_default_queue_as_jobs_of_their_batch(): void
    {
        config(['queue.default' => 'database']);
        $this->feeds(2);

        app(FeedSyncDispatcher::class)->dispatch(Feed::query()->lazyById());

        $batch = DB::table('job_batches')->first();
        $this->assertSame(2, (int) $batch->total_jobs);
        $this->assertSame(['default', 'default'], DB::table('jobs')->pluck('queue')->all());

        foreach (DB::table('jobs')->pluck('payload') as $payload) {
            $this->assertStringContainsString($batch->id, $payload);
        }
    }

    public function test_a_feed_whose_sync_is_waiting_is_counted_but_not_queued_again(): void
    {
        Bus::fake();
        [$waiting, $other] = $this->feeds(2)->all();
        $lock = new UniqueLock(app(Cache::class));
        $this->assertTrue($lock->acquire(new SyncFeed($waiting->id)));

        $requested = app(FeedSyncDispatcher::class)->dispatch(Feed::query()->lazyById());

        $this->assertSame(2, $requested);
        Bus::assertBatched(fn ($batch): bool => $batch->jobs->pluck('feedId')->all() === [$other->id]);
        // The lock that was held is still held.
        $this->assertFalse($lock->acquire(new SyncFeed($waiting->id)));
    }

    public function test_no_batch_is_made_when_every_sync_is_waiting(): void
    {
        config(['queue.default' => 'database']);
        $this->feeds(2);

        $this->artisan('feed:sync', ['--queue' => true])->expectsOutput('Sync requested for 2 feeds.');
        $this->artisan('feed:sync', ['--queue' => true])->expectsOutput('Sync requested for 2 feeds.');

        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount('job_batches', 1);
    }

    public function test_a_push_that_fails_leaves_no_lock_and_no_batch(): void
    {
        config(['queue.default' => 'database']);
        $feeds = $this->feeds(2);
        $insert = 'insert into '.DB::getQueryGrammar()->wrapTable('jobs');
        DB::beforeExecuting(function (string $query) use ($insert): void {
            if (str_starts_with($query, $insert)) {
                throw new RuntimeException('The queue is down.');
            }
        });

        try {
            app(FeedSyncDispatcher::class)->dispatch(Feed::query()->lazyById());
            $this->fail('The push succeeded.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('job_batches', 0);
        }

        $lock = new UniqueLock(app(Cache::class));

        foreach ($feeds as $feed) {
            $this->assertTrue($lock->acquire(new SyncFeed($feed->id)));
        }
    }

    #[TestWith([false], 'the logger works')]
    #[TestWith([true], 'the logger throws')]
    public function test_a_failed_lock_release_is_logged_and_keeps_the_push_failure(bool $loggerThrows): void
    {
        $feeds = $this->feeds(2);

        foreach ($feeds as $feed) {
            $warning = Log::shouldReceive('warning')->once()->with('Releasing a feed sync lock failed.', [
                'feed_id' => $feed->id,
                'exception' => LogicException::class,
            ]);

            if ($loggerThrows) {
                $warning->andThrow(new RuntimeException('The log is down.'));
            }
        }

        $releases = 0;
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->andReturnTrue();
        $lock->shouldReceive('owner')->andReturn('owner');
        $lock->shouldReceive('release')->andReturnUsing(function () use (&$releases): never {
            $releases++;

            throw new LogicException('The cache is down.');
        });
        $cache = Mockery::mock(Cache::class, LockProvider::class);
        $cache->shouldReceive('getStore')->andReturn(app(ArrayStore::class));
        $cache->shouldReceive('lock', 'restoreLock')->andReturn($lock);
        Bus::shouldReceive('batch')->andThrow(new RuntimeException('The queue is down.'));

        try {
            (new FeedSyncDispatcher($cache))->dispatch(Feed::query()->lazyById());
            $this->fail('The push succeeded.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The queue is down.', $exception->getMessage());
        }

        $this->assertSame(2, $releases);
    }

    public function test_a_later_batch_that_fails_leaves_the_earlier_batch_queued_with_its_locks(): void
    {
        config(['queue.default' => 'database']);
        $ids = $this->feeds(150)->pluck('id');
        $insert = 'insert into '.DB::getQueryGrammar()->wrapTable('jobs');
        $pushes = 0;
        DB::beforeExecuting(function (string $query) use ($insert, &$pushes): void {
            if (str_starts_with($query, $insert) && ++$pushes === 2) {
                throw new RuntimeException('The queue is down.');
            }
        });

        try {
            app(FeedSyncDispatcher::class)->dispatch(Feed::query()->lazyById());
            $this->fail('The push succeeded.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The queue is down.', $exception->getMessage());
        }

        $this->assertDatabaseCount('jobs', 100);
        $this->assertDatabaseCount('job_batches', 1);
        $this->assertSame(100, (int) DB::table('job_batches')->value('total_jobs'));
        $lock = new UniqueLock(app(Cache::class));

        foreach ($ids as $position => $id) {
            // Free only for the feeds of the batch that failed.
            $this->assertSame($position >= 100, $lock->acquire(new SyncFeed($id)));
        }
    }

    public function test_a_failed_sync_neither_cancels_its_batch_nor_stops_the_others(): void
    {
        config(['queue.default' => 'database']);
        [$broken, $working] = $this->feeds(2)->all();
        Http::fake([
            $broken->url => Http::response('', 404),
            $working->url => Http::response(self::calendar()),
        ]);

        app(FeedSyncDispatcher::class)->dispatch(Feed::query()->lazyById());
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024])
            ->assertSuccessful();

        $batch = DB::table('job_batches')->first();
        $this->assertNull($batch->cancelled_at);
        $this->assertSame(1, (int) $batch->failed_jobs);
        $this->assertSame(1, (int) $batch->pending_jobs);
        $this->assertNotNull($working->fresh()->last_synced_at);
    }

    public function test_batches_older_than_7_days_are_pruned_however_they_ended(): void
    {
        $old = now()->subDays(8)->getTimestamp();
        $recent = now()->subDays(6)->getTimestamp();
        $rows = [
            'old-finished' => [$old, $old, null],
            'old-unfinished' => [$old, null, null],
            'old-cancelled' => [$old, null, $old],
            'recent-finished' => [$recent, $recent, null],
            'recent-unfinished' => [$recent, null, null],
        ];

        foreach ($rows as $id => [$createdAt, $finishedAt, $cancelledAt]) {
            DB::table('job_batches')->insert([
                'id' => $id,
                'name' => 'Feed sync',
                'total_jobs' => 1,
                'pending_jobs' => 1,
                'failed_jobs' => 0,
                'failed_job_ids' => '[]',
                'created_at' => $createdAt,
                'finished_at' => $finishedAt,
                'cancelled_at' => $cancelledAt,
            ]);
        }

        $this->artisan('queue:prune-batches --hours=168 --unfinished=168 --cancelled=168')->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            ['recent-finished', 'recent-unfinished'],
            DB::table('job_batches')->pluck('id')->all(),
        );
    }

    /**
     * @return Collection<int, Feed>
     */
    private function feeds(int $count): Collection
    {
        return Feed::factory()
            ->count($count)
            ->for(Property::factory()->state(['timezone' => 'Europe/Athens']))
            ->create();
    }
}

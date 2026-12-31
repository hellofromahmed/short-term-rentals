<?php

namespace Tests\Feature;

use App\Jobs\SyncFeed;
use App\Models\Feed;
use Dotenv\Dotenv;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FeedScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const WARNING = 'FEED_SYNC_INTERVAL is not valid, so feeds sync every 15 minutes.';

    public function test_syncs_are_scheduled_every_15_minutes_by_default(): void
    {
        $event = $this->scheduled('feed:sync --queue');

        $this->assertSame('*/15 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(5, $event->expiresAt);
    }

    public function test_failed_jobs_older_than_7_days_are_pruned_hourly(): void
    {
        $event = $this->scheduled('queue:prune-failed --hours=168');

        $this->assertSame('0 * * * *', $event->expression);
    }

    public function test_batches_are_pruned_hourly(): void
    {
        $event = $this->scheduled('queue:prune-batches --hours=168 --unfinished=168 --cancelled=168');

        $this->assertSame('0 * * * *', $event->expression);
    }

    #[DataProvider('invalidLimits')]
    public function test_an_invalid_host_rate_limit_warns_on_each_run_without_the_value(string $limit): void
    {
        Log::spy();
        config(['feeds.host_rate_limit' => $limit]);
        $this->rebuildSchedule('15');
        $event = $this->scheduled('feed:sync --queue');
        Log::shouldNotHaveReceived('warning');

        $event->callBeforeCallbacks($this->app);
        $event->callBeforeCallbacks($this->app);

        Log::shouldHaveReceived('warning')
            ->with('FEED_HOST_RATE_LIMIT is not valid, so each feed host gets 10 syncs per 10 seconds.')
            ->twice();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidLimits(): array
    {
        return [
            'empty' => [''],
            'zero' => ['0'],
            'negative' => ['-5'],
            'text' => ['many'],
            'too large' => ['1001'],
        ];
    }

    #[DataProvider('intervals')]
    public function test_the_configured_interval_sets_the_schedule(string $minutes, string $cron): void
    {
        $this->rebuildSchedule($minutes);

        $this->assertSame($cron, $this->scheduled('feed:sync --queue')->expression);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function intervals(): array
    {
        return [
            'every 5 minutes' => ['5', '*/5 * * * *'],
            'every 30 minutes' => ['30', '*/30 * * * *'],
            'hourly' => ['60', '0 * * * *'],
        ];
    }

    public function test_an_invalid_interval_syncs_every_15_minutes_and_warns_on_each_run(): void
    {
        Log::spy();

        $this->rebuildSchedule('15m');
        $event = $this->scheduled('feed:sync --queue');

        $this->assertSame('*/15 * * * *', $event->expression);
        Log::shouldNotHaveReceived('warning');

        $event->callBeforeCallbacks($this->app);
        $event->callBeforeCallbacks($this->app);

        Log::shouldHaveReceived('warning')->with(self::WARNING)->twice();
    }

    public function test_a_valid_interval_logs_no_warning(): void
    {
        Log::spy();

        $this->scheduled('feed:sync --queue')->callBeforeCallbacks($this->app);

        Log::shouldNotHaveReceived('warning');
    }

    /**
     * The scheduler runs the command in its own process, which the fake queue and the in-memory
     * database cannot reach, so the command is called here directly.
     */
    public function test_a_run_queues_one_job_per_feed_and_a_second_run_adds_none(): void
    {
        Queue::fake();
        $feeds = Feed::factory()->count(2)->create();

        Artisan::call('feed:sync --queue');
        Artisan::call('feed:sync --queue');

        Queue::assertPushed(SyncFeed::class, 2);

        foreach ($feeds as $feed) {
            Queue::assertPushed(fn (SyncFeed $job): bool => $job->feedId === $feed->id);
        }
    }

    public function test_the_example_environment_rotates_logs_daily_and_keeps_14_files(): void
    {
        $example = Dotenv::parse((string) file_get_contents(base_path('.env.example')));

        $this->assertSame('stack', $example['LOG_CHANNEL']);
        $this->assertSame('daily', $example['LOG_STACK']);
        $this->assertArrayNotHasKey('LOG_DAILY_DAYS', $example);
        $this->assertSame('daily', config('logging.channels.daily.driver'));
    }

    public function test_14_daily_files_are_kept_when_nothing_else_is_configured(): void
    {
        $name = 'LOG_DAILY_DAYS';
        $server = $_SERVER[$name] ?? null;
        $env = $_ENV[$name] ?? null;
        $process = getenv($name);

        try {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            $logging = require base_path('config/logging.php');
        } finally {
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }

            if ($env !== null) {
                $_ENV[$name] = $env;
            }

            if ($process !== false) {
                putenv("{$name}={$process}");
            }
        }

        $this->assertSame(14, $logging['channels']['daily']['max_files']);
    }

    private function rebuildSchedule(string $minutes): void
    {
        config(['feeds.sync_interval' => $minutes]);

        $this->app->forgetInstance(Schedule::class);
        ScheduleFacade::clearResolvedInstance(Schedule::class);

        require base_path('routes/console.php');
    }

    private function scheduled(string $command): Event
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event): bool => str_ends_with((string) $event->command, ' '.$command),
        ));

        $this->assertCount(1, $events);

        return $events[0];
    }
}

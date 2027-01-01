<?php

namespace Tests\Feature;

use App\Jobs\SyncFeed;
use App\Models\Feed;
use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A Horizon worker lives for many jobs, so what one import leaves behind adds up.
 */
class WorkerMemoryTest extends TestCase
{
    use RefreshDatabase;

    private const IMPORTS = 20;

    public function test_one_worker_imports_the_heaviest_accepted_feed_twenty_times(): void
    {
        // Every feed is on one host, whose limit would otherwise hold half of them back.
        config(['queue.default' => 'database', 'feeds.host_rate_limit' => self::IMPORTS]);
        $contents = $this->heaviestCalendar();
        $this->assertLessThanOrEqual(1024 * 1024, strlen($contents));
        Http::fake(['*' => Http::response($contents)]);
        $memory = [];
        Event::listen(function (JobProcessed $event) use (&$memory): void {
            gc_collect_cycles();
            $memory[] = memory_get_usage();
        });

        foreach (range(1, self::IMPORTS) as $i) {
            $feed = Feed::factory()
                ->for(Property::factory()->state(['timezone' => 'Europe/Athens']))
                ->create(['url' => "http://calendar.example.test/{$i}.ics"]);
            SyncFeed::dispatch($feed->id);
        }

        // The other tests share this process, so the soft limit is out of reach here.
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024])
            ->assertSuccessful();

        $this->assertCount(self::IMPORTS, $memory);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(self::IMPORTS, Feed::query()->whereNotNull('last_synced_at')->count());
        $this->assertDatabaseCount('bookings', self::IMPORTS * 2000);
        $this->assertLessThan(5 * 1024 * 1024, end($memory) - $memory[1]);
    }

    /**
     * As many events, timezone definitions, parameters and lines as one feed may hold, or close to
     * it, with the rest of the 1 MiB in long timezone locations.
     */
    private function heaviestCalendar(): string
    {
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Test//EN'];

        foreach (range(1, 50) as $i) {
            array_push($lines, 'BEGIN:VTIMEZONE', "TZID:Zone-{$i}", 'X-LIC-LOCATION:'.str_repeat('x', 12_000));
            $lines[] = 'END:VTIMEZONE';
        }

        foreach (range(1, 2000) as $i) {
            $zone = 'Zone-'.($i % 50 + 1);
            array_push($lines, 'BEGIN:VEVENT', "UID:{$i}@example.test", "DTSTART;TZID={$zone}:20270120T100000");
            $lines[] = 'END:VEVENT';
        }

        array_push($lines, ...array_fill(0, 1_700, 'X-A'.str_repeat(';B=c', 10).':1'));
        array_push($lines, ...array_fill(0, 18_000, 'X-A:1'));
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines)."\r\n";
    }
}

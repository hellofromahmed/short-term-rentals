<?php

namespace Tests\Feature;

use App\Models\Feed;
use App\Models\Property;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\LoadTestCleanupSeeder;
use Database\Seeders\LoadTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class LoadTestSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_500_feeds_on_5_fake_hosts_without_an_address_to_email(): void
    {
        $this->app['env'] = 'local';

        app(LoadTestSeeder::class)->run();

        $hosts = Feed::all()->countBy(fn (Feed $feed): string => parse_url($feed->url, PHP_URL_HOST))->all();
        $this->assertSame([
            'host-1.feeds.test' => 300,
            'host-2.feeds.test' => 50,
            'host-3.feeds.test' => 50,
            'host-4.feeds.test' => 50,
            'host-5.feeds.test' => 50,
        ], $hosts);
        $this->assertSame(500, Property::query()->where('name', 'like', 'Load test %')->whereNull('email')->count());
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function seeders(): array
    {
        return ['seeder' => [LoadTestSeeder::class], 'cleanup' => [LoadTestCleanupSeeder::class]];
    }

    #[DataProvider('seeders')]
    public function test_refuses_outside_the_local_environment(string $seeder): void
    {
        $this->expectException(RuntimeException::class);

        app($seeder)->run();
    }

    public function test_refuses_a_database_that_holds_a_feed(): void
    {
        $this->app['env'] = 'local';
        Feed::factory()->create();

        try {
            app(LoadTestSeeder::class)->run();
            $this->fail('The seeder ran.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('feeds', 1);
            $this->assertDatabaseCount('properties', 1);
        }
    }

    public function test_the_database_seeder_does_not_call_it(): void
    {
        $this->app['env'] = 'local';

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('feeds', 0);
    }

    public function test_cleanup_removes_only_load_test_properties_with_only_fake_feeds(): void
    {
        $this->app['env'] = 'local';
        $fake = $this->property('Load test 1', 'http://host-1.feeds.test/1.ics');
        $kept = [
            'another name' => $this->property('Sea View', 'http://host-1.feeds.test/2.ics'),
            'another feed too' => $this->property(
                'Load test 2',
                'http://host-1.feeds.test/3.ics',
                'https://calendar.example.test/a.ics',
            ),
            'a look-alike host' => $this->property('Load test 3', 'https://feeds.test.example.test/a.ics'),
            'no feeds' => $this->property('Load test 4'),
            'unreadable link' => $this->property('Load test 5', 'http://host-1.feeds.test/5.ics'),
        ];
        DB::table('feeds')->where('property_id', $kept['unreadable link']->id)->update(['url' => 'not-encrypted']);

        app(LoadTestCleanupSeeder::class)->run();

        $this->assertModelMissing($fake);

        foreach ($kept as $property) {
            $this->assertModelExists($property);
        }
    }

    private function property(string $name, string ...$urls): Property
    {
        $property = Property::factory()->create(['name' => $name]);

        foreach ($urls as $url) {
            Feed::factory()->for($property)->create(['url' => $url]);
        }

        return $property;
    }
}

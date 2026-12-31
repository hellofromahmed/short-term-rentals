<?php

namespace Database\Seeders;

use App\Models\Property;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 500 fake feeds on 5 fake hosts for the load run of docs/load-test.md. Never part of
 * DatabaseSeeder, and only for a local database that holds no feeds.
 */
class LoadTestSeeder extends Seeder
{
    public const NAME_PREFIX = 'Load test ';

    public const HOST_SUFFIX = '.feeds.test';

    /** How many feeds each host has: one busy host and four quiet ones. */
    private const FEEDS_PER_HOST = [1 => 300, 2 => 50, 3 => 50, 4 => 50, 5 => 50];

    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The load test data is for the local environment only.');
        }

        DB::transaction(function (): void {
            if (DB::table('feeds')->exists()) {
                throw new RuntimeException('The feeds table is not empty, so no load test data was added.');
            }

            foreach (self::FEEDS_PER_HOST as $host => $count) {
                for ($number = 1; $number <= $count; $number++) {
                    $property = Property::query()->create([
                        'name' => self::NAME_PREFIX."{$host}-{$number}",
                        'timezone' => 'Europe/Athens',
                    ]);
                    $property->feeds()->create([
                        'url' => "http://host-{$host}".self::HOST_SUFFIX."/{$number}.ics",
                    ]);
                }
            }
        });
    }
}

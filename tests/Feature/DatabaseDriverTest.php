<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseDriverTest extends TestCase
{
    public function test_tests_run_on_the_expected_database_driver(): void
    {
        $this->assertSame(env('EXPECTED_DB_DRIVER', 'sqlite'), DB::connection()->getDriverName());
    }
}
